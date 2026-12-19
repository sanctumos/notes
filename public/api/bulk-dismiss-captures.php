<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/proposals.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $actor = notesRequireApiAuth();
    notesRequireHuman($actor);
    $in = notesRequestInput();
    if (!isset($in['ids']) || !is_array($in['ids'])) {
        notesApiError('validation.invalid_ids', 'ids must be a list of proposal ids.', 400);
    }
    try {
        notesApiSuccess(notesBulkDismissCaptures(notesGetDb(), $actor, $in['ids']));
    } catch (NotesBulkCaptureOnlyException $e) {
        notesApiError($e->errorCode, $e->getMessage(), 422, ['offending_ids' => $e->offendingIds]);
    }
} catch (Throwable $e) {
    notesApiHandleException($e);
}
