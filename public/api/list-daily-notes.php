<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/daily.php';
require_once __DIR__ . '/../includes/templates.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $user = notesRequireApiAuth();
    $from = $_GET['from'] ?? null;
    $to = $_GET['to'] ?? null;
    if (isset($_GET['month']) && $_GET['month'] !== '') {
        $month = (string)$_GET['month'];
        if (preg_match('/^\\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            throw new NotesValidationException('month must be YYYY-MM.', 'validation.invalid_month');
        }
        $from = $month . '-01';
        $to = $month . '-' . (new DateTimeImmutable($month . '-01'))->format('t');
    }
    $limit = isset($_GET['limit']) && is_numeric($_GET['limit']) ? (int)$_GET['limit'] : 31;
    notesApiSuccess(['notes' => notesListDailyNotes(notesGetDb(), $user, $from, $to, $limit)]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
