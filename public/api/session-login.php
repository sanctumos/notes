<?php
require_once __DIR__ . '/../includes/api_auth.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $in = notesRequestInput();
    $login = trim((string)($in['username'] ?? $in['email'] ?? ''));
    $password = (string)($in['password'] ?? '');
    if ($login === '' || $password === '') {
        notesApiError('validation.missing_fields', 'username (or email) and password are required.', 400);
    }
    $user = notesLogin($login, $password);
    if ($user === null) {
        notesAuditLog(null, 'auth.login_failed', 'user', null, ['login' => mb_substr($login, 0, 100)]);
        notesApiError('auth.invalid_credentials', 'Invalid username or password.', 401);
    }
    notesAuditLog($user['id'], 'auth.login', 'user', $user['id']);
    notesApiSuccess(['user' => $user, 'csrf_token' => notesCsrfToken()]);
} catch (NotesApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    notesApiError('server.error', 'Internal server error.', 500);
}
