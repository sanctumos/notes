<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/links_tags.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $user = notesRequireApiAuth();
    $tags = notesListTags(notesGetDb(), $user);
    notesApiSuccess(['tags' => $tags], ['count' => count($tags)]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
