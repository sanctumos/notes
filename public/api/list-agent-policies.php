<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/agent_policies.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $user = notesRequireApiAuth();
    $agentId = isset($_GET['agent_user_id']) && $_GET['agent_user_id'] !== '' ? (int)$_GET['agent_user_id'] : null;
    $policies = notesListAgentPolicies(notesGetDb(), $user, $agentId);
    notesApiSuccess(['policies' => $policies, 'levels' => array_values(notesAgentPolicyLevels())], ['count' => count($policies)]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
