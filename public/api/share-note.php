<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/rate_limit.php';
require_once __DIR__ . '/../includes/sharing.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $user = notesRequireApiAuth();
    $in = notesRequestInput();
    $pdo = notesGetDb();
    notesRequireRateLimit($pdo, 'share:' . (int)$user['id'], 60, 3600);
    $opts = array_intersect_key($in, array_flip(['expires_at', 'expires_in_hours', 'allow_md']));
    notesApiSuccess(['share' => notesEnableNoteShare($pdo, $user, (int)($in['note_id'] ?? $in['id'] ?? 0), $opts)]);
} catch (Throwable $e) {
    notesApiHandleExceptionRl($e);
}
