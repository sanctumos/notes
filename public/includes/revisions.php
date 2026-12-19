<?php
// Sanctum Notes - immutable note revision snapshots and revision diffs.

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/notebooks.php';
require_once __DIR__ . '/diff.php';

/** @param array<string,mixed> $r @return array<string,mixed> */
function notesShapeRevision(array $r, bool $includeBody = true): array
{
    $out = [
        'id' => (int)$r['id'],
        'note_id' => (int)$r['note_id'],
        'version' => (int)$r['version'],
        'title' => $r['title'],
        'change_summary' => $r['change_summary'],
        'source_type' => $r['source_type'],
        'source_ref' => $r['source_ref'],
        'created_by_user_id' => (int)$r['created_by_user_id'],
        'created_at' => $r['created_at'],
        'body_length' => strlen((string)$r['body_md']),
    ];
    if ($includeBody) {
        $out['body_md'] = $r['body_md'];
    }
    return $out;
}

/**
 * Append an immutable snapshot of $note (a row/shape with id, version, title, body_md, source_type, source_ref).
 * Revisions are insert-only: no function in this codebase updates or deletes a single revision.
 */
function notesCreateRevision(array $note, string $changeSummary, ?int $userId, ?PDO $db = null): array
{
    $db = $db ?? notesGetDb();
    $db->prepare(
        'INSERT INTO note_revisions (note_id, version, title, body_md, change_summary, source_type, source_ref, created_by_user_id, created_at)
         VALUES (:n, :v, :t, :b, :s, :st, :sr, :u, :at)'
    )->execute([
        ':n' => $note['id'], ':v' => $note['version'], ':t' => $note['title'], ':b' => $note['body_md'],
        ':s' => mb_substr($changeSummary, 0, 500), ':st' => $note['source_type'] ?? 'human', ':sr' => $note['source_ref'] ?? null,
        ':u' => $userId ?? $note['updated_by_user_id'], ':at' => notesUtcNow(),
    ]);
    return notesGetRevisionById((int)$db->lastInsertId(), $db);
}

function notesGetRevisionById(int $id, PDO $db): array
{
    $stmt = $db->prepare('SELECT * FROM note_revisions WHERE id = :id');
    $stmt->execute([':id' => $id]);
    return notesShapeRevision($stmt->fetch(PDO::FETCH_ASSOC));
}

/**
 * Newest version first.
 *
 * @return list<array<string,mixed>>
 */
function notesListRevisions(int $noteId, int $limit = 50, int $offset = 0, bool $includeBody = false, ?PDO $db = null): array
{
    $db = $db ?? notesGetDb();
    $limit = max(1, min(200, $limit));
    $offset = max(0, $offset);
    $stmt = $db->prepare('SELECT * FROM note_revisions WHERE note_id = :n ORDER BY version DESC, id DESC LIMIT ' . $limit . ' OFFSET ' . $offset);
    $stmt->execute([':n' => $noteId]);
    return array_map(static fn(array $r): array => notesShapeRevision($r, $includeBody), $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/** The most recent snapshot recorded for $version of the note, or null. */
function notesGetRevision(int $noteId, int $version, ?PDO $db = null): ?array
{
    $db = $db ?? notesGetDb();
    $stmt = $db->prepare('SELECT * FROM note_revisions WHERE note_id = :n AND version = :v ORDER BY id DESC LIMIT 1');
    $stmt->execute([':n' => $noteId, ':v' => $version]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : notesShapeRevision($row);
}

function notesLatestRevisionVersion(int $noteId, PDO $db): int
{
    $stmt = $db->prepare('SELECT COALESCE(MAX(version), 0) FROM note_revisions WHERE note_id = :n');
    $stmt->execute([':n' => $noteId]);
    return (int)$stmt->fetchColumn();
}

/**
 * Diff two revisions of a note. $toVersion defaults to the latest; $fromVersion defaults to the one before it.
 * Version 0 means "empty note" (so the first revision diffs as a pure addition).
 *
 * @throws NotesNotFoundException when a requested version does not exist
 */
function notesDiffRevisions(int $noteId, ?int $fromVersion = null, ?int $toVersion = null, ?PDO $db = null): array
{
    $db = $db ?? notesGetDb();
    $to = $toVersion ?? notesLatestRevisionVersion($noteId, $db);
    $from = $fromVersion ?? max(0, $to - 1);
    if ($from < 0 || $to < 0) {
        throw new NotesValidationException('Versions must be >= 0.', 'validation.invalid_version');
    }
    $load = static function (int $v) use ($noteId, $db): array {
        if ($v === 0) {
            return ['title' => '', 'body_md' => ''];
        }
        $rev = notesGetRevision($noteId, $v, $db);
        if ($rev === null) {
            throw new NotesNotFoundException('revision.not_found', "Revision $v not found.");
        }
        return $rev;
    };
    $a = $load($from);
    $b = $load($to);
    $diff = notesDiffTexts($a['body_md'], $b['body_md'], "v$from", "v$to");
    return [
        'note_id' => $noteId,
        'from_version' => $from,
        'to_version' => $to,
        'from_title' => $a['title'],
        'to_title' => $b['title'],
        'title_changed' => $a['title'] !== $b['title'],
        'stats' => $diff['stats'],
        'ops' => $diff['ops'],
        'unified' => $diff['unified'],
    ];
}
