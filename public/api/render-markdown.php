<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/markdown_render.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $user = notesRequireApiAuth();
    $in = notesRequestInput();
    $bodyMd = $in['body_md'] ?? '';
    if (!is_string($bodyMd)) {
        throw new NotesValidationException('body_md must be a string.', 'validation.invalid_body');
    }
    if (strlen($bodyMd) > NOTES_MAX_BODY_BYTES) {
        throw new NotesValidationException('body_md exceeds maximum length.', 'validation.body_too_large');
    }

    $db = notesGetDb();
    $resolved = [];
    $stmt = $db->prepare(
        'SELECT n.id, n.title, n.slug FROM notes n
         JOIN notebooks nb ON nb.id = n.notebook_id
         WHERE nb.owner_user_id = :owner AND n.trashed_at IS NULL'
    );
    $stmt->execute([':owner' => (int)$user['id']]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (int)$row['id'];
        $title = mb_strtolower(trim((string)$row['title']), 'UTF-8');
        if ($title !== '') {
            $resolved[$title] = $id;
        }
        $slug = mb_strtolower(trim((string)$row['slug']), 'UTF-8');
        if ($slug !== '' && !isset($resolved[$slug])) {
            $resolved[$slug] = $id;
        }
    }

    $html = notesRenderMarkdown($bodyMd, [
        'mode' => 'admin',
        'id_prefix' => 'h-',
        'resolved_map' => $resolved,
    ]);

    notesApiSuccess(['html' => $html]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
