<?php
// Sanctum Notes - companion bridge v1: ack
require_once __DIR__ . '/../../../includes/companion_bridge.php';
notesSendSecurityHeaders(true);

try {
    notesCompanionApiAck();
} catch (Throwable $e) {
    notesApiHandleException($e);
}
