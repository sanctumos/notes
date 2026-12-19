<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/notes.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST', 'PUT', 'PATCH');
    $user = notesRequireApiAuth();
    $in = notesRequestInput();
    $id = (int)($in['id'] ?? 0);
    notesRequireNoteAccess($user, $id);
    $expected = null;
    if (isset($in['expected_version']) && $in['expected_version'] !== '') {
        if (!is_numeric($in['expected_version']) || (int)$in['expected_version'] < 1) {
            notesApiError('validation.invalid_expected_version', 'expected_version must be a positive integer.', 400);
        }
        $expected = (int)$in['expected_version'];
    }
    if (isset($in['notebook_id']) && $in['notebook_id'] !== '') {
        notesRequireNotebookAccess($user, (int)$in['notebook_id']);
    }
    if (isset($in['source_type']) && $in['source_type'] !== '') {
        $in['source_type'] = notesResolveSourceType($user, $in['source_type']);
    } else {
        unset($in['source_type']);
    }
    unset($in['id'], $in['expected_version']);
    notesApiSuccess(['note' => notesUpdateNote($id, $in, $user['id'], $expected)]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
