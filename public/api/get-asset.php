<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/rate_limit.php';
require_once __DIR__ . '/../includes/attachments.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $pdo = notesGetDb();
    $token = isset($_GET['token']) && is_string($_GET['token']) ? $_GET['token'] : null;
    $user = null;
    if (notesGetApiKeyFromRequest() !== null || notesCurrentUser() !== null) {
        $user = notesRequireApiAuth();
    }
    if ($user === null) {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        notesRequireRateLimit($pdo, 'asset:' . $ip, 300, 60);
    }
    $a = notesGetAttachmentForDownload($pdo, $user, (int)($_GET['id'] ?? 0), $token);
    $inline = in_array($a['mime_type'], NOTES_INLINE_MIMES, true);
    $fallback = preg_replace('/[^A-Za-z0-9._-]+/', '_', $a['file_name']) ?: 'file';
    header('Content-Type: ' . $a['mime_type']);
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($a['file_name']));
    header('Content-Length: ' . filesize($a['path']));
    header('Cache-Control: private, max-age=300');
    readfile($a['path']);
    exit();
} catch (Throwable $e) {
    notesApiHandleExceptionRl($e);
}
