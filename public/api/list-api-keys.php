<?php
require_once __DIR__ . '/../includes/api_auth.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $user = notesRequireApiAuth();
    $isAdmin = $user['role'] === 'admin' && $user['account_type'] === 'human';
    $target = $user['id'];
    if (isset($_GET['user_id']) && $_GET['user_id'] !== '') {
        if ((int)$_GET['user_id'] !== $user['id']) {
            notesRequireAdmin($user);
        }
        $target = (int)$_GET['user_id'];
    } elseif ($isAdmin && isset($_GET['all'])) {
        $target = null;
    }
    // companion_bridge keys are never exposed over the API.
    $keys = notesListApiKeys($target, false);
    notesApiSuccess(['api_keys' => $keys], ['count' => count($keys)]);
} catch (NotesApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    notesApiError('server.error', 'Internal server error.', 500);
}
