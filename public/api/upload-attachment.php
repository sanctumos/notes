<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/rate_limit.php';
require_once __DIR__ . '/../includes/attachments.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $user = notesRequireApiAuth();
    $pdo = notesGetDb();
    notesRequireRateLimit($pdo, 'upload:' . (int)$user['id'], 60, 3600);
    $noteId = (int)($_POST['note_id'] ?? $_GET['note_id'] ?? 0);
    $file = $_FILES['file'] ?? null;
    if (!is_array($file) || !isset($file['tmp_name']) || is_array($file['tmp_name'])) {
        throw new NotesValidationException('Multipart field "file" is required.', 'attachment.missing_file');
    }
    if (!notesTestMode() && ($file['error'] ?? 0) === UPLOAD_ERR_OK && !is_uploaded_file((string)$file['tmp_name'])) {
        throw new NotesValidationException('Invalid upload.', 'attachment.missing_file');
    }
    $att = notesUploadAttachment($pdo, $user, $noteId, $file);
    notesApiSuccess(['attachment' => $att], [], 201);
} catch (Throwable $e) {
    notesApiHandleExceptionRl($e);
}
