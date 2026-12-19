<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/daily.php';
require_once __DIR__ . '/../includes/templates.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $user = notesRequireApiAuth();
    $in = notesRequestInput();
    $id = (int)($in['id'] ?? 0);
    notesRequireTemplateWriteAccess($user, notesRequireTemplate($id));
    notesDeleteTemplate($id, $user['id']);
    notesApiSuccess(['deleted' => true, 'id' => $id]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
