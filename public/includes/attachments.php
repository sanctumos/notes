<?php
// Sanctum Notes - note attachments: safe local upload, listing, authorized download, delete (P4-1).

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/notes.php';
require_once __DIR__ . '/agent_policies.php';
require_once __DIR__ . '/sharing.php';

if (!defined('NOTES_UPLOAD_DIR')) {
    define('NOTES_UPLOAD_DIR', notesEnv('NOTES_UPLOAD_DIR', NOTES_ASSET_STORAGE_DIR));
}
if (!defined('NOTES_MAX_UPLOAD_BYTES')) {
    define('NOTES_MAX_UPLOAD_BYTES', notesEnvInt('NOTES_MAX_UPLOAD_BYTES', NOTES_ASSET_MAX_BYTES));
}

/** Detected MIME => stored extension. */
const NOTES_ATTACHMENT_MIME_EXT = [
    'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp',
    'application/pdf' => 'pdf', 'text/plain' => 'txt', 'text/markdown' => 'md',
];
const NOTES_INLINE_MIMES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

/** Upload directory (overridable per process via $GLOBALS['__notes_upload_dir'], used by tests). */
function notesUploadDir(): string
{
    return rtrim((string)($GLOBALS['__notes_upload_dir'] ?? NOTES_UPLOAD_DIR), '/');
}

function notesMaxUploadBytes(): int
{
    return (int)($GLOBALS['__notes_max_upload_bytes'] ?? NOTES_MAX_UPLOAD_BYTES);
}

/** Create the upload dir (with a deny-all .htaccess as defence in depth) and return it. */
function notesEnsureUploadDir(): string
{
    $dir = notesUploadDir();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Cannot create upload directory.');
    }
    $ht = $dir . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "Require all denied\nOptions -Indexes\n");
    }
    return $dir;
}

/** Strip path components / control chars from a client-supplied file name. Never used for storage paths. */
function notesSanitizeFileName(string $name, string $fallback = 'file'): string
{
    $name = str_replace('\\', '/', $name);
    $name = basename($name);
    $name = preg_replace('/[\x00-\x1f\x7f"<>|?*:]+/u', '', $name) ?? '';
    $name = trim($name, " .\t");
    if (mb_strlen($name) > 150) {
        $name = mb_substr($name, 0, 150);
    }
    return $name === '' ? $fallback : $name;
}

/** @return array<string,mixed> */
function notesShapeAttachment(array $r): array
{
    $id = (int)$r['id'];
    $name = (string)$r['file_name'];
    $url = '/api/get-asset.php?id=' . $id;
    $isImage = in_array($r['mime_type'], NOTES_INLINE_MIMES, true);
    return [
        'id' => $id,
        'note_id' => (int)$r['note_id'],
        'uploaded_by_user_id' => (int)$r['uploaded_by_user_id'],
        'file_name' => $name,
        'mime_type' => $r['mime_type'],
        'size_bytes' => (int)$r['size_bytes'],
        'sha256' => $r['sha256'],
        'created_at' => $r['created_at'],
        'asset_url' => $url,
        'markdown' => $isImage
            ? '![' . str_replace(['[', ']'], '', $name) . '](' . $url . ')'
            : '[' . str_replace(['[', ']'], '', $name) . '](' . $url . ')',
    ];
}

/**
 * Detect the real MIME type from content. Only allowlisted types pass; text must be valid UTF-8 without NULs
 * (so HTML/SVG/scripts sniffed as text/html, image/svg+xml, ... are rejected).
 */
function notesDetectUploadMime(string $path, string $clientName): string
{
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string)$finfo->file($path);
    if (isset(NOTES_ATTACHMENT_MIME_EXT[$mime]) && $mime !== 'text/plain' && $mime !== 'text/markdown') {
        return $mime;
    }
    if ($mime === 'text/plain' || $mime === 'text/markdown') {
        $head = (string)file_get_contents($path, false, null, 0, 65536);
        if (str_contains($head, "\0") || !mb_check_encoding($head, 'UTF-8')) {
            throw new NotesValidationException('File content is not valid text.', 'attachment.invalid_type');
        }
        $ext = strtolower(pathinfo($clientName, PATHINFO_EXTENSION));
        return ($mime === 'text/markdown' || in_array($ext, ['md', 'markdown'], true)) ? 'text/markdown' : 'text/plain';
    }
    throw new NotesValidationException('File type is not allowed.', 'attachment.invalid_type');
}

/**
 * Store an uploaded file against a note. $fileInfo mirrors a $_FILES entry: tmp_name, name, size, error.
 *
 * @return array<string,mixed> attachment row + asset_url + markdown
 */
function notesUploadAttachment(PDO $pdo, array $actor, int $noteId, array $fileInfo): array
{
    $note = notesRequireNoteAccess($actor, $noteId, $pdo);
    notesRequireAgentAction($pdo, $actor, 'update_note', $note['notebook_id']);
    if ($note['trashed_at'] !== null) {
        throw new NotesStateException('note.trashed', 'Cannot attach files to a trashed note.');
    }
    $err = (int)($fileInfo['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        throw new NotesDomainException('attachment.too_large', 'File is too large.', 413);
    }
    $tmp = (string)($fileInfo['tmp_name'] ?? '');
    if ($err !== UPLOAD_ERR_OK || $tmp === '' || !is_file($tmp)) {
        throw new NotesValidationException('No file was uploaded.', 'attachment.missing_file');
    }
    $size = filesize($tmp);
    if ($size === false || $size === 0) {
        throw new NotesValidationException('Uploaded file is empty.', 'attachment.empty');
    }
    if ($size > notesMaxUploadBytes()) {
        throw new NotesDomainException('attachment.too_large', 'File exceeds the maximum upload size.', 413);
    }
    $clientName = notesSanitizeFileName((string)($fileInfo['name'] ?? ''));
    $mime = notesDetectUploadMime($tmp, $clientName);
    $ext = NOTES_ATTACHMENT_MIME_EXT[$mime];
    $displayName = $clientName;
    if (strtolower(pathinfo($displayName, PATHINFO_EXTENSION)) !== $ext && !($ext === 'jpg' && strtolower(pathinfo($displayName, PATHINFO_EXTENSION)) === 'jpeg')) {
        $displayName .= '.' . $ext; // name always agrees with the verified type
    }
    $sha = hash_file('sha256', $tmp);
    $dir = notesEnsureUploadDir();
    $stored = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!copy($tmp, $dir . '/' . $stored)) {
        throw new RuntimeException('Cannot store uploaded file.');
    }
    @chmod($dir . '/' . $stored, 0644);
    try {
        $pdo->prepare(
            'INSERT INTO note_attachments (note_id, uploaded_by_user_id, file_name, stored_name, mime_type, size_bytes, sha256, created_at)
             VALUES (:n, :u, :f, :s, :m, :z, :h, :t)'
        )->execute([':n' => $noteId, ':u' => (int)$actor['id'], ':f' => $displayName, ':s' => $stored, ':m' => $mime, ':z' => $size, ':h' => $sha, ':t' => notesUtcNow()]);
    } catch (Throwable $e) {
        @unlink($dir . '/' . $stored);
        throw $e;
    }
    $id = (int)$pdo->lastInsertId();
    notesAuditLog((int)$actor['id'], 'attachment.upload', 'attachment', $id, ['note_id' => $noteId, 'mime_type' => $mime, 'size_bytes' => $size], null, $pdo);
    return notesShapeAttachment(notesFetchAttachmentRow($pdo, $id) ?? []);
}

/** @return array<string,mixed>|null raw row */
function notesFetchAttachmentRow(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM note_attachments WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

/** @return list<array<string,mixed>> */
function notesListAttachments(PDO $pdo, array $actor, int $noteId): array
{
    $note = notesRequireNoteAccess($actor, $noteId, $pdo);
    notesRequireAgentAction($pdo, $actor, 'read_note', $note['notebook_id']);
    $stmt = $pdo->prepare('SELECT * FROM note_attachments WHERE note_id = :n ORDER BY id');
    $stmt->execute([':n' => $noteId]);
    return array_map('notesShapeAttachment', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Authorize and locate an attachment for download: either the note's owner/admin ($actor) or a valid, unexpired
 * share token of the parent note. Anything else is reported as not found.
 *
 * @return array<string,mixed> shaped attachment + path (absolute file path) + stored_name
 */
function notesGetAttachmentForDownload(PDO $pdo, ?array $actor, int $attachmentId, ?string $shareToken = null): array
{
    $notFound = new NotesNotFoundException('attachment.not_found', 'Attachment not found.');
    $row = notesFetchAttachmentRow($pdo, $attachmentId);
    if ($row === null) {
        throw $notFound;
    }
    $allowed = false;
    if ($shareToken !== null && $shareToken !== '') {
        $shared = notesResolveShareToken($pdo, $shareToken);
        $allowed = $shared !== null && $shared['note_id'] === (int)$row['note_id'];
    }
    if (!$allowed && $actor !== null) {
        try {
            $note = notesRequireNoteAccess($actor, (int)$row['note_id'], $pdo);
            $allowed = notesCheckAgentAction($pdo, $actor, 'read_note', $note['notebook_id'])['allowed'];
        } catch (NotesNotFoundException) {
            $allowed = false;
        }
    }
    if (!$allowed) {
        throw $notFound;
    }
    $stored = basename((string)$row['stored_name']);
    $path = notesUploadDir() . '/' . $stored;
    if ($stored !== $row['stored_name'] || !is_file($path)) {
        throw $notFound;
    }
    return notesShapeAttachment($row) + ['path' => $path, 'stored_name' => $stored];
}

function notesDeleteAttachment(PDO $pdo, array $actor, int $attachmentId): void
{
    $row = notesFetchAttachmentRow($pdo, $attachmentId);
    if ($row === null) {
        throw new NotesNotFoundException('attachment.not_found', 'Attachment not found.');
    }
    try {
        $note = notesRequireNoteAccess($actor, (int)$row['note_id'], $pdo);
    } catch (NotesNotFoundException) {
        throw new NotesNotFoundException('attachment.not_found', 'Attachment not found.');
    }
    notesRequireAgentAction($pdo, $actor, 'update_note', $note['notebook_id']);
    $pdo->prepare('DELETE FROM note_attachments WHERE id = :id')->execute([':id' => $attachmentId]);
    @unlink(notesUploadDir() . '/' . basename((string)$row['stored_name']));
    notesAuditLog((int)$actor['id'], 'attachment.delete', 'attachment', $attachmentId, ['note_id' => (int)$row['note_id']], null, $pdo);
}
