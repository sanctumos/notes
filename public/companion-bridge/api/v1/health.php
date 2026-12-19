<?php
// Sanctum Notes - companion bridge v1: health
require_once __DIR__ . '/../../../includes/companion_bridge.php';
notesSendSecurityHeaders(true);

try {
    notesCompanionApiHealth();
} catch (Throwable $e) {
    notesApiHandleException($e);
}
