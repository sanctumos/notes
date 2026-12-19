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
    $t = notesRequireTemplate($id);
    notesRequireTemplateWriteAccess($user, $t);
    if (isset($in['default_notebook_id']) && $in['default_notebook_id'] !== '') {
        notesRequireNotebookAccess($user, (int)$in['default_notebook_id']);
    }
    if (!empty($in['is_daily_default'])) {
        notesRequireHuman($user);
    }
    notesApiSuccess(['template' => notesUpdateTemplate($id, $in, $user['id'])]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
