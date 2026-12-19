<?php
// Sanctum Notes - companion bridge v1: reply
require_once __DIR__ . '/../../../includes/companion_bridge.php';
notesSendSecurityHeaders(true);

try {
    notesCompanionApiReply();
} catch (Throwable $e) {
    notesApiHandleException($e);
}
