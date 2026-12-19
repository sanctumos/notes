<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/rate_limit.php';
require_once __DIR__ . '/../includes/markdown_io.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $user = notesRequireApiAuth();
    $pdo = notesGetDb();
    notesRequireRateLimit($pdo, 'export:' . (int)$user['id'], 30, 3600);
    $x = notesExportMarkdownZip($pdo, $user, [
        'note_id' => $_GET['note_id'] ?? null,
        'notebook_id' => $_GET['notebook_id'] ?? null,
        'all' => $_GET['all'] ?? null,
        'format' => $_GET['format'] ?? '',
        'include_attachments' => $_GET['include_attachments'] ?? null,
    ]);
    $fallback = preg_replace('/[^A-Za-z0-9._-]+/', '_', $x['filename']) ?: 'export';
    header('Content-Type: ' . $x['content_type']);
    header('Content-Disposition: attachment; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($x['filename']));
    header('Content-Length: ' . filesize($x['path']));
    header('X-Export-Count: ' . $x['count']);
    readfile($x['path']);
    @unlink($x['path']);
    exit();
} catch (Throwable $e) {
    notesApiHandleExceptionRl($e);
}
