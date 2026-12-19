<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $user = notesRequireApiAuth();
    $filters = ['include_archived' => false];
    if (isset($_GET['include_archived']) && $_GET['include_archived'] !== '') {
        $filters['include_archived'] = notesParseBool($_GET['include_archived'], 'include_archived');
    }
    if (!notesUserIsAdmin($user)) {
        $filters['owner_user_id'] = $user['id'];
    } elseif (isset($_GET['owner_user_id']) && $_GET['owner_user_id'] !== '') {
        $filters['owner_user_id'] = (int)$_GET['owner_user_id'];
    } elseif (!isset($_GET['all'])) {
        $filters['owner_user_id'] = $user['id'];
    }
    $notebooks = notesListNotebooks($filters);
    notesApiSuccess(['notebooks' => $notebooks], ['count' => count($notebooks)]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
