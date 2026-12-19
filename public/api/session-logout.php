<?php
require_once __DIR__ . '/../includes/api_auth.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $user = notesRequireSession();
    notesRequireCsrf();
    notesAuditLog($user['id'], 'auth.logout', 'user', $user['id']);
    notesLogout();
    notesApiSuccess(['logged_out' => true]);
} catch (NotesApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    notesApiError('server.error', 'Internal server error.', 500);
}
