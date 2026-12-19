<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/rate_limit.php';
require_once __DIR__ . '/../includes/markdown_io.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $user = notesRequireApiAuth();
    $pdo = notesGetDb();
    notesRequireRateLimit($pdo, 'import:' . (int)$user['id'], 30, 3600);
    $files = [];
    if (!empty($_FILES)) {
        $in = $_POST;
        foreach (['file', 'files'] as $field) {
            if (!isset($_FILES[$field])) {
                continue;
            }
            $f = $_FILES[$field];
            $names = (array)$f['name'];
            foreach ($names as $i => $name) {
                $err = (int)(is_array($f['error']) ? $f['error'][$i] : $f['error']);
                $tmp = (string)(is_array($f['tmp_name']) ? $f['tmp_name'][$i] : $f['tmp_name']);
                if ($err !== UPLOAD_ERR_OK || (!notesTestMode() && !is_uploaded_file($tmp))) {
                    throw new NotesValidationException('Upload failed for ' . basename((string)$name) . '.', 'import.upload_failed');
                }
                $files[] = ['name' => (string)$name, 'tmp_name' => $tmp];
            }
        }
    } else {
        $in = notesRequestInput();
        $md = $in['markdown'] ?? $in['body_md'] ?? null;
        if (!is_string($md)) {
            throw new NotesValidationException('Provide a multipart file or a JSON "markdown" string.', 'import.no_files');
        }
        $title = isset($in['title']) && is_string($in['title']) ? trim($in['title']) : '';
        $files[] = ['name' => ($title !== '' ? $title : 'Untitled') . '.md', 'content' => $md, 'title' => $title];
    }
    $nb = isset($in['notebook_id']) && $in['notebook_id'] !== '' && $in['notebook_id'] !== null ? (int)$in['notebook_id'] : null;
    $opts = [];
    if (array_key_exists('map_folders_to_notebooks', $in)) {
        $opts['map_folders_to_notebooks'] = $in['map_folders_to_notebooks'];
    }
    notesApiSuccess(['result' => notesImportMarkdownFiles($pdo, $user, $files, $nb, $opts)], [], 201);
} catch (Throwable $e) {
    notesApiHandleExceptionRl($e);
}
