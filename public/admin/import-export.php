<?php
// Sanctum Notes - Markdown / Obsidian Import & Export + Admin Reindex (VISUAL-SPEC §10).
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/notebooks.php';
require_once __DIR__ . '/../includes/search.php';

$user = notesRequirePage();
$db = notesGetDb();
$isAdmin = (($user['role'] ?? '') === 'admin');
$notebooks = notesListNotebooks(['owner_user_id' => $user['id']], $db);

$flash = null;
$flashKind = 'success';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reindex' && $isAdmin) {
    notesRequireCsrfToken();
    $res = notesReindexAllFts($db);
    $flash = sprintf(
        'Reindexed %d note(s): %d search rows, %d links, %d tags.',
        $res['notes'],
        $res['fts_rows'],
        $res['links'],
        $res['tags']
    );
}

notesRenderHeader('Import & Export', 'import-export', $user, [
    'db' => $db,
    'context' => ['page' => 'import-export'],
]);
?>
<div class="note-page" id="note-io-page">
  <h1 class="h4 fw-bold mb-3">Settings</h1>
  <?php notesRenderSettingsTabs('import-export'); ?>

  <?php if ($flash !== null): ?>
    <div class="alert alert-<?= notesE($flashKind) ?> note-alert mb-3" role="status"><?= notesE($flash) ?></div>
  <?php endif; ?>

  <div class="row g-3">
    <div class="col-md-6">
      <section class="note-card h-100">
        <div class="note-card__body">
          <h2 class="h5 fw-bold mb-2">Import Markdown</h2>
          <p class="note-muted small">Upload one or more <code>.md</code> files or an Obsidian vault <code>.zip</code> archive. YAML frontmatter tags and folders are preserved.</p>
          <form id="import-md-form">
            <div class="mb-3">
              <label class="form-label small fw-semibold" for="import-files">Files (.md or .zip)</label>
              <input type="file" class="form-control form-control-sm" id="import-files" name="files[]" accept=".md,.markdown,.zip" multiple required>
            </div>
            <div class="mb-3">
              <label class="form-label small fw-semibold" for="import-notebook">Default notebook</label>
              <select class="form-select form-select-sm" id="import-notebook" name="notebook_id">
                <option value="">Create from folder names / default</option>
                <?php foreach ($notebooks as $nb): ?>
                  <option value="<?= (int)$nb['id'] ?>"><?= notesE($nb['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <button type="submit" class="btn btn-sm btn-primary" id="btn-import-run">Import</button>
          </form>
          <div class="alert alert-info note-alert small mt-3 mb-0" id="import-result" hidden></div>
        </div>
      </section>
    </div>

    <div class="col-md-6">
      <section class="note-card h-100">
        <div class="note-card__body">
          <h2 class="h5 fw-bold mb-2">Export Obsidian Vault</h2>
          <p class="note-muted small">Download all your notes with frontmatter, <code>[[wiki links]]</code>, and folder structure as a standard ZIP archive.</p>
          <form method="get" action="/api/export-markdown.php" class="d-flex flex-column gap-3">
            <input type="hidden" name="format" value="zip">
            <div>
              <label class="form-label small fw-semibold" for="export-notebook">Scope</label>
              <select class="form-select form-select-sm" id="export-notebook" name="notebook_id">
                <option value="">All notebooks</option>
                <?php foreach ($notebooks as $nb): ?>
                  <option value="<?= (int)$nb['id'] ?>"><?= notesE($nb['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div>
              <button type="submit" class="btn btn-sm btn-outline-primary">Download .zip export</button>
            </div>
          </form>
        </div>
      </section>
    </div>
  </div>

  <?php if ($isAdmin): ?>
    <section class="note-card mt-3">
      <div class="note-card__body d-flex flex-wrap align-items-center justify-content-between gap-2">
        <div>
          <h2 class="h6 fw-bold mb-1">Reindex Search &amp; Links</h2>
          <p class="note-muted small mb-0">Rebuilds the full-text search index, backlinks table, and tag index across all notes. Safe to run anytime.</p>
        </div>
        <form method="post" action="/admin/import-export.php">
          <input type="hidden" name="csrf_token" value="<?= notesE(notesCsrfToken()) ?>">
          <input type="hidden" name="action" value="reindex">
          <button type="submit" class="btn btn-sm btn-outline-secondary">Reindex now</button>
        </form>
      </div>
    </section>
  <?php endif; ?>
</div>
<?php
notesRenderFooter(['scripts' => ['/assets/js/inbox-ui.js?v=' . NOTES_ASSET_VERSION]]);
