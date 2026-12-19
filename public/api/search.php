<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/search.php';
require_once __DIR__ . '/../includes/agent_policies.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $user = notesRequireApiAuth();
    $db = notesGetDb();
    $opts = array_intersect_key($_GET, array_flip(['notebook', 'tag', 'type', 'source', 'pinned', 'limit', 'offset']));
    $opts = array_filter($opts, static fn($v): bool => is_string($v) || is_array($v));
    if (($user['account_type'] ?? 'human') === 'agent') {
        $nbId = isset($opts['notebook']) && is_string($opts['notebook']) && ctype_digit($opts['notebook']) ? (int)$opts['notebook'] : null;
        $pol = notesResolveAgentPolicy($db, (int)$user['id'], $nbId);
        if (($pol['level'] ?? '') === 'search_snippets_only') {
            $opts['snippets_only'] = true;
        }
    }
    $q = $_GET['q'] ?? '';
    $result = notesSearchNotes($db, $user, is_string($q) ? $q : '', $opts);
    notesApiSuccess(['items' => $result['items'], 'results' => $result['items']], [
        'total' => $result['total'],
        'count' => count($result['items']),
        'query' => $result['query'],
        'filters' => $result['filters'],
    ]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
