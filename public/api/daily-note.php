<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/daily.php';
require_once __DIR__ . '/../includes/templates.php';
require_once __DIR__ . '/../includes/links_tags.php';
require_once __DIR__ . '/../includes/outbox.php';
require_once __DIR__ . '/../includes/agent_policies.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('GET');
    $user = notesRequireApiAuth();
    $db = notesGetDb();
    $tz = isset($_GET['tz']) && $_GET['tz'] !== '' ? (string)$_GET['tz'] : null;
    $date = isset($_GET['date']) && $_GET['date'] !== '' ? notesValidateDate($_GET['date']) : notesTodayDateForUser($user, $tz);
    $create = isset($_GET['create']) && notesParseBool($_GET['create'], 'create');
    notesRequireAgentAction($db, $user, $create ? 'create_note' : 'read_note', null);
    $note = $create ? notesGetOrCreateDailyNote($db, $user, $date) : notesFindDailyNote($db, $user, $date);
    notesApiSuccess([
        'date' => $date,
        'note' => $note,
        'neighbors' => notesGetDailyNeighbors($db, $user, $date),
        'month_dates' => notesListDailyDatesInMonth($db, $user, substr($date, 0, 7)),
    ]);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
