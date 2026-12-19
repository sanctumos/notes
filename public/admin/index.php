<?php
// Sanctum Notes - calm 3-pane Workspace (VISUAL-SPEC §§2-5, §7, §10).
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/links_tags.php';
require_once __DIR__ . '/../includes/templates.php';
require_once __DIR__ . '/../includes/sharing.php';
require_once __DIR__ . '/../includes/markdown_render.php';

$user = notesRequirePage();
$db = notesGetDb();
notesEnsureShareColumns($db);

// ------------------------------------------------------------------ query params
$view = (string)($_GET['view'] ?? 'all');
if (!in_array($view, ['all', 'pinned', 'trash'], true)) {
    $view = 'all';
}
$notebookId = isset($_GET['notebook']) && ctype_digit((string)$_GET['notebook']) ? (int)$_GET['notebook'] : null;
$activeTag = isset($_GET['tag']) && is_string($_GET['tag']) ? ltrim(trim($_GET['tag']), '#') : '';
$activeTag = $activeTag !== '' ? mb_strtolower($activeTag, 'UTF-8') : null;
$filterQ = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
$requestedNoteId = isset($_GET['note']) && ctype_digit((string)$_GET['note']) ? (int)$_GET['note'] : null;
$isNew = isset($_GET['new']) && $_GET['new'] === '1';
$wikilinkTarget = isset($_GET['wikilink']) && is_string($_GET['wikilink']) ? trim($_GET['wikilink']) : '';
$mode = (string)($_GET['mode'] ?? 'write') === 'preview' ? 'preview' : 'write';

// Resolve ?wikilink=Target to an existing note or pre-fill a new note draft.
if ($wikilinkTarget !== '' && $requestedNoteId === null && !$isNew) {
    $norm = mb_strtolower($wikilinkTarget, 'UTF-8');
    $wlStmt = $db->prepare(
        'SELECT n.id FROM notes n JOIN notebooks nb ON nb.id = n.notebook_id
         WHERE nb.owner_user_id = :o AND n.trashed_at IS NULL
           AND (LOWER(n.title) = :t OR LOWER(n.slug) = :t)
         ORDER BY n.updated_at DESC LIMIT 1'
    );
    $wlStmt->execute([':o' => (int)$user['id'], ':t' => $norm]);
    $hitId = $wlStmt->fetchColumn();
    if ($hitId !== false) {
        $requestedNoteId = (int)$hitId;
    } else {
        $isNew = true;
    }
}

// ------------------------------------------------------------------ rail data
$notebooks = notesListNotebooks(['owner_user_id' => $user['id']], $db);
$notebookById = [];
foreach ($notebooks as $idx => $nb) {
    $nb['color_idx'] = ($idx % 6) + 1;
    $notebooks[$idx] = $nb;
    $notebookById[$nb['id']] = $nb;
}
if ($notebookId !== null && !isset($notebookById[$notebookId])) {
    $notebookId = null;
}
$tags = notesListTags($db, $user);
$templates = notesListTemplates($db);

$countRow = $db->prepare(
    'SELECT
        COALESCE(SUM(CASE WHEN n.trashed_at IS NULL AND n.is_archived = 0 THEN 1 ELSE 0 END), 0) AS all_cnt,
        COALESCE(SUM(CASE WHEN n.trashed_at IS NULL AND n.is_pinned = 1 THEN 1 ELSE 0 END), 0) AS pin_cnt,
        COALESCE(SUM(CASE WHEN n.trashed_at IS NOT NULL THEN 1 ELSE 0 END), 0) AS trash_cnt
     FROM notes n JOIN notebooks nb ON nb.id = n.notebook_id WHERE nb.owner_user_id = :o'
);
$countRow->execute([':o' => (int)$user['id']]);
$counts = $countRow->fetch(PDO::FETCH_ASSOC) ?: ['all_cnt' => 0, 'pin_cnt' => 0, 'trash_cnt' => 0];

// ------------------------------------------------------------------ list notes
$listFilters = ['owner_user_id' => $user['id'], 'limit' => 200];
if ($view === 'trash') {
    $listFilters['trashed'] = true;
    $listFilters['archived'] = 'any';
} elseif ($view === 'pinned') {
    $listFilters['pinned'] = true;
}
if ($notebookId !== null) {
    $listFilters['notebook_id'] = $notebookId;
    $view = 'all';
}

if ($activeTag !== null) {
    $tagStmt = $db->prepare(
        'SELECT DISTINCT n.* FROM notes n
         JOIN notebooks nb ON nb.id = n.notebook_id
         JOIN note_tags t ON t.note_id = n.id
         WHERE nb.owner_user_id = :o AND n.trashed_at IS NULL
           AND (t.normalized_tag = :t OR t.normalized_tag LIKE :prefix)
         ORDER BY n.is_pinned DESC, n.updated_at DESC, n.id DESC LIMIT 200'
    );
    $tagStmt->execute([':o' => (int)$user['id'], ':t' => $activeTag, ':prefix' => $activeTag . '/%']);
    $notes = array_map('notesShapeNote', $tagStmt->fetchAll(PDO::FETCH_ASSOC));
} else {
    $notes = notesListNotes($listFilters, $db);
}

if ($filterQ !== '') {
    $needle = mb_strtolower($filterQ, 'UTF-8');
    $notes = array_values(array_filter($notes, static function (array $n) use ($needle): bool {
        return str_contains(mb_strtolower((string)$n['title'], 'UTF-8'), $needle)
            || str_contains(mb_strtolower((string)$n['body_md'], 'UTF-8'), $needle);
    }));
}

// ------------------------------------------------------------------ active note
$activeNote = null;
if (!$isNew && $requestedNoteId !== null) {
    try {
        $activeNote = notesRequireNoteAccess($user, $requestedNoteId, $db);
    } catch (NotesNotFoundException) {
        $activeNote = null;
    }
}
if (!$isNew && $activeNote === null && $notes !== []) {
    $activeNote = $notes[0];
}

// Share metadata + backlink count for active note
$shareMeta = ['share_token' => null, 'share_expires_at' => null, 'share_allow_md' => 1];
$backlinkCount = 0;
$previewHtml = '';
if ($activeNote !== null) {
    $sm = $db->prepare('SELECT share_token, share_expires_at, share_allow_md FROM notes WHERE id = :id');
    $sm->execute([':id' => $activeNote['id']]);
    $shareMeta = $sm->fetch(PDO::FETCH_ASSOC) ?: $shareMeta;

    $bl = $db->prepare(
        'SELECT COUNT(DISTINCT l.source_note_id) FROM note_links l
         JOIN notes s ON s.id = l.source_note_id
         WHERE l.target_note_id = :id AND s.trashed_at IS NULL AND s.id != :id'
    );
    $bl->execute([':id' => $activeNote['id']]);
    $backlinkCount = (int)$bl->fetchColumn();

    if ($mode === 'preview') {
        $resolved = [];
        foreach ($notes as $rn) {
            if ($rn['trashed_at'] === null && trim($rn['title']) !== '') {
                $resolved[mb_strtolower(trim($rn['title']), 'UTF-8')] = $rn['id'];
            }
        }
        $previewHtml = notesRenderMarkdown((string)$activeNote['body_md'], [
            'mode' => 'admin',
            'id_prefix' => 'h-',
            'resolved_map' => $resolved,
        ]);
    }
}

$pane = (string)($_GET['pane'] ?? '');
if (!in_array($pane, ['rail', 'list', 'editor'], true)) {
    $pane = ($isNew || $requestedNoteId !== null) ? 'editor' : 'list';
}

$baseQuery = static function (array $override = []) use ($view, $notebookId, $activeTag): string {
    $q = [];
    if ($notebookId !== null) {
        $q['notebook'] = $notebookId;
    } elseif ($activeTag !== null) {
        $q['tag'] = $activeTag;
    } elseif ($view !== 'all') {
        $q['view'] = $view;
    }
    foreach ($override as $k => $v) {
        if ($v === null || $v === '') {
            unset($q[$k]);
        } else {
            $q[$k] = $v;
        }
    }
    return '/admin/index.php' . ($q ? '?' . http_build_query($q) : '');
};

$fmtRel = static function (?string $iso): string {
    if (!$iso) {
        return '';
    }
    try {
        $ts = (new DateTimeImmutable($iso))->getTimestamp();
        $diff = time() - $ts;
        if ($diff < 60) { return 'just now'; }
        if ($diff < 3600) { return (int)floor($diff / 60) . 'm ago'; }
        if ($diff < 86400) { return (int)floor($diff / 3600) . 'h ago'; }
        return (new DateTimeImmutable($iso))->format('M j');
    } catch (Exception) {
        return '';
    }
};

$snippetOf = static function (string $body): string {
    $plain = trim((string)preg_replace('/\s+/', ' ', strip_tags($body)));
    return mb_strlen($plain) > 110 ? mb_substr($plain, 0, 110) . '…' : $plain;
};

$wordCount = static function (string $body): int {
    $clean = trim((string)preg_replace('/\s+/', ' ', $body));
    return $clean === '' ? 0 : count(explode(' ', $clean));
};

$companionName = notesCompanionName();
$backHref = $pane === 'editor' ? $baseQuery(['pane' => 'list']) : ($pane === 'list' ? $baseQuery(['pane' => 'rail']) : '/admin/index.php');
$backDisabled = $pane === 'rail';

$draftTitle = $isNew ? $wikilinkTarget : ($activeNote['title'] ?? '');
$draftBody = $isNew ? '' : ($activeNote['body_md'] ?? '');
$draftNotebookId = $activeNote['notebook_id'] ?? $notebookId ?? ($notebooks[0]['id'] ?? 0);
$hasShare = !empty($shareMeta['share_token']);
$shareUrl = $hasShare ? '/share.php?token=' . rawurlencode((string)$shareMeta['share_token']) : '';

notesRenderHeader('Notes', 'notes', $user, [
    'db' => $db,
    'back_href' => $backHref,
    'back_disabled' => $backDisabled,
    'context' => [
        'page' => 'notes',
        'note_id' => $activeNote['id'] ?? null,
        'note_version' => $activeNote['version'] ?? null,
        'notebook_id' => $notebookId ?? ($activeNote['notebook_id'] ?? null),
        'tag' => $activeTag,
    ],
]);
?>
<div class="note-workspace" id="note-workspace"
     data-pane="<?= notesE($pane) ?>"
     data-note-id="<?= notesE($activeNote['id'] ?? '') ?>"
     data-note-version="<?= notesE($activeNote['version'] ?? '') ?>"
     data-note-title="<?= notesE($activeNote['title'] ?? '') ?>"
     data-note-notebook-id="<?= notesE($draftNotebookId) ?>"
     data-note-pinned="<?= !empty($activeNote['is_pinned']) ? '1' : '0' ?>"
     data-note-trashed="<?= !empty($activeNote['trashed_at']) ? '1' : '0' ?>"
     data-is-new="<?= $isNew ? '1' : '0' ?>"
     data-mode="<?= notesE($mode) ?>">

  <!-- Left Rail (220px desktop / 44px strip tablet / pane=rail mobile) -->
  <aside id="note-rail" aria-label="Notebooks and filters">
    <a href="/admin/daily.php" data-rail-link="today">
      <span class="note-rail__icon" aria-hidden="true">☀</span>
      <span class="note-rail__label">Today</span>
    </a>
    <a href="/admin/index.php?pane=list"<?= ($view === 'all' && $notebookId === null && $activeTag === null) ? ' aria-current="page"' : '' ?>>
      <span class="note-rail__icon" aria-hidden="true">▤</span>
      <span class="note-rail__label">All Notes</span>
      <span class="note-rail__count"><?= (int)$counts['all_cnt'] ?></span>
    </a>
    <a href="/admin/index.php?view=pinned&amp;pane=list"<?= $view === 'pinned' ? ' aria-current="page"' : '' ?>>
      <span class="note-rail__icon" aria-hidden="true">★</span>
      <span class="note-rail__label">Pinned</span>
      <span class="note-rail__count"><?= (int)$counts['pin_cnt'] ?></span>
    </a>
    <a href="/admin/index.php?view=trash&amp;pane=list"<?= $view === 'trash' ? ' aria-current="page"' : '' ?>>
      <span class="note-rail__icon" aria-hidden="true">⌫</span>
      <span class="note-rail__label">Trash</span>
      <span class="note-rail__count"><?= (int)$counts['trash_cnt'] ?></span>
    </a>

    <div class="note-rail__heading">Notebooks</div>
    <?php foreach ($notebooks as $nb): ?>
      <a href="/admin/index.php?notebook=<?= (int)$nb['id'] ?>&amp;pane=list"<?= $notebookId === $nb['id'] ? ' aria-current="page"' : '' ?>>
        <span class="note-rail__icon"><span class="note-nb-dot" data-nb="<?= (int)$nb['color_idx'] ?>" aria-hidden="true"></span></span>
        <span class="note-rail__label"><?= notesE($nb['name']) ?></span>
        <span class="note-rail__count"><?= (int)$nb['note_count'] ?></span>
      </a>
    <?php endforeach; ?>
    <form class="note-rail__form note-rail__label" id="new-notebook-form">
      <div class="input-group input-group-sm mt-1">
        <label class="visually-hidden" for="new-notebook-name">New notebook</label>
        <input type="text" class="form-control" id="new-notebook-name" placeholder="+ New notebook" maxlength="80">
        <button class="btn btn-outline-secondary" type="submit" aria-label="Create notebook">Add</button>
      </div>
    </form>

    <?php if ($tags !== []): ?>
      <div class="note-rail__heading">Tags</div>
      <?php foreach (array_slice($tags, 0, 30) as $t): ?>
        <a href="/admin/index.php?tag=<?= rawurlencode($t['tag']) ?>&amp;pane=list"<?= $activeTag === $t['tag'] ? ' aria-current="page"' : '' ?>>
          <span class="note-rail__icon" aria-hidden="true">#</span>
          <span class="note-rail__label"><?= notesE($t['tag']) ?></span>
          <span class="note-rail__count"><?= (int)$t['count'] ?></span>
        </a>
      <?php endforeach; ?>
    <?php endif; ?>

    <?php if ($templates !== []): ?>
      <div class="note-rail__heading">Templates</div>
      <div class="note-rail__form note-rail__label">
        <label class="visually-hidden" for="template-picker">New from template</label>
        <select class="form-select form-select-sm" id="template-picker">
          <option value="">New from template…</option>
          <?php foreach ($templates as $tpl): ?>
            <option value="<?= (int)$tpl['id'] ?>"><?= notesE($tpl['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    <?php endif; ?>
  </aside>

  <!-- Middle Note List (280px desktop / pane=list mobile) -->
  <section id="note-list" aria-label="Notes list">
    <div class="note-list__header">
      <button type="button" class="btn btn-sm btn-outline-secondary d-none d-md-inline-flex" id="btn-toggle-rail" title="Toggle sidebar ([)" aria-label="Toggle sidebar">☰</button>
      <label class="visually-hidden" for="note-list-filter">Filter notes</label>
      <input type="search" class="form-control form-control-sm note-list__filter" id="note-list-filter" style="min-width:0"
             placeholder="Filter… (⌘K)" value="<?= notesE($filterQ) ?>">
      <a class="btn btn-sm btn-primary text-nowrap flex-shrink-0" href="<?= notesE($baseQuery(['new' => '1', 'pane' => 'editor', 'mode' => 'write'])) ?>" id="btn-new-note" title="New note">+ New</a>
    </div>
    <div id="note-list-rows">
      <?php if ($notes === []): ?>
        <div class="note-list__empty">
          <p class="mb-2">No notes here yet.</p>
          <?php if ($view !== 'trash'): ?>
            <a class="btn btn-sm btn-outline-primary" href="<?= notesE($baseQuery(['new' => '1', 'pane' => 'editor'])) ?>">Create your first note</a>
          <?php endif; ?>
        </div>
      <?php else: ?>
        <?php foreach ($notes as $row):
          $isSelected = !$isNew && $activeNote !== null && $row['id'] === $activeNote['id'];
          $rowTitle = trim((string)$row['title']);
          $rowNb = $notebookById[$row['notebook_id']] ?? null;
          $snip = $snippetOf((string)$row['body_md']);
        ?>
          <a class="note-row" href="<?= notesE($baseQuery(['note' => $row['id'], 'pane' => 'editor'])) ?>"
             data-row-note-id="<?= (int)$row['id'] ?>"
             data-row-search="<?= notesE(mb_strtolower($rowTitle . ' ' . $snip, 'UTF-8')) ?>"
             <?= $isSelected ? 'aria-current="true"' : '' ?>>
            <span class="note-row__title<?= $rowTitle === '' ? ' note-row__title--untitled' : '' ?>">
              <?= !empty($row['is_pinned']) ? '★ ' : '' ?><?= notesE($rowTitle !== '' ? $rowTitle : 'Untitled') ?>
            </span>
            <?php if ($snip !== ''): ?>
              <span class="note-row__snippet"><?= notesE($snip) ?></span>
            <?php endif; ?>
            <span class="note-row__meta">
              <?php if ($rowNb !== null): ?>
                <span class="note-nb-dot" data-nb="<?= (int)$rowNb['color_idx'] ?>" aria-hidden="true"></span>
                <span class="note-ellipsis"><?= notesE($rowNb['name']) ?></span>
                <span aria-hidden="true">·</span>
              <?php endif; ?>
              <span><?= notesE($fmtRel($row['updated_at'])) ?></span>
              <?php if (($row['source_type'] ?? 'human') !== 'human'): ?>
                <span class="note-status-pill"><?= notesE($row['source_type']) ?></span>
              <?php endif; ?>
            </span>
          </a>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
  </section>

  <!-- Right Editor Canvas (~68ch measure) -->
  <section class="note-editor-pane" aria-label="Note editor">
    <div class="note-editor-column">
      <?php if (!$isNew && $activeNote === null): ?>
        <div class="note-editor-empty">
          <h1 class="h4 mb-2">Pick a note, or start a new one</h1>
          <p class="mb-3">Press <kbd>⌘K</kbd> / <kbd>Ctrl+K</kbd> to search, or jump to <a href="/admin/daily.php">Today</a>.</p>
          <a class="btn btn-primary" href="<?= notesE($baseQuery(['new' => '1', 'pane' => 'editor'])) ?>">New Note</a>
        </div>
      <?php else: ?>
        <?php if (!empty($activeNote['trashed_at'])): ?>
          <div class="alert alert-warning note-alert d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3" role="status">
            <span>This note is in Trash.</span>
            <div class="d-flex gap-2">
              <button type="button" class="btn btn-sm btn-primary" id="btn-restore-note">Restore</button>
              <button type="button" class="btn btn-sm btn-danger" id="btn-delete-forever">Delete forever</button>
            </div>
          </div>
        <?php endif; ?>

        <div class="alert alert-warning note-alert mb-3" id="note-conflict-banner" role="alert" hidden>
          <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
            <span><strong>Version conflict:</strong> this note changed elsewhere while you were editing.</span>
            <div class="d-flex gap-2">
              <button type="button" class="btn btn-sm btn-outline-secondary" id="btn-conflict-reload">Reload latest</button>
              <button type="button" class="btn btn-sm btn-primary" id="btn-conflict-overwrite">Keep my draft &amp; overwrite</button>
            </div>
          </div>
        </div>

        <div class="note-editor-toolbar">
          <label class="visually-hidden" for="note-notebook-select">Notebook</label>
          <select class="form-select form-select-sm" id="note-notebook-select" style="width:auto;max-width:12rem"<?= !empty($activeNote['trashed_at']) ? ' disabled' : '' ?>>
            <?php foreach ($notebooks as $nb): ?>
              <option value="<?= (int)$nb['id'] ?>"<?= (int)$draftNotebookId === (int)$nb['id'] ? ' selected' : '' ?>><?= notesE($nb['name']) ?></option>
            <?php endforeach; ?>
          </select>

          <div class="btn-group btn-group-sm note-mode" role="group" aria-label="Editor mode">
            <button type="button" class="btn btn-outline-secondary<?= $mode === 'write' ? ' active' : '' ?>" id="btn-mode-write" data-mode-btn="write" aria-pressed="<?= $mode === 'write' ? 'true' : 'false' ?>">Write</button>
            <button type="button" class="btn btn-outline-secondary<?= $mode === 'preview' ? ' active' : '' ?>" id="btn-mode-preview" data-mode-btn="preview" aria-pressed="<?= $mode === 'preview' ? 'true' : 'false' ?>">Preview</button>
          </div>

          <span class="note-editor-toolbar__spacer"></span>

          <button type="button" class="btn btn-sm btn-outline-secondary" id="btn-pin-note" aria-pressed="<?= !empty($activeNote['is_pinned']) ? 'true' : 'false' ?>" title="Pin note"<?= ($isNew || !empty($activeNote['trashed_at'])) ? ' disabled' : '' ?>>
            <?= !empty($activeNote['is_pinned']) ? '★ Pinned' : '☆ Pin' ?>
          </button>

          <div class="dropdown">
            <button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" id="btn-share-menu" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false"<?= ($isNew || !empty($activeNote['trashed_at'])) ? ' disabled' : '' ?>>
              <?= $hasShare ? 'Shared' : 'Share' ?>
            </button>
            <div class="dropdown-menu dropdown-menu-end note-share-popover" aria-labelledby="btn-share-menu" id="share-popover">
              <div id="share-enabled-box"<?= $hasShare ? '' : ' hidden' ?>>
                <p class="small mb-2">Anyone with this link can read a clean, read-only copy.</p>
                <div class="input-group input-group-sm mb-2">
                  <input type="text" class="form-control" id="share-link-input" readonly value="<?= notesE($shareUrl) ?>">
                  <button type="button" class="btn btn-outline-secondary" id="btn-copy-share">Copy</button>
                </div>
                <div class="d-flex justify-content-between align-items-center">
                  <a class="small" id="share-open-link" href="<?= notesE($shareUrl ?: '#') ?>" target="_blank" rel="noopener">Open</a>
                  <button type="button" class="btn btn-sm btn-outline-secondary" id="btn-revoke-share">Revoke link</button>
                </div>
              </div>
              <div id="share-disabled-box"<?= $hasShare ? ' hidden' : '' ?>>
                <p class="small mb-2">Create a secret read-only link for this note.</p>
                <div class="form-check mb-2">
                  <input class="form-check-input" type="checkbox" id="share-allow-md" checked>
                  <label class="form-check-label small" for="share-allow-md">Allow .md download</label>
                </div>
                <button type="button" class="btn btn-sm btn-primary w-100" id="btn-enable-share">Create share link</button>
              </div>
            </div>
          </div>

          <button type="button" class="btn btn-sm btn-outline-secondary" id="btn-attach-file" title="Attach image or file"<?= ($isNew || !empty($activeNote['trashed_at'])) ? ' disabled' : '' ?>>Attach</button>
          <input type="file" id="note-file-input" class="d-none" accept="image/png,image/jpeg,image/gif,image/webp,application/pdf,text/plain,text/markdown">

          <div class="btn-group btn-group-sm" role="group" aria-label="Note drawer">
            <button type="button" class="btn btn-outline-secondary" data-open-drawer="backlinks"<?= $isNew ? ' disabled' : '' ?>>Backlinks</button>
            <button type="button" class="btn btn-outline-secondary" data-open-drawer="history"<?= $isNew ? ' disabled' : '' ?>>History</button>
            <button type="button" class="btn btn-outline-secondary" data-open-drawer="archivist"><?= notesE($companionName) ?></button>
          </div>

          <div class="dropdown">
            <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More actions"<?= $isNew ? ' disabled' : '' ?>>⋯</button>
            <ul class="dropdown-menu dropdown-menu-end">
              <li><a class="dropdown-item" id="btn-export-md" href="<?= $activeNote ? '/api/export-markdown.php?note_id=' . (int)$activeNote['id'] . '&amp;format=md' : '#' ?>">Export .md</a></li>
              <li><button type="button" class="dropdown-item" id="btn-save-now">Save now (⌘S)</button></li>
              <li><hr class="dropdown-divider"></li>
              <?php if (empty($activeNote['trashed_at'])): ?>
                <li><button type="button" class="dropdown-item text-danger" id="btn-trash-note">Move to Trash</button></li>
              <?php else: ?>
                <li><button type="button" class="dropdown-item" id="btn-restore-note-menu">Restore</button></li>
              <?php endif; ?>
            </ul>
          </div>
        </div>

        <label class="visually-hidden" for="note-title">Note title</label>
        <input type="text" class="note-editor-title" id="note-title"
               placeholder="Untitled" maxlength="300"
               value="<?= notesE($draftTitle) ?>"<?= !empty($activeNote['trashed_at']) ? ' readonly' : '' ?>>

        <label class="visually-hidden" for="note-body">Note body (Markdown)</label>
        <textarea id="note-body" placeholder="Start writing… use [[Wiki Links]] and #tags, or paste an image."<?= $mode === 'preview' ? ' hidden' : '' ?><?= !empty($activeNote['trashed_at']) ? ' readonly' : '' ?>><?= notesE($draftBody) ?></textarea>

        <div id="note-preview"<?= $mode === 'write' ? ' hidden' : '' ?>><?= $previewHtml ?></div>

        <div class="note-editor-footer">
          <span id="note-status" class="m-0"><?= $isNew ? 'Draft' : ('Saved · v' . (int)$activeNote['version']) ?></span>
          <span>
            <button type="button" data-open-drawer="backlinks" id="note-backlinks-count"><?= $backlinkCount ?> backlink<?= $backlinkCount === 1 ? '' : 's' ?></button>
            <span aria-hidden="true"> · </span>
            <span id="note-word-count"><?= $wordCount($draftBody) ?> words</span>
          </span>
        </div>
      <?php endif; ?>
    </div>
  </section>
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
