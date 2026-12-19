<?php
// Sanctum Notes - notes CRUD, optimistic locking, trash/restore, provenance, FTS sync, API helpers.
//
// Optional integration hooks (called only when defined, so later slices wire in without edits here):
//   notesSyncNoteIndexes(PDO $pdo, int $noteId): void                       (P2-2: links/tags)
//   notesEmitOutboxEvent(PDO $pdo, string $eventType, string $entityType,
//                        int $entityId, array $payload, ?int $actorUserId): void   (P3-2: outbox)
// Both run inside the same transaction as the note write.

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/notebooks.php';
require_once __DIR__ . '/diff.php';
require_once __DIR__ . '/revisions.php';

const NOTES_NOTE_TYPES = ['note', 'daily', 'clipping', 'template'];
const NOTES_SOURCE_TYPES = ['human', 'agent', 'omi', 'web_clip', 'import', 'api'];
const NOTES_MAX_BODY_BYTES = 1048576;

/** @param array<string,mixed> $r @return array<string,mixed> */
function notesShapeNote(array $r): array
{
    return [
        'id' => (int)$r['id'],
        'notebook_id' => (int)$r['notebook_id'],
        'slug' => $r['slug'],
        'title' => $r['title'],
        'body_md' => $r['body_md'],
        'note_type' => $r['note_type'],
        'daily_date' => $r['daily_date'],
        'is_pinned' => (bool)$r['is_pinned'],
        'is_archived' => (bool)$r['is_archived'],
        'trashed_at' => $r['trashed_at'],
        'version' => (int)$r['version'],
        'source_type' => $r['source_type'],
        'source_ref' => $r['source_ref'],
        'source_url' => $r['source_url'],
        'created_by_user_id' => (int)$r['created_by_user_id'],
        'updated_by_user_id' => (int)$r['updated_by_user_id'],
        'created_at' => $r['created_at'],
        'updated_at' => $r['updated_at'],
    ];
}

function notesGetNote(int $id, ?PDO $db = null): ?array
{
    $db = $db ?? notesGetDb();
    $stmt = $db->prepare('SELECT * FROM notes WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : notesShapeNote($row);
}

function notesRequireNote(int $id, PDO $db): array
{
    $note = notesGetNote($id, $db);
    if ($note === null) {
        throw new NotesNotFoundException('note.not_found', 'Note not found.');
    }
    return $note;
}

// ---------------------------------------------------------------------------------------------
// Validation
// ---------------------------------------------------------------------------------------------

function notesValidateDate(mixed $value): string
{
    if (is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1 && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        return $value;
    }
    throw new NotesValidationException('daily_date must be a valid YYYY-MM-DD date.', 'validation.invalid_daily_date');
}

function notesDeriveTitle(string $body): string
{
    foreach (preg_split('/\R/u', $body) ?: [] as $line) {
        $line = trim(ltrim(trim($line), '#'));
        if ($line !== '') {
            return mb_substr($line, 0, 120);
        }
    }
    return 'Untitled';
}

/**
 * Validate the writable note fields present in $data.
 *
 * @return array<string,mixed>
 */
function notesValidateNoteFields(array $data): array
{
    $v = [];
    if (array_key_exists('title', $data)) {
        $v['title'] = notesCleanText($data['title'], 'title', 300);
    }
    if (array_key_exists('body_md', $data)) {
        if (!is_string($data['body_md'])) {
            throw new NotesValidationException('body_md must be a string.', 'validation.invalid_body_md');
        }
        if (strlen($data['body_md']) > NOTES_MAX_BODY_BYTES) {
            throw new NotesValidationException('body_md is too large (max 1 MiB).', 'validation.invalid_body_md');
        }
        $v['body_md'] = $data['body_md'];
    }
    if (array_key_exists('notebook_id', $data)) {
        if (!is_numeric($data['notebook_id']) || (int)$data['notebook_id'] < 1) {
            throw new NotesValidationException('notebook_id must be a positive integer.', 'validation.invalid_notebook_id');
        }
        $v['notebook_id'] = (int)$data['notebook_id'];
    }
    if (array_key_exists('note_type', $data)) {
        if (!in_array($data['note_type'], NOTES_NOTE_TYPES, true)) {
            throw new NotesValidationException('note_type must be one of: ' . implode(', ', NOTES_NOTE_TYPES) . '.', 'validation.invalid_note_type');
        }
        $v['note_type'] = $data['note_type'];
    }
    if (array_key_exists('daily_date', $data)) {
        $v['daily_date'] = $data['daily_date'] === null ? null : notesValidateDate($data['daily_date']);
    }
    foreach (['is_pinned', 'is_archived'] as $flag) {
        if (array_key_exists($flag, $data)) {
            $v[$flag] = notesParseBool($data[$flag], $flag) ? 1 : 0;
        }
    }
    if (array_key_exists('source_type', $data)) {
        if (!in_array($data['source_type'], NOTES_SOURCE_TYPES, true)) {
            throw new NotesValidationException('source_type must be one of: ' . implode(', ', NOTES_SOURCE_TYPES) . '.', 'validation.invalid_source_type');
        }
        $v['source_type'] = $data['source_type'];
    }
    if (array_key_exists('source_ref', $data)) {
        $ref = notesCleanText($data['source_ref'], 'source_ref', 500);
        $v['source_ref'] = $ref === '' ? null : $ref;
    }
    if (array_key_exists('source_url', $data)) {
        $url = notesCleanText($data['source_url'], 'source_url', 2000);
        if ($url !== '' && (preg_match('#^https?://[^\s]+$#i', $url) !== 1)) {
            throw new NotesValidationException('source_url must be an http(s) URL.', 'validation.invalid_source_url');
        }
        $v['source_url'] = $url === '' ? null : $url;
    }
    return $v;
}

function notesRequireWritableNotebook(int $notebookId, PDO $db): array
{
    $nb = notesGetNotebook($notebookId, $db);
    if ($nb === null) {
        throw new NotesNotFoundException('notebook.not_found', 'Notebook not found.');
    }
    if ($nb['archived_at'] !== null) {
        throw new NotesStateException('notebook.archived', 'Notebook is archived.');
    }
    return $nb;
}

function notesAssertDailyDateFree(string $date, ?int $exceptNoteId, PDO $db): void
{
    $stmt = $db->prepare('SELECT id FROM notes WHERE daily_date = :d AND trashed_at IS NULL AND id != :id LIMIT 1');
    $stmt->execute([':d' => $date, ':id' => $exceptNoteId ?? 0]);
    if ($stmt->fetchColumn() !== false) {
        throw new NotesStateException('note.daily_exists', "A daily note for $date already exists.");
    }
}

// ---------------------------------------------------------------------------------------------
// Index / hook plumbing
// ---------------------------------------------------------------------------------------------

/** Remove a note from the FTS index. */
function notesDeleteFtsRow(PDO $pdo, int $noteId): void
{
    $pdo->prepare('DELETE FROM notes_fts WHERE note_id = :id')->execute([':id' => $noteId]);
}

/** (Re)build the note's FTS5 row. Trashed or missing notes are removed from the index. */
function notesUpsertFtsRow(PDO $pdo, int $noteId): void
{
    notesDeleteFtsRow($pdo, $noteId);
    $stmt = $pdo->prepare('SELECT title, body_md, trashed_at FROM notes WHERE id = :id');
    $stmt->execute([':id' => $noteId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false || $row['trashed_at'] !== null) {
        return;
    }
    $tags = $pdo->prepare('SELECT tag FROM note_tags WHERE note_id = :id ORDER BY normalized_tag');
    $tags->execute([':id' => $noteId]);
    $pdo->prepare('INSERT INTO notes_fts (note_id, title, body_md, tags_text) VALUES (:id, :t, :b, :tags)')->execute([
        ':id' => $noteId, ':t' => $row['title'], ':b' => $row['body_md'], ':tags' => implode(' ', $tags->fetchAll(PDO::FETCH_COLUMN)),
    ]);
}

function notesAfterNoteWrite(PDO $pdo, int $noteId, string $event, ?int $actorId, array $payload = []): void
{
    notesUpsertFtsRow($pdo, $noteId);
    if (function_exists('notesSyncNoteIndexes')) {
        notesSyncNoteIndexes($pdo, $noteId);
    }
    if (function_exists('notesEmitOutboxEvent')) {
        notesEmitOutboxEvent($pdo, $event, 'note', $noteId, $payload + ['note_id' => $noteId], $actorId);
    }
}

// ---------------------------------------------------------------------------------------------
// CRUD
// ---------------------------------------------------------------------------------------------

/**
 * Create a note (version 1 + first revision). $data: title, body_md, notebook_id (default: owner's Inbox,
 * or Daily Notes for note_type=daily), note_type, daily_date, is_pinned, is_archived, source_type/ref/url.
 */
function notesCreateNote(array $data, int $userId, ?PDO $db = null): array
{
    $db = $db ?? notesGetDb();
    $v = notesValidateNoteFields($data);
    $type = $v['note_type'] ?? 'note';
    $body = $v['body_md'] ?? '';
    $title = ($v['title'] ?? '') !== '' ? $v['title'] : notesDeriveTitle($body);
    $daily = null;
    if ($type === 'daily') {
        $daily = $v['daily_date'] ?? (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d');
    }

    return notesTransaction($db, function () use ($db, $v, $type, $body, $title, $daily, $userId): array {
        if (isset($v['notebook_id'])) {
            $nb = notesRequireWritableNotebook($v['notebook_id'], $db);
        } else {
            $nb = $type === 'daily' ? notesGetDailyNotebook($userId, $db) : notesGetDefaultNotebook($userId, $db);
        }
        if ($daily !== null) {
            notesAssertDailyDateFree($daily, null, $db);
        }
        $now = notesUtcNow();
        $slug = notesUniqueSlug($db, 'notes', notesSlugify($title, 'untitled'), 'notebook_id', $nb['id']);
        $db->prepare(
            'INSERT INTO notes (notebook_id, slug, title, body_md, note_type, daily_date, is_pinned, is_archived, version,
                source_type, source_ref, source_url, created_by_user_id, updated_by_user_id, created_at, updated_at)
             VALUES (:nb, :slug, :title, :body, :type, :daily, :pin, :arch, 1, :st, :sr, :su, :u, :u, :t, :t)'
        )->execute([
            ':nb' => $nb['id'], ':slug' => $slug, ':title' => $title, ':body' => $body, ':type' => $type, ':daily' => $daily,
            ':pin' => $v['is_pinned'] ?? 0, ':arch' => $v['is_archived'] ?? 0, ':st' => $v['source_type'] ?? 'human',
            ':sr' => $v['source_ref'] ?? null, ':su' => $v['source_url'] ?? null, ':u' => $userId, ':t' => $now,
        ]);
        $note = notesRequireNote((int)$db->lastInsertId(), $db);
        notesCreateRevision($note, 'Created', $userId, $db);
        notesAfterNoteWrite($db, $note['id'], 'note.created', $userId, ['version' => 1, 'notebook_id' => $note['notebook_id']]);
        notesAuditLog($userId, 'note.create', 'note', $note['id'], ['notebook_id' => $note['notebook_id'], 'source_type' => $note['source_type']], null, $db);
        return $note;
    });
}

/**
 * Update a note. Every effective change bumps `version` and appends an immutable revision.
 * When $expectedVersion is given and differs from the stored version a NotesVersionConflictException
 * (HTTP 409) carrying the current note is thrown and nothing is written. A no-op update returns the note unchanged.
 * `change_summary` (string) may be included in $fields.
 */
function notesUpdateNote(int $id, array $fields, int $userId, ?int $expectedVersion = null, ?PDO $db = null, bool $forceRevision = false): array
{
    $db = $db ?? notesGetDb();
    $summary = notesCleanText($fields['change_summary'] ?? '', 'change_summary', 500);
    $v = notesValidateNoteFields($fields);
    if (array_key_exists('title', $v) && $v['title'] === '') {
        throw new NotesValidationException('title is required.', 'validation.invalid_title');
    }

    return notesTransaction($db, function () use ($db, $id, $v, $userId, $expectedVersion, $summary, $forceRevision): array {
        $note = notesRequireNote($id, $db);
        if ($expectedVersion !== null && $expectedVersion !== $note['version']) {
            throw new NotesVersionConflictException($note, $expectedVersion);
        }
        if ($note['trashed_at'] !== null) {
            throw new NotesStateException('note.trashed', 'Note is in the trash; restore it before editing.');
        }
        if (isset($v['notebook_id']) && $v['notebook_id'] !== $note['notebook_id']) {
            notesRequireWritableNotebook($v['notebook_id'], $db);
        } else {
            unset($v['notebook_id']);
        }

        $type = $v['note_type'] ?? $note['note_type'];
        if ($type === 'daily') {
            $v['daily_date'] ??= $note['daily_date'] ?? (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d');
            if ($v['daily_date'] !== $note['daily_date']) {
                notesAssertDailyDateFree($v['daily_date'], $id, $db);
            }
        } else {
            $v['daily_date'] = null;
        }

        $changes = [];
        foreach ($v as $col => $val) {
            $cur = $note[$col];
            if (is_bool($cur)) {
                $cur = $cur ? 1 : 0;
            }
            if ($cur !== $val) {
                $changes[$col] = $val;
            }
        }
        if ($changes === [] && !$forceRevision) {
            return $note;
        }

        $changes['version'] = $note['version'] + 1;
        $changes['updated_by_user_id'] = $userId;
        $changes['updated_at'] = notesUtcNow();
        $sets = [];
        $params = [':id' => $id, ':cur' => $note['version']];
        foreach ($changes as $col => $val) {
            $sets[] = "$col = :v_$col";
            $params[":v_$col"] = $val;
        }
        $stmt = $db->prepare('UPDATE notes SET ' . implode(', ', $sets) . ' WHERE id = :id AND version = :cur');
        $stmt->execute($params);
        if ($stmt->rowCount() !== 1) {
            throw new NotesVersionConflictException(notesRequireNote($id, $db), $expectedVersion ?? $note['version']);
        }

        $updated = notesRequireNote($id, $db);
        $changed = array_values(array_diff(array_keys($changes), ['version', 'updated_by_user_id', 'updated_at']));
        notesCreateRevision($updated, $summary !== '' ? $summary : ('Updated: ' . ($changed ? implode(', ', $changed) : 'no field changes')), $userId, $db);
        notesAfterNoteWrite($db, $id, 'note.updated', $userId, ['version' => $updated['version'], 'changed' => $changed]);
        notesAuditLog($userId, 'note.update', 'note', $id, ['version' => $updated['version'], 'changed' => $changed], null, $db);
        return $updated;
    });
}

/**
 * Append text to the end of the note body (blank line separated) as a new version + revision.
 * $meta may carry source_type, source_ref, source_url, change_summary.
 */
function notesAppendToNote(int $id, string $text, int $userId, ?int $expectedVersion = null, array $meta = [], ?PDO $db = null): array
{
    $db = $db ?? notesGetDb();
    if (trim($text) === '') {
        throw new NotesValidationException('text is required.', 'validation.invalid_text');
    }
    return notesTransaction($db, function () use ($db, $id, $text, $userId, $expectedVersion, $meta): array {
        $note = notesRequireNote($id, $db);
        $body = $note['body_md'] === '' ? $text : rtrim($note['body_md'], "\n") . "\n\n" . $text;
        $fields = array_intersect_key($meta, array_flip(['source_type', 'source_ref', 'source_url']));
        $fields['body_md'] = $body;
        $fields['change_summary'] = $meta['change_summary'] ?? 'Appended text';
        return notesUpdateNote($id, $fields, $userId, $expectedVersion, $db);
    });
}

/**
 * Filters: notebook_id, owner_user_id, note_type, pinned (bool), archived/trashed (bool|'any', default false),
 * source_type, limit (1..200, default 50), offset. Pinned first, then most recently updated.
 *
 * @return list<array<string,mixed>>
 */
function notesListNotes(array $filters = [], ?PDO $db = null): array
{
    $db = $db ?? notesGetDb();
    $where = [];
    $params = [];
    $present = static fn(string $k): bool => isset($filters[$k]) && $filters[$k] !== '';

    if ($present('notebook_id')) {
        $where[] = 'n.notebook_id = :nb';
        $params[':nb'] = (int)$filters['notebook_id'];
    }
    if ($present('owner_user_id')) {
        $where[] = 'nb.owner_user_id = :owner';
        $params[':owner'] = (int)$filters['owner_user_id'];
    }
    if ($present('note_type')) {
        if (!in_array($filters['note_type'], NOTES_NOTE_TYPES, true)) {
            throw new NotesValidationException('Invalid note_type filter.', 'validation.invalid_note_type');
        }
        $where[] = 'n.note_type = :type';
        $params[':type'] = $filters['note_type'];
    }
    if ($present('source_type')) {
        if (!in_array($filters['source_type'], NOTES_SOURCE_TYPES, true)) {
            throw new NotesValidationException('Invalid source_type filter.', 'validation.invalid_source_type');
        }
        $where[] = 'n.source_type = :st';
        $params[':st'] = $filters['source_type'];
    }
    if ($present('pinned')) {
        $where[] = 'n.is_pinned = :pin';
        $params[':pin'] = notesParseBool($filters['pinned'], 'pinned') ? 1 : 0;
    }
    $archived = $present('archived') && $filters['archived'] === 'any' ? null : ($present('archived') ? notesParseBool($filters['archived'], 'archived') : false);
    if ($archived !== null) {
        $where[] = 'n.is_archived = ' . ($archived ? '1' : '0');
    }
    $trashed = $present('trashed') && $filters['trashed'] === 'any' ? null : ($present('trashed') ? notesParseBool($filters['trashed'], 'trashed') : false);
    if ($trashed !== null) {
        $where[] = 'n.trashed_at IS ' . ($trashed ? 'NOT NULL' : 'NULL');
    }
    $limit = $present('limit') && is_numeric($filters['limit']) ? max(1, min(200, (int)$filters['limit'])) : 50;
    $offset = $present('offset') && is_numeric($filters['offset']) ? max(0, (int)$filters['offset']) : 0;

    $stmt = $db->prepare(
        'SELECT n.* FROM notes n JOIN notebooks nb ON nb.id = n.notebook_id'
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . ' ORDER BY n.is_pinned DESC, n.updated_at DESC, n.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset
    );
    $stmt->execute($params);
    return array_map('notesShapeNote', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/** Move to trash (idempotent). Version is unchanged; the note leaves the FTS index. */
function notesTrashNote(int $id, int $userId, ?PDO $db = null): array
{
    $db = $db ?? notesGetDb();
    return notesTransaction($db, function () use ($db, $id, $userId): array {
        $note = notesRequireNote($id, $db);
        if ($note['trashed_at'] !== null) {
            return $note;
        }
        $db->prepare('UPDATE notes SET trashed_at = :t, updated_at = :t, updated_by_user_id = :u WHERE id = :id')
            ->execute([':t' => notesUtcNow(), ':u' => $userId, ':id' => $id]);
        notesAfterNoteWrite($db, $id, 'note.trashed', $userId);
        notesAuditLog($userId, 'note.trash', 'note', $id, [], null, $db);
        return notesRequireNote($id, $db);
    });
}

/** Restore from trash (idempotent). */
function notesRestoreNote(int $id, int $userId, ?PDO $db = null): array
{
    $db = $db ?? notesGetDb();
    return notesTransaction($db, function () use ($db, $id, $userId): array {
        $note = notesRequireNote($id, $db);
        if ($note['trashed_at'] === null) {
            return $note;
        }
        if ($note['daily_date'] !== null) {
            notesAssertDailyDateFree($note['daily_date'], $id, $db);
        }
        $db->prepare('UPDATE notes SET trashed_at = NULL, updated_at = :t, updated_by_user_id = :u WHERE id = :id')
            ->execute([':t' => notesUtcNow(), ':u' => $userId, ':id' => $id]);
        notesAfterNoteWrite($db, $id, 'note.restored', $userId);
        notesAuditLog($userId, 'note.restore', 'note', $id, [], null, $db);
        return notesRequireNote($id, $db);
    });
}

/** Permanently delete (revisions, links, tags cascade). Requires the note to be trashed unless $force. */
function notesDeleteNoteForever(int $id, int $userId, bool $force = false, ?PDO $db = null): void
{
    $db = $db ?? notesGetDb();
    notesTransaction($db, function () use ($db, $id, $userId, $force): void {
        $note = notesRequireNote($id, $db);
        if ($note['trashed_at'] === null && !$force) {
            throw new NotesStateException('note.not_trashed', 'Trash the note first, or pass force=true.');
        }
        // Outbox first so consumers can still resolve the entity; then drop index rows and the note.
        if (function_exists('notesEmitOutboxEvent')) {
            notesEmitOutboxEvent($db, 'note.deleted', 'note', $id, ['note_id' => $id, 'title' => $note['title']], $userId);
        }
        notesDeleteFtsRow($db, $id);
        $db->prepare('DELETE FROM notes WHERE id = :id')->execute([':id' => $id]);
        notesAuditLog($userId, 'note.delete_forever', 'note', $id, ['title' => $note['title']], null, $db);
    });
}

/**
 * Restore an old revision's title/body as a NEW version (+ new revision). Past revisions are never modified.
 */
function notesRestoreRevision(int $noteId, int $version, int $userId, ?int $expectedVersion = null, ?PDO $db = null): array
{
    $db = $db ?? notesGetDb();
    return notesTransaction($db, function () use ($db, $noteId, $version, $userId, $expectedVersion): array {
        notesRequireNote($noteId, $db);
        $rev = notesGetRevision($noteId, $version, $db);
        if ($rev === null) {
            throw new NotesNotFoundException('revision.not_found', "Revision $version not found.");
        }
        $note = notesUpdateNote($noteId, [
            'title' => $rev['title'],
            'body_md' => $rev['body_md'],
            'change_summary' => "Restored from version $version",
        ], $userId, $expectedVersion, $db, true);
        notesAuditLog($userId, 'note.restore_revision', 'note', $noteId, ['from_version' => $version, 'version' => $note['version']], null, $db);
        return $note;
    });
}

// ---------------------------------------------------------------------------------------------
// API-layer helpers
// ---------------------------------------------------------------------------------------------

function notesUserIsAdmin(array $user): bool
{
    return ($user['role'] ?? '') === 'admin' && ($user['account_type'] ?? '') === 'human';
}

/** Owner or human admin. Anything else is reported as not found (no existence leak). */
function notesRequireNotebookAccess(array $user, int $notebookId, ?PDO $db = null): array
{
    $nb = notesGetNotebook($notebookId, $db);
    if ($nb === null || ($nb['owner_user_id'] !== (int)$user['id'] && !notesUserIsAdmin($user))) {
        throw new NotesNotFoundException('notebook.not_found', 'Notebook not found.');
    }
    return $nb;
}

function notesRequireNoteAccess(array $user, int $noteId, ?PDO $db = null): array
{
    $db = $db ?? notesGetDb();
    $note = notesGetNote($noteId, $db);
    if ($note === null) {
        throw new NotesNotFoundException('note.not_found', 'Note not found.');
    }
    try {
        notesRequireNotebookAccess($user, $note['notebook_id'], $db);
    } catch (NotesNotFoundException) {
        throw new NotesNotFoundException('note.not_found', 'Note not found.');
    }
    return $note;
}

/** Provenance default for the caller; agent accounts may never claim to be 'human'. */
function notesResolveSourceType(array $user, mixed $requested): string
{
    $isAgent = ($user['account_type'] ?? '') === 'agent';
    if ($requested === null || $requested === '') {
        return $isAgent ? 'agent' : (($user['auth_method'] ?? '') === 'api_key' ? 'api' : 'human');
    }
    return ($isAgent && $requested === 'human') ? 'agent' : (string)$requested;
}

/** Shared catch-all for API endpoints: maps domain exceptions to the standard error envelope. */
function notesApiHandleException(Throwable $e): void
{
    if ($e instanceof NotesApiResponse) {
        throw $e;
    }
    if ($e instanceof NotesVersionConflictException) {
        $extra = ['current_version' => $e->currentNote['version'], 'current_note' => $e->currentNote];
        notesApiError($e->errorCode, $e->getMessage(), 409, [
            'expected_version' => $e->expectedVersion,
        ] + $extra, $extra);
    }
    if ($e instanceof NotesDomainException) {
        notesApiError($e->errorCode, $e->getMessage(), $e->httpStatus);
    }
    notesApiError('server.error', 'Internal server error.', 500);
}
