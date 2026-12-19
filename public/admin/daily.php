<?php
// Sanctum Notes - Daily Note page (VISUAL-SPEC §1, §4, §5).
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/daily.php';
require_once __DIR__ . '/../includes/templates.php';
require_once __DIR__ . '/../includes/links_tags.php';
require_once __DIR__ . '/../includes/markdown_render.php';

$user = notesRequirePage();
$db = notesGetDb();

$today = notesTodayDateForUser($user);
$rawDate = isset($_GET['date']) && is_string($_GET['date']) ? trim($_GET['date']) : '';
try {
    $date = $rawDate !== '' ? notesValidateDate($rawDate) : $today;
} catch (NotesValidationException) {
    $date = $today;
}
$mode = (string)($_GET['mode'] ?? 'write') === 'preview' ? 'preview' : 'write';

$note = notesFindDailyNote($db, $user, $date);
$neighbors = notesGetDailyNeighbors($db, $user, $date);
$yearMonth = substr($date, 0, 7);
$monthDates = array_flip(notesListDailyDatesInMonth($db, $user, $yearMonth));

$dt = new DateTimeImmutable($date);
$prevDay = $dt->modify('-1 day')->format('Y-m-d');
$nextDay = $dt->modify('+1 day')->format('Y-m-d');
$daysInMonth = (int)$dt->format('t');
$dayHeading = $dt->format('l, M j, Y');
$monthLabel = $dt->format('F Y');
$isToday = ($date === $today);

$backlinkCount = 0;
$previewHtml = '';
$bodyMd = $note['body_md'] ?? '';
if ($note !== null) {
    $bl = $db->prepare(
        'SELECT COUNT(DISTINCT l.source_note_id) FROM note_links l
         JOIN notes s ON s.id = l.source_note_id
         WHERE l.target_note_id = :id AND s.trashed_at IS NULL AND s.id != :id'
    );
    $bl->execute([':id' => $note['id']]);
    $backlinkCount = (int)$bl->fetchColumn();
    if ($mode === 'preview') {
        $previewHtml = notesRenderMarkdown($bodyMd, ['mode' => 'admin', 'id_prefix' => 'h-']);
    }
}

$wordCount = trim((string)preg_replace('/\s+/', ' ', $bodyMd));
$words = $wordCount === '' ? 0 : count(explode(' ', $wordCount));
$companionName = notesCompanionName();

notesRenderHeader($isToday ? 'Today' : $date, 'daily', $user, [
    'db' => $db,
    'back_href' => '/admin/index.php?pane=list',
    'context' => [
        'page' => 'daily',
        'note_id' => $note['id'] ?? null,
        'note_version' => $note['version'] ?? null,
        'notebook_id' => $note['notebook_id'] ?? null,
        'daily_date' => $date,
    ],
]);
?>
<div class="note-page" id="note-daily-page"
     data-daily-date="<?= notesE($date) ?>"
     data-note-id="<?= notesE($note['id'] ?? '') ?>"
     data-note-version="<?= notesE($note['version'] ?? '') ?>"
     data-note-title="<?= notesE($note['title'] ?? $date) ?>"
     data-mode="<?= notesE($mode) ?>">
  <div class="note-editor-column">
    <div class="note-daily-header">
      <div class="btn-group btn-group-sm" role="group" aria-label="Navigate day">
        <a class="btn btn-outline-secondary" href="/admin/daily.php?date=<?= notesE($prevDay) ?>" title="Previous day">← Prev</a>
        <a class="btn btn-outline-secondary" href="/admin/daily.php"<?= $isToday ? ' aria-current="page"' : '' ?>>Today</a>
        <a class="btn btn-outline-secondary" href="/admin/daily.php?date=<?= notesE($nextDay) ?>" title="Next day">Next →</a>
      </div>
      <div class="text-center">
        <h1 class="h5 m-0 fw-bold"><?= notesE($date) ?></h1>
        <div class="note-muted small"><?= notesE($dayHeading) ?></div>
      </div>
      <a class="btn btn-sm btn-outline-secondary" href="/admin/index.php?pane=list">All Notes</a>
    </div>

    <!-- Compact Month Calendar Strip -->
    <nav class="note-daily-strip" aria-label="<?= notesE($monthLabel) ?> daily notes">
      <?php for ($d = 1; $d <= $daysInMonth; $d++):
        $iso = sprintf('%s-%02d', $yearMonth, $d);
        $has = isset($monthDates[$iso]);
        $cur = ($iso === $date);
      ?>
        <a class="note-daily-day" href="/admin/daily.php?date=<?= notesE($iso) ?>"
           data-has-note="<?= $has ? '1' : '0' ?>"
           <?= $cur ? 'aria-current="date"' : '' ?>
           title="<?= notesE($iso) ?>"><?= $d ?></a>
      <?php endfor; ?>
    </nav>

    <!-- Quick-Append Bar -->
    <form class="note-daily-append" id="daily-append-form">
      <label class="visually-hidden" for="daily-append-input">Quick append to <?= notesE($date) ?></label>
      <input type="text" class="form-control form-control-sm" id="daily-append-input"
             placeholder="Quick append a thought, task, or [[link]]…" autocomplete="off" required>
      <div class="form-check form-check-inline m-0">
        <input class="form-check-input" type="checkbox" id="daily-append-ts" checked>
        <label class="form-check-label small" for="daily-append-ts">Timestamp</label>
      </div>
      <button type="submit" class="btn btn-sm btn-primary" id="btn-daily-append">Append</button>
    </form>

    <div class="alert alert-warning note-alert mb-3" id="note-conflict-banner" role="alert" hidden>
      <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span><strong>Version conflict:</strong> this daily note changed elsewhere.</span>
        <div class="d-flex gap-2">
          <button type="button" class="btn btn-sm btn-outline-secondary" id="btn-conflict-reload">Reload latest</button>
          <button type="button" class="btn btn-sm btn-primary" id="btn-conflict-overwrite">Keep my draft &amp; overwrite</button>
        </div>
      </div>
    </div>

    <div class="note-card">
      <div class="note-card__body">
        <div class="note-editor-toolbar">
          <div class="btn-group btn-group-sm note-mode" role="group" aria-label="Editor mode">
            <button type="button" class="btn btn-outline-secondary<?= $mode === 'write' ? ' active' : '' ?>" id="btn-mode-write" data-mode-btn="write" aria-pressed="<?= $mode === 'write' ? 'true' : 'false' ?>">Write</button>
            <button type="button" class="btn btn-outline-secondary<?= $mode === 'preview' ? ' active' : '' ?>" id="btn-mode-preview" data-mode-btn="preview" aria-pressed="<?= $mode === 'preview' ? 'true' : 'false' ?>">Preview</button>
          </div>
          <span class="note-editor-toolbar__spacer"></span>
          <div class="btn-group btn-group-sm" role="group" aria-label="Note drawer">
            <button type="button" class="btn btn-outline-secondary" data-open-drawer="backlinks"<?= $note === null ? ' disabled' : '' ?>>Backlinks</button>
            <button type="button" class="btn btn-outline-secondary" data-open-drawer="history"<?= $note === null ? ' disabled' : '' ?>>History</button>
            <button type="button" class="btn btn-outline-secondary" data-open-drawer="archivist"><?= notesE($companionName) ?></button>
          </div>
        </div>

        <input type="hidden" id="note-title" value="<?= notesE($note['title'] ?? $date) ?>">
        <label class="visually-hidden" for="note-body">Daily note body (Markdown)</label>
        <textarea id="note-body" placeholder="Nothing logged for <?= notesE($date) ?> yet. Start typing or use Quick Append above…"><?= notesE($bodyMd) ?></textarea>
        <div id="note-preview"<?= $mode === 'write' ? ' hidden' : '' ?>><?= $previewHtml ?></div>

        <div class="note-editor-footer">
          <span id="note-status" class="m-0"><?= $note === null ? 'Not created yet' : ('Saved · v' . (int)$note['version']) ?></span>
          <span>
            <button type="button" data-open-drawer="backlinks" id="note-backlinks-count"><?= $backlinkCount ?> backlink<?= $backlinkCount === 1 ? '' : 's' ?></button>
            <span aria-hidden="true"> · </span>
            <span id="note-word-count"><?= $words ?> words</span>
          </span>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- Command Palette (Cmd/Ctrl+K) -->
<div class="modal fade" id="cmdk-modal" tabindex="-1" aria-labelledby="cmdk-title" aria-hidden="true">
  <div class="modal-dialog modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header py-2">
        <label class="visually-hidden" id="cmdk-title" for="cmdk-input">Search notes or run a command</label>
        <input type="search" class="form-control border-0 bg-transparent shadow-none" id="cmdk-input" placeholder="Search notes, #tags, or jump to Today…" autocomplete="off">
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="note-cmdk-list" id="cmdk-results" role="listbox" aria-label="Search results">
        <a class="note-cmdk-item" href="/admin/daily.php" role="option"><strong>☀ Open Today</strong><span class="note-muted small">Daily note &amp; quick append</span></a>
        <a class="note-cmdk-item" href="/admin/index.php?new=1&amp;pane=editor" role="option"><strong>＋ New Note</strong><span class="note-muted small">Start a blank note</span></a>
        <a class="note-cmdk-item" href="/admin/inbox.php" role="option"><strong>Inbox</strong><span class="note-muted small">Review agent captures &amp; proposed edits</span></a>
      </div>
    </div>
  </div>
</div>
<?php
notesRenderFooter(['scripts' => ['/assets/js/notes-ui.js?v=' . NOTES_ASSET_VERSION]]);
