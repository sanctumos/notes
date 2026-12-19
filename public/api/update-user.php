<?php
require_once __DIR__ . '/../includes/api_auth.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $actor = notesRequireApiAuth();
    $in = notesRequestInput();
    $targetId = isset($in['user_id']) ? (int)$in['user_id'] : $actor['id'];
    $isAdmin = $actor['role'] === 'admin' && $actor['account_type'] === 'human';
    if (!$isAdmin && $targetId !== $actor['id']) {
        notesApiError('auth.forbidden', 'You may only update your own account.', 403);
    }
    $adminOnly = ['email', 'role', 'status', 'must_change_password'];
    $allowed = $isAdmin
        ? array_merge($adminOnly, ['display_name', 'password', 'timezone', 'skin_slug'])
        : ['display_name', 'timezone', 'skin_slug'];
    if (!$isAdmin && array_intersect_key($in, array_flip(array_merge($adminOnly, ['password'])))) {
        notesApiError('auth.forbidden', 'Only display_name, timezone and skin_slug can be changed on your own account.', 403);
    }
    $fields = array_intersect_key($in, array_flip($allowed));
    if (!$fields) {
        notesApiError('validation.no_changes', 'No updatable fields supplied.', 400);
    }
    if ($targetId === $actor['id'] && $isAdmin
        && ((isset($fields['role']) && $fields['role'] !== 'admin')
            || (isset($fields['status']) && $fields['status'] !== 'active'))) {
        notesApiError('validation.self_lockout', 'You cannot demote or disable your own admin account.', 400);
    }
    try {
        $updated = notesUpdateUser($targetId, $fields);
    } catch (InvalidArgumentException $e) {
        $exists = str_contains($e->getMessage(), 'already exists');
        notesApiError($exists ? 'user.exists' : 'validation.invalid', $e->getMessage(), $exists ? 409 : 400);
    }
    if ($updated === null) {
        notesApiError('user.not_found', 'User not found.', 404);
    }
    notesAuditLog($actor['id'], 'user.update', 'user', $targetId, ['fields' => array_keys($fields)]);
    notesApiSuccess(['user' => $updated]);
} catch (NotesApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    notesApiError('server.error', 'Internal server error.', 500);
}
