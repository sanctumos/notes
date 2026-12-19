<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/rate_limit.php';
require_once __DIR__ . '/../includes/sharing.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $user = notesRequireApiAuth();
    notesApiSuccess(['shares' => notesListSharedNotes(notesGetDb(), $user)]);
} catch (Throwable $e) {
    notesApiHandleExceptionRl($e);
}
