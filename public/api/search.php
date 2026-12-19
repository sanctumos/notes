<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/search.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $user = notesRequireApiAuth();
    $opts = array_intersect_key($_GET, array_flip(['notebook', 'tag', 'type', 'source', 'pinned', 'limit', 'offset']));
    $opts = array_filter($opts, static fn($v): bool => is_string($v) || is_array($v));
    $q = $_GET['q'] ?? '';
    $result = notesSearchNotes(notesGetDb(), $user, is_string($q) ? $q : '', $opts);
    notesApiSuccess(['items' => $result['items'], 'results' => $result['items']], [
        'total' => $result['total'],
        'count' => count($result['items']),
        'query' => $result['query'],
        'filters' => $result['filters'],
    ]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
