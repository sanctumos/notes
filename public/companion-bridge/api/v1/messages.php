<?php
// Sanctum Notes - companion bridge v1: messages
require_once __DIR__ . '/../../../includes/companion_bridge.php';
notesSendSecurityHeaders(true);

try {
    notesCompanionApiMessages();
} catch (Throwable $e) {
    notesApiHandleException($e);
}
