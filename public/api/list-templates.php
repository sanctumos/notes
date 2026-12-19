<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/daily.php';
require_once __DIR__ . '/../includes/templates.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    notesRequireApiAuth();
    notesApiSuccess(['templates' => notesListTemplates()]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
