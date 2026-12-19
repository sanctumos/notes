<?php
require_once __DIR__ . '/../includes/api_auth.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $actor = notesRequireApiAuth();
    notesRequireAdmin($actor);
    $in = notesRequestInput();
    try {
        $new = notesCreateUser($in);
    } catch (InvalidArgumentException $e) {
        $exists = str_contains($e->getMessage(), 'already exists');
        notesApiError($exists ? 'user.exists' : 'validation.invalid', $e->getMessage(), $exists ? 409 : 400);
    }
    notesAuditLog($actor['id'], 'user.create', 'user', $new['id'], [
        'username' => $new['username'], 'role' => $new['role'], 'account_type' => $new['account_type'],
    ]);
    notesApiSuccess(['user' => $new], [], 201);
} catch (NotesApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    notesApiError('server.error', 'Internal server error.', 500);
}
