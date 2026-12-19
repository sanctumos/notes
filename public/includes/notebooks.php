<?php
// Sanctum Notes - notebooks CRUD, slugs, color tokens, shared domain exceptions and validators.

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/audit.php';

const NOTES_COLOR_TOKENS = ['note-1', 'note-2', 'note-3', 'note-4', 'note-5', 'note-6'];

/** Base class for expected, API-mappable failures. */
class NotesDomainException extends RuntimeException
{
    public function __construct(public string $errorCode, string $message, public int $httpStatus = 400)
    {
        parent::__construct($message);
    }
}

class NotesValidationException extends NotesDomainException
{
    public function __construct(string $message, string $errorCode = 'validation.invalid')
    {
        parent::__construct($errorCode, $message, 400);
    }
}

class NotesNotFoundException extends NotesDomainException
{
    public function __construct(string $errorCode, string $message)
    {
        parent::__construct($errorCode, $message, 404);
    }
}

/** The request is valid but conflicts with current state (archived notebook, trashed note, ...). */
class NotesStateException extends NotesDomainException
{
    public function __construct(string $errorCode, string $message)
    {
        parent::__construct($errorCode, $message, 409);
    }
}

/** Thrown by notesUpdateNote when `expected_version` no longer matches. API answers HTTP 409. */
class NotesVersionConflictException extends NotesDomainException
{
    /** @param array<string,mixed> $currentNote */
    public function __construct(public array $currentNote, public int $expectedVersion)
    {
        parent::__construct('note.version_conflict', 'Note was modified by someone else (version mismatch).', 409);
    }
}

/** Run $fn in a transaction (joins an outer one when already open). */
function notesTransaction(PDO $pdo, callable $fn): mixed
{
    if ($pdo->inTransaction()) {
        return $fn();
    }
    $pdo->beginTransaction();
    try {
        $result = $fn();
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** Validate/normalise free text. Returns trimmed string ('' allowed unless $required). */
function notesCleanText(mixed $value, string $field, int $max, bool $required = false): string
{
    if ($value === null) {
        $value = '';
    }
    if (!is_scalar($value) || is_bool($value)) {
        throw new NotesValidationException("$field must be text.", 'validation.invalid_' . $field);
    }
    $text = trim((string)$value);
    if ($required && $text === '') {
        throw new NotesValidationException("$field is required.", 'validation.invalid_' . $field);
    }
    if (mb_strlen($text) > $max) {
        throw new NotesValidationException("$field must be at most $max characters.", 'validation.invalid_' . $field);
    }
    return $text;
}

/** Strict boolean parser for JSON/form/query values. */
function notesParseBool(mixed $value, string $field = 'value'): bool
{
    if (is_bool($value)) {
        return $value;
    }
    if (is_int($value) && ($value === 0 || $value === 1)) {
        return $value === 1;
    }
    if (is_string($value)) {
        $v = strtolower(trim($value));
        if (in_array($v, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($v, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }
    }
    throw new NotesValidationException("$field must be a boolean.", 'validation.invalid_' . $field);
}

function notesValidateColorToken(mixed $token): string
{
    if (!is_string($token) || !in_array($token, NOTES_COLOR_TOKENS, true)) {
        throw new NotesValidationException(
            'color_token must be one of: ' . implode(', ', NOTES_COLOR_TOKENS) . '.',
            'validation.invalid_color_token'
        );
    }
    return $token;
}

/** Lowercase, unicode-letter/number slug; falls back to $fallback when nothing is left. */
function notesSlugify(string $text, string $fallback = 'untitled'): string
{
    $slug = preg_replace('/[^\p{L}\p{N}]+/u', '-', mb_strtolower(trim($text))) ?? '';
    $slug = trim($slug, '-');
    if (mb_strlen($slug) > 80) {
        $slug = trim(mb_substr($slug, 0, 80), '-');
    }
    return $slug === '' ? $fallback : $slug;
}

/** Make $base unique in $table.slug (optionally scoped by one extra column). */
function notesUniqueSlug(PDO $pdo, string $table, string $base, ?string $scopeColumn = null, ?int $scopeValue = null, ?int $excludeId = null): string
{
    if (!in_array($table, ['notebooks', 'notes'], true) || !in_array($scopeColumn, [null, 'notebook_id'], true)) {
        throw new InvalidArgumentException('Unsupported slug scope.');
    }
    $sql = "SELECT COUNT(*) FROM $table WHERE slug = :s" . ($scopeColumn ? " AND $scopeColumn = :scope" : '') . ($excludeId ? ' AND id != :ex' : '');
    $stmt = $pdo->prepare($sql);
    $candidate = $base;
    for ($n = 2; ; $n++) {
        $params = [':s' => $candidate];
        if ($scopeColumn) {
            $params[':scope'] = $scopeValue;
        }
        if ($excludeId) {
            $params[':ex'] = $excludeId;
        }
        $stmt->execute($params);
        if ((int)$stmt->fetchColumn() === 0) {
            return $candidate;
        }
        $candidate = $base . '-' . $n;
    }
}

/** @param array<string,mixed> $r @return array<string,mixed> */
function notesShapeNotebook(array $r): array
{
    return [
        'id' => (int)$r['id'],
        'owner_user_id' => (int)$r['owner_user_id'],
        'slug' => $r['slug'],
        'name' => $r['name'],
        'description' => $r['description'],
        'icon' => $r['icon'],
        'color_token' => $r['color_token'],
        'is_default' => (bool)$r['is_default'],
        'is_daily' => (bool)$r['is_daily'],
        'sort_order' => (int)$r['sort_order'],
        'archived_at' => $r['archived_at'],
        'note_count' => isset($r['note_count']) ? (int)$r['note_count'] : null,
        'created_at' => $r['created_at'],
        'updated_at' => $r['updated_at'],
    ];
}

function notesGetNotebook(int $id, ?PDO $db = null): ?array
{
    $db = $db ?? notesGetDb();
    $stmt = $db->prepare(
        'SELECT nb.*, (SELECT COUNT(*) FROM notes n WHERE n.notebook_id = nb.id AND n.trashed_at IS NULL) AS note_count
         FROM notebooks nb WHERE nb.id = :id'
    );
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : notesShapeNotebook($row);
}

/**
 * Filters: owner_user_id (int), include_archived (bool, default false).
 *
 * @return list<array<string,mixed>>
 */
function notesListNotebooks(array $filters = [], ?PDO $db = null): array
{
    $db = $db ?? notesGetDb();
    $where = [];
    $params = [];
    if (isset($filters['owner_user_id']) && $filters['owner_user_id'] !== '') {
        $where[] = 'nb.owner_user_id = :owner';
        $params[':owner'] = (int)$filters['owner_user_id'];
    }
    if (empty($filters['include_archived'])) {
        $where[] = 'nb.archived_at IS NULL';
    }
    $stmt = $db->prepare(
        'SELECT nb.*, (SELECT COUNT(*) FROM notes n WHERE n.notebook_id = nb.id AND n.trashed_at IS NULL) AS note_count
         FROM notebooks nb' . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . ' ORDER BY nb.is_default DESC, nb.is_daily DESC, nb.sort_order ASC, nb.name COLLATE NOCASE ASC, nb.id ASC'
    );
    $stmt->execute($params);
    return array_map('notesShapeNotebook', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

function notesInsertNotebook(PDO $pdo, int $ownerId, array $v, bool $isDefault, bool $isDaily): array
{
    $now = notesUtcNow();
    $slug = notesUniqueSlug($pdo, 'notebooks', notesSlugify($v['name'], 'notebook'));
    $sort = $v['sort_order'] ?? (int)$pdo->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM notebooks')->fetchColumn();
    $pdo->prepare(
        'INSERT INTO notebooks (owner_user_id, slug, name, description, icon, color_token, is_default, is_daily, sort_order, created_at, updated_at)
         VALUES (:o, :slug, :name, :d, :i, :c, :def, :daily, :sort, :t, :t)'
    )->execute([
        ':o' => $ownerId, ':slug' => $slug, ':name' => $v['name'], ':d' => $v['description'] ?? '',
        ':i' => $v['icon'] ?? '', ':c' => $v['color_token'] ?? 'note-1', ':def' => $isDefault ? 1 : 0,
        ':daily' => $isDaily ? 1 : 0, ':sort' => $sort, ':t' => $now,
    ]);
    return notesGetNotebook((int)$pdo->lastInsertId(), $pdo);
}

/** Validated subset of notebook fields. $partial: only keys present in $data. */
function notesValidateNotebookFields(array $data, bool $partial): array
{
    $v = [];
    if (!$partial || array_key_exists('name', $data)) {
        $v['name'] = notesCleanText($data['name'] ?? null, 'name', 100, true);
    }
    if (array_key_exists('description', $data)) {
        $v['description'] = notesCleanText($data['description'], 'description', 1000);
    }
    if (array_key_exists('icon', $data)) {
        $v['icon'] = notesCleanText($data['icon'], 'icon', 16);
    }
    if (array_key_exists('color_token', $data)) {
        $v['color_token'] = notesValidateColorToken($data['color_token']);
    }
    if (array_key_exists('sort_order', $data)) {
        if (!is_numeric($data['sort_order']) || (int)$data['sort_order'] != $data['sort_order']) {
            throw new NotesValidationException('sort_order must be an integer.', 'validation.invalid_sort_order');
        }
        $v['sort_order'] = (int)$data['sort_order'];
    }
    return $v;
}

function notesCreateNotebook(array $data, int $ownerUserId, ?PDO $db = null): array
{
    $db = $db ?? notesGetDb();
    $v = notesValidateNotebookFields($data, false);
    return notesTransaction($db, function () use ($db, $ownerUserId, $v): array {
        $nb = notesInsertNotebook($db, $ownerUserId, $v, false, false);
        notesAuditLog($ownerUserId, 'notebook.create', 'notebook', $nb['id'], ['name' => $nb['name']], null, $db);
        return $nb;
    });
}

/** Update name/description/icon/color_token/sort_order. Slug is stable. Returns null when not found. */
function notesUpdateNotebook(int $id, array $fields, ?int $actorUserId = null, ?PDO $db = null): ?array
{
    $db = $db ?? notesGetDb();
    $current = notesGetNotebook($id, $db);
    if ($current === null) {
        return null;
    }
    $v = notesValidateNotebookFields($fields, true);
    if ($v === []) {
        return $current;
    }
    $sets = [];
    $params = [':id' => $id, ':t' => notesUtcNow()];
    foreach ($v as $col => $val) {
        $sets[] = "$col = :$col";
        $params[":$col"] = $val;
    }
    $db->prepare('UPDATE notebooks SET ' . implode(', ', $sets) . ', updated_at = :t WHERE id = :id')->execute($params);
    notesAuditLog($actorUserId, 'notebook.update', 'notebook', $id, ['fields' => array_keys($v)], null, $db);
    return notesGetNotebook($id, $db);
}

/** Archive (default) or unarchive. Default and daily notebooks cannot be archived. Null when not found. */
function notesArchiveNotebook(int $id, bool $archive = true, ?int $actorUserId = null, ?PDO $db = null): ?array
{
    $db = $db ?? notesGetDb();
    $nb = notesGetNotebook($id, $db);
    if ($nb === null) {
        return null;
    }
    if ($archive && ($nb['is_default'] || $nb['is_daily'])) {
        throw new NotesStateException('notebook.protected', 'The default and daily notebooks cannot be archived.');
    }
    $db->prepare('UPDATE notebooks SET archived_at = :a, updated_at = :t WHERE id = :id')
        ->execute([':a' => $archive ? notesUtcNow() : null, ':t' => notesUtcNow(), ':id' => $id]);
    notesAuditLog($actorUserId, $archive ? 'notebook.archive' : 'notebook.unarchive', 'notebook', $id, [], null, $db);
    return notesGetNotebook($id, $db);
}

function notesEnsureSystemNotebook(int $ownerId, string $flag, array $values, ?PDO $db): array
{
    $db = $db ?? notesGetDb();
    return notesTransaction($db, function () use ($db, $ownerId, $flag, $values): array {
        $stmt = $db->prepare("SELECT id FROM notebooks WHERE owner_user_id = :o AND $flag = 1 ORDER BY id LIMIT 1");
        $stmt->execute([':o' => $ownerId]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            return notesGetNotebook((int)$id, $db);
        }
        return notesInsertNotebook($db, $ownerId, $values, $flag === 'is_default', $flag === 'is_daily');
    });
}

/** The owner's Inbox notebook; created on first use. */
function notesGetDefaultNotebook(int $ownerUserId, ?PDO $db = null): array
{
    return notesEnsureSystemNotebook($ownerUserId, 'is_default', ['name' => 'Inbox', 'description' => 'Default capture notebook.', 'color_token' => 'note-1', 'sort_order' => 0], $db);
}

/** The owner's Daily Notes notebook; created on first use. */
function notesGetDailyNotebook(int $ownerUserId, ?PDO $db = null): array
{
    return notesEnsureSystemNotebook($ownerUserId, 'is_daily', ['name' => 'Daily Notes', 'description' => 'One note per day.', 'color_token' => 'note-2', 'sort_order' => 1], $db);
}
