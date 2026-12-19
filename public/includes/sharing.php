<?php
// Sanctum Notes - public share tokens (P4-1).
//
// A note is shared while notes.share_token IS NOT NULL, the note is not trashed and share_expires_at is unset or
// in the future. share_allow_md / share_created_at are added lazily by notesEnsureShareColumns().

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/notes.php';
require_once __DIR__ . '/agent_policies.php';

/** Idempotently add notes.share_allow_md / notes.share_created_at (PRAGMA table_info guarded). */
function notesEnsureShareColumns(PDO $pdo): void
{
    $have = [];
    foreach ($pdo->query('PRAGMA table_info(notes)')->fetchAll(PDO::FETCH_ASSOC) as $col) {
        $have[(string)$col['name']] = true;
    }
    if (!isset($have['share_allow_md'])) {
        $pdo->exec('ALTER TABLE notes ADD COLUMN share_allow_md INTEGER NOT NULL DEFAULT 1');
    }
    if (!isset($have['share_created_at'])) {
        $pdo->exec('ALTER TABLE notes ADD COLUMN share_created_at TEXT DEFAULT NULL');
    }
}

function notesShareUrl(string $token): string
{
    return '/share.php?token=' . $token;
}

/** Parse an ISO-8601 timestamp into canonical UTC (Y-m-d\TH:i:s\Z). */
function notesNormalizeUtc(mixed $value, string $field): string
{
    if (!is_string($value) || trim($value) === '') {
        throw new NotesValidationException("$field must be an ISO-8601 timestamp.", 'validation.invalid_' . $field);
    }
    try {
        $dt = new DateTimeImmutable(trim($value), new DateTimeZone('UTC'));
    } catch (Throwable) {
        throw new NotesValidationException("$field must be an ISO-8601 timestamp.", 'validation.invalid_' . $field);
    }
    return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
}

/** @return array<string,mixed> */
function notesShareShape(array $r): array
{
    return [
        'note_id' => (int)$r['id'],
        'title' => $r['title'],
        'share_token' => $r['share_token'],
        'share_url' => notesShareUrl((string)$r['share_token']),
        'share_expires_at' => $r['share_expires_at'],
        'share_allow_md' => (bool)$r['share_allow_md'],
        'share_created_at' => $r['share_created_at'],
    ];
}

/**
 * Enable (or rotate) the public share link of a note. Opts: expires_at (ISO-8601) | expires_in_hours (1..8760),
 * allow_md (default true). Calling again issues a new token and invalidates the old one.
 *
 * @return array<string,mixed>
 */
function notesEnableNoteShare(PDO $pdo, array $actor, int $noteId, array $opts = []): array
{
    notesEnsureShareColumns($pdo);
    $note = notesRequireNoteAccess($actor, $noteId, $pdo);
    notesRequireAgentAction($pdo, $actor, 'share_note', $note['notebook_id']);
    if ($note['trashed_at'] !== null) {
        throw new NotesStateException('note.trashed', 'Trashed notes cannot be shared.');
    }
    $expires = null;
    if (isset($opts['expires_at']) && $opts['expires_at'] !== '') {
        $expires = notesNormalizeUtc($opts['expires_at'], 'expires_at');
    } elseif (isset($opts['expires_in_hours']) && $opts['expires_in_hours'] !== '') {
        $h = $opts['expires_in_hours'];
        if (!is_numeric($h) || (int)$h != $h || (int)$h < 1 || (int)$h > 8760) {
            throw new NotesValidationException('expires_in_hours must be an integer between 1 and 8760.', 'validation.invalid_expires_in_hours');
        }
        $expires = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+' . (int)$h . ' hours')->format('Y-m-d\TH:i:s\Z');
    }
    if ($expires !== null && $expires <= notesUtcNow()) {
        throw new NotesValidationException('Expiry must be in the future.', 'validation.invalid_expires_at');
    }
    $allowMd = !array_key_exists('allow_md', $opts) || notesParseBool($opts['allow_md'], 'allow_md');
    $token = bin2hex(random_bytes(16));
    $now = notesUtcNow();
    $pdo->prepare(
        'UPDATE notes SET share_token = :tok, share_expires_at = :exp, share_allow_md = :md, share_created_at = :t WHERE id = :id'
    )->execute([':tok' => $token, ':exp' => $expires, ':md' => $allowMd ? 1 : 0, ':t' => $now, ':id' => $noteId]);
    notesAuditLog((int)$actor['id'], 'note.share_enable', 'note', $noteId, ['expires_at' => $expires, 'allow_md' => $allowMd], null, $pdo);
    $stmt = $pdo->prepare('SELECT id, title, share_token, share_expires_at, share_allow_md, share_created_at FROM notes WHERE id = :id');
    $stmt->execute([':id' => $noteId]);
    return notesShareShape($stmt->fetch(PDO::FETCH_ASSOC));
}

/** @return array{note_id:int,revoked:bool} */
function notesRevokeNoteShare(PDO $pdo, array $actor, int $noteId): array
{
    notesEnsureShareColumns($pdo);
    $note = notesRequireNoteAccess($actor, $noteId, $pdo);
    notesRequireAgentAction($pdo, $actor, 'share_note', $note['notebook_id']);
    $stmt = $pdo->prepare('SELECT share_token FROM notes WHERE id = :id');
    $stmt->execute([':id' => $noteId]);
    $was = $stmt->fetchColumn() !== null;
    $pdo->prepare('UPDATE notes SET share_token = NULL, share_expires_at = NULL, share_allow_md = 1, share_created_at = NULL WHERE id = :id')
        ->execute([':id' => $noteId]);
    notesAuditLog((int)$actor['id'], 'note.share_revoke', 'note', $noteId, ['was_shared' => $was], null, $pdo);
    return ['note_id' => $noteId, 'revoked' => $was];
}

/**
 * Active (non-expired, non-trashed) shares: the caller's own, or every one for a human admin.
 *
 * @return list<array<string,mixed>>
 */
function notesListSharedNotes(PDO $pdo, array $actor): array
{
    notesEnsureShareColumns($pdo);
    notesRequireAgentAction($pdo, $actor, 'read_note');
    $sql = 'SELECT n.id, n.title, n.share_token, n.share_expires_at, n.share_allow_md, n.share_created_at, n.notebook_id
            FROM notes n JOIN notebooks nb ON nb.id = n.notebook_id
            WHERE n.share_token IS NOT NULL AND n.trashed_at IS NULL
              AND (n.share_expires_at IS NULL OR n.share_expires_at > :now)'
        . (notesUserIsAdmin($actor) ? '' : ' AND nb.owner_user_id = :uid')
        . ' ORDER BY COALESCE(n.share_created_at, n.updated_at) DESC, n.id DESC';
    $params = [':now' => notesUtcNow()];
    if (!notesUserIsAdmin($actor)) {
        $params[':uid'] = (int)$actor['id'];
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return array_map(static fn(array $r): array => notesShareShape($r) + ['notebook_id' => (int)$r['notebook_id']], $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Resolve a public token to a safe public payload, or null when unknown / revoked / expired / trashed.
 *
 * @return array<string,mixed>|null
 */
function notesResolveShareToken(PDO $pdo, string $token): ?array
{
    if (preg_match('/^[A-Za-z0-9_-]{16,128}$/', $token) !== 1) {
        return null;
    }
    notesEnsureShareColumns($pdo);
    $stmt = $pdo->prepare(
        'SELECT id, title, body_md, share_token, share_expires_at, share_allow_md, share_created_at, created_at, updated_at, trashed_at
         FROM notes WHERE share_token = :t'
    );
    $stmt->execute([':t' => $token]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false || !hash_equals((string)$row['share_token'], $token)) {
        return null;
    }
    if ($row['trashed_at'] !== null || ($row['share_expires_at'] !== null && (string)$row['share_expires_at'] <= notesUtcNow())) {
        return null;
    }
    $id = (int)$row['id'];
    $tags = $pdo->prepare('SELECT tag FROM note_tags WHERE note_id = :id ORDER BY normalized_tag');
    $tags->execute([':id' => $id]);
    $att = $pdo->prepare('SELECT id, file_name, mime_type, size_bytes FROM note_attachments WHERE note_id = :id ORDER BY id');
    $att->execute([':id' => $id]);
    $attachments = [];
    foreach ($att->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $attachments[] = [
            'id' => (int)$a['id'],
            'file_name' => $a['file_name'],
            'mime_type' => $a['mime_type'],
            'size_bytes' => (int)$a['size_bytes'],
            'asset_url' => '/api/get-asset.php?id=' . (int)$a['id'] . '&token=' . $token,
        ];
    }
    return [
        'note_id' => $id,
        'title' => $row['title'],
        'body_md' => $row['body_md'],
        'tags' => $tags->fetchAll(PDO::FETCH_COLUMN),
        'created_at' => $row['created_at'],
        'updated_at' => $row['updated_at'],
        'share_expires_at' => $row['share_expires_at'],
        'allow_md' => (bool)$row['share_allow_md'],
        'attachments' => $attachments,
    ];
}
