<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/proposals.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $actor = notesRequireApiAuth();
    $opts = array_intersect_key($_GET, array_flip(['status', 'kind', 'agent_user_id', 'target_note_id', 'limit', 'offset']));
    $items = notesListProposals(notesGetDb(), $actor, $opts);
    notesApiSuccess(['proposals' => $items], ['count' => count($items)]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
