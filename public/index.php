<?php
// Sanctum Notes - front door: signed-in humans go to the workspace, everyone else to sign in.
require_once __DIR__ . '/includes/layout.php';

notesSendPageHeaders();
$user = notesCurrentUser();
notesRedirect($user !== null && $user['account_type'] === 'human' ? '/admin/index.php' : '/admin/login.php');
