<?php
// Sanctum Notes - reusable note templates (CRUD + variable rendering).
//
// Variables expanded by notesRenderTemplate(): {{date}} {{weekday}} {{year}} {{month}} {{day}} {{title}} {{time}}.
// Unknown placeholders are left untouched. At most one template carries is_daily_default = 1.

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/notebooks.php';

const NOTES_TEMPLATE_MAX_BODY_BYTES = 262144;

/** @param array<string,mixed> $r @return array<string,mixed> */
function notesShapeTemplate(array $r): array
{
    return [
        'id' => (int)$r['id'],
        'slug' => $r['slug'],
        'name' => $r['name'],
        'description' => $r['description'],
        'body_md' => $r['body_md'],
        'default_notebook_id' => $r['default_notebook_id'] === null ? null : (int)$r['default_notebook_id'],
        'is_daily_default' => (bool)$r['is_daily_default'],
        'created_by_user_id' => (int)$r['created_by_user_id'],
        'created_at' => $r['created_at'],
        'updated_at' => $r['updated_at'],
    ];
}

/** @return list<array<string,mixed>> daily default first, then by name */
function notesListTemplates(?PDO $db = null): array
{
    $db = $db ?? notesGetDb();
    $rows = $db->query('SELECT * FROM note_templates ORDER BY is_daily_default DESC, name COLLATE NOCASE ASC, id ASC')->fetchAll(PDO::FETCH_ASSOC);
    return array_map('notesShapeTemplate', $rows);
}

function notesGetTemplate(int $id, ?PDO $db = null): ?array
{
    $db = $db ?? notesGetDb();
    $stmt = $db->prepare('SELECT * FROM note_templates WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : notesShapeTemplate($row);
}

function notesGetDailyDefaultTemplate(?PDO $db = null): ?array
{
    $db = $db ?? notesGetDb();
    $row = $db->query('SELECT * FROM note_templates WHERE is_daily_default = 1 ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : notesShapeTemplate($row);
}

function notesRequireTemplate(int $id, ?PDO $db = null): array
{
    $t = notesGetTemplate($id, $db);
    if ($t === null) {
        throw new NotesNotFoundException('template.not_found', 'Template not found.');
    }
    return $t;
}

/** @return array<string,mixed> validated subset of writable fields */
function notesValidateTemplateFields(array $data, bool $partial, PDO $db): array
{
    $v = [];
    if (!$partial || array_key_exists('name', $data)) {
        $v['name'] = notesCleanText($data['name'] ?? null, 'name', 100, true);
    }
    if (array_key_exists('description', $data)) {
        $v['description'] = notesCleanText($data['description'], 'description', 1000);
    }
    if (array_key_exists('body_md', $data)) {
        if (!is_string($data['body_md']) || strlen($data['body_md']) > NOTES_TEMPLATE_MAX_BODY_BYTES) {
            throw new NotesValidationException('body_md must be a string of at most 256 KiB.', 'validation.invalid_body_md');
        }
        $v['body_md'] = $data['body_md'];
    }
    if (array_key_exists('default_notebook_id', $data)) {
        $nb = $data['default_notebook_id'];
        if ($nb === null || $nb === '') {
            $v['default_notebook_id'] = null;
        } else {
            if (!is_numeric($nb) || (int)$nb < 1 || notesGetNotebook((int)$nb, $db) === null) {
                throw new NotesValidationException('default_notebook_id must reference an existing notebook.', 'validation.invalid_notebook_id');
            }
            $v['default_notebook_id'] = (int)$nb;
        }
    }
    if (array_key_exists('is_daily_default', $data)) {
        $v['is_daily_default'] = notesParseBool($data['is_daily_default'], 'is_daily_default') ? 1 : 0;
    }
    return $v;
}

function notesCreateTemplate(array $data, int $userId, ?PDO $db = null): array
{
    $db = $db ?? notesGetDb();
    $v = notesValidateTemplateFields($data, false, $db);
    return notesTransaction($db, function () use ($db, $v, $userId): array {
        $base = notesSlugify($v['name'], 'template');
        $slug = $base;
        $check = $db->prepare('SELECT COUNT(*) FROM note_templates WHERE slug = :s');
        for ($n = 2; ; $n++) {
            $check->execute([':s' => $slug]);
            if ((int)$check->fetchColumn() === 0) {
                break;
            }
            $slug = $base . '-' . $n;
        }
        if (!empty($v['is_daily_default'])) {
            $db->exec('UPDATE note_templates SET is_daily_default = 0 WHERE is_daily_default = 1');
        }
        $now = notesUtcNow();
        $db->prepare(
            'INSERT INTO note_templates (slug, name, description, body_md, default_notebook_id, is_daily_default, created_by_user_id, created_at, updated_at)
             VALUES (:slug, :name, :d, :b, :nb, :def, :u, :t, :t)'
        )->execute([
            ':slug' => $slug, ':name' => $v['name'], ':d' => $v['description'] ?? '', ':b' => $v['body_md'] ?? '',
            ':nb' => $v['default_notebook_id'] ?? null, ':def' => $v['is_daily_default'] ?? 0, ':u' => $userId, ':t' => $now,
        ]);
        $id = (int)$db->lastInsertId();
        notesAuditLog($userId, 'template.create', 'template', $id, ['name' => $v['name']], null, $db);
        return notesRequireTemplate($id, $db);
    });
}

function notesUpdateTemplate(int $id, array $fields, int $userId, ?PDO $db = null): array
{
    $db = $db ?? notesGetDb();
    $v = notesValidateTemplateFields($fields, true, $db);
    return notesTransaction($db, function () use ($db, $id, $v, $userId): array {
        $current = notesRequireTemplate($id, $db);
        if ($v === []) {
            return $current;
        }
        if (!empty($v['is_daily_default'])) {
            $db->prepare('UPDATE note_templates SET is_daily_default = 0 WHERE is_daily_default = 1 AND id != :id')->execute([':id' => $id]);
        }
        $sets = [];
        $params = [':id' => $id, ':t' => notesUtcNow()];
        foreach ($v as $col => $val) {
            $sets[] = "$col = :$col";
            $params[":$col"] = $val;
        }
        $db->prepare('UPDATE note_templates SET ' . implode(', ', $sets) . ', updated_at = :t WHERE id = :id')->execute($params);
        notesAuditLog($userId, 'template.update', 'template', $id, ['fields' => array_keys($v)], null, $db);
        return notesRequireTemplate($id, $db);
    });
}

function notesDeleteTemplate(int $id, int $userId, ?PDO $db = null): void
{
    $db = $db ?? notesGetDb();
    notesTransaction($db, function () use ($db, $id, $userId): void {
        $t = notesRequireTemplate($id, $db);
        $db->prepare('DELETE FROM note_templates WHERE id = :id')->execute([':id' => $id]);
        notesAuditLog($userId, 'template.delete', 'template', $id, ['name' => $t['name']], null, $db);
    });
}

/**
 * Expand {{date}} {{weekday}} {{year}} {{month}} {{day}} {{title}} {{time}} (whitespace inside braces allowed).
 * $vars overrides any value; missing date parts derive from $vars['date'] (YYYY-MM-DD) or today (UTC).
 */
function notesRenderTemplate(string $bodyMd, array $vars): string
{
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $date = isset($vars['date']) && is_string($vars['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $vars['date']) === 1
        ? $vars['date'] : $now->format('Y-m-d');
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date) ?: $now;
    $map = [
        'date' => $d->format('Y-m-d'),
        'weekday' => $d->format('l'),
        'year' => $d->format('Y'),
        'month' => $d->format('m'),
        'day' => $d->format('d'),
        'title' => '',
        'time' => $now->format('H:i'),
    ];
    foreach (['weekday', 'year', 'month', 'day', 'title', 'time'] as $k) {
        if (isset($vars[$k]) && is_scalar($vars[$k])) {
            $map[$k] = (string)$vars[$k];
        }
    }
    return preg_replace_callback(
        '/\{\{\s*(date|weekday|year|month|day|title|time)\s*\}\}/',
        static fn(array $m): string => $map[$m[1]],
        $bodyMd
    ) ?? $bodyMd;
}

/** Template creator or human admin may modify/delete; anyone else is told it does not exist. */
function notesRequireTemplateWriteAccess(array $user, array $template): void
{
    $isAdmin = ($user['role'] ?? '') === 'admin' && ($user['account_type'] ?? '') === 'human';
    if ($template['created_by_user_id'] !== (int)$user['id'] && !$isAdmin) {
        throw new NotesNotFoundException('template.not_found', 'Template not found.');
    }
}
