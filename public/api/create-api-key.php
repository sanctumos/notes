<?php
require_once __DIR__ . '/../includes/api_auth.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $actor = notesRequireApiAuth();
    $in = notesRequestInput();
    $targetId = isset($in['user_id']) ? (int)$in['user_id'] : $actor['id'];
    if ($targetId !== $actor['id']) {
        notesRequireAdmin($actor);
    } elseif (!($actor['role'] === 'admin' && $actor['account_type'] === 'human')) {
        notesRequireHuman($actor);
    }
    $name = trim((string)($in['name'] ?? ''));
    $scopes = $in['scopes'] ?? [];
    if ($name === '' || mb_strlen($name) > 100) {
        notesApiError('validation.invalid_name', 'name is required (max 100 characters).', 400);
    }
    if (!is_array($scopes)) {
        notesApiError('validation.invalid_scopes', 'scopes must be an array of strings.', 400);
    }
    if (notesGetUserById($targetId) === null) {
        notesApiError('user.not_found', 'User not found.', 404);
    }
    $key = notesCreateApiKey($targetId, $name, $scopes);
    notesAuditLog($actor['id'], 'api_key.create', 'api_key', $key['id'], [
        'user_id' => $targetId, 'name' => $name, 'key_prefix' => $key['key_prefix'],
    ]);
    notesApiSuccess(['api_key' => $key], ['note' => 'Store this key now; it cannot be shown again.'], 201);
} catch (NotesApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    notesApiError('server.error', 'Internal server error.', 500);
}
