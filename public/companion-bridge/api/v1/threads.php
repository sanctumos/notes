<?php
// Sanctum Notes - companion bridge v1: threads
require_once __DIR__ . '/../../../includes/companion_bridge.php';
notesSendSecurityHeaders(true);

try {
    notesCompanionApiThreads();
} catch (Throwable $e) {
    notesApiHandleException($e);
}
