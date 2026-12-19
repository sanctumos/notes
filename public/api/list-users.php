<?php
require_once __DIR__ . '/../includes/api_auth.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $user = notesRequireApiAuth();
    notesRequireAdmin($user);
    $type = isset($_GET['account_type']) ? (string)$_GET['account_type'] : '';
    if ($type !== '' && !in_array($type, ['human', 'agent'], true)) {
        notesApiError('validation.invalid_account_type', 'account_type must be human or agent.', 400);
    }
    $users = notesListUsers([
        'account_type' => $type,
        'include_disabled' => filter_var($_GET['include_disabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
    ]);
    notesApiSuccess(['users' => $users], ['count' => count($users)]);
} catch (NotesApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    notesApiError('server.error', 'Internal server error.', 500);
}
