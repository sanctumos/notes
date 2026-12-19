<?php
// Sanctum Notes - companion bridge v1: poll
require_once __DIR__ . '/../../../includes/companion_bridge.php';
notesSendSecurityHeaders(true);

try {
    notesCompanionApiPoll();
} catch (Throwable $e) {
    notesApiHandleException($e);
}
