<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/rate_limit.php';
require_once __DIR__ . '/../includes/attachments.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $user = notesRequireApiAuth();
    $in = notesRequestInput();
    $id = (int)($in['id'] ?? $in['attachment_id'] ?? 0);
    notesDeleteAttachment(notesGetDb(), $user, $id);
    notesApiSuccess(['deleted' => true, 'id' => $id]);
} catch (Throwable $e) {
    notesApiHandleExceptionRl($e);
}
