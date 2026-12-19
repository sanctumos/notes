<?php
// Sanctum Notes - Capture & Diff Proposals Inbox (VISUAL-SPEC §6, §9).
// Hard rules: Bulk Dismiss is two-step and ONLY for `capture` cards; NO bulk accept;
// Proposed Edits (`patch`, `append`, `replace`) are strictly one-by-one.
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/notes.php';
require_once __DIR__ . '/../includes/notebooks.php';
require_once __DIR__ . '/../includes/proposals.php';

$user = notesRequirePage();
$db = notesGetDb();

$tab = (string)($_GET['tab'] ?? 'captures');
if (!in_array($tab, ['captures', 'edits', 'resolved'], true)) {
    $tab = 'captures';
}
$agentFilter = isset($_GET['agent']) && ctype_digit((string)$_GET['agent']) ? (int)$_GET['agent'] : null;

$pendingAll = notesListProposals($db, $user, ['status' => 'pending', 'limit' => 200]);
$captures = [];
$edits = [];
foreach ($pendingAll as $p) {
    if ($agentFilter !== null && (int)$p['agent_user_id'] !== $agentFilter) {
        continue;
    }
    if ($p['kind'] === 'capture') {
        $captures[] = $p;
    } else {
        $edits[] = $p;
    }
}
$captureCount = count(array_filter($pendingAll, static fn(array $p): bool => $p['kind'] === 'capture'));
$editCount = count(array_filter($pendingAll, static fn(array $p): bool => $p['kind'] !== 'capture'));

$resolved = [];
if ($tab === 'resolved') {
    $accepted = notesListProposals($db, $user, ['status' => 'accepted', 'limit' => 50]);
    $dismissed = notesListProposals($db, $user, ['status' => 'dismissed', 'limit' => 50]);
    $resolved = array_merge($accepted, $dismissed);
    usort($resolved, static fn(array $a, array $b): int => strcmp((string)($b['resolved_at'] ?? $b['updated_at']), (string)($a['resolved_at'] ?? $a['updated_at'])));
    $resolved = array_slice($resolved, 0, 80);
    if ($agentFilter !== null) {
        $resolved = array_values(array_filter($resolved, static fn(array $p): bool => (int)$p['agent_user_id'] === $agentFilter));
    }
}

$notebooks = notesListNotebooks(['owner_user_id' => $user['id']], $db);
$agentsStmt = $db->query("SELECT id, username, display_name FROM users WHERE account_type = 'agent' ORDER BY username ASC");
$agents = $agentsStmt ? $agentsStmt->fetchAll(PDO::FETCH_ASSOC) : [];

notesRenderHeader('Inbox', 'inbox', $user, [
    'db' => $db,
    'context' => ['page' => 'inbox'],
]);
?>
<div class="note-page" id="note-inbox-page" data-tab="<?= notesE($tab) ?>">
  <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div>
      <h1 class="h4 m-0 fw-bold">Inbox</h1>
      <p class="note-muted small mb-0">Review captures and suggested edits from your agents. Nothing changes a note until you accept it.</p>
    </div>
    <?php if ($agents !== []): ?>
      <form method="get" action="/admin/inbox.php" class="d-flex align-items-center gap-2">
        <input type="hidden" name="tab" value="<?= notesE($tab) ?>">
        <label class="small note-muted" for="inbox-agent-filter">Agent</label>
        <select id="inbox-agent-filter" name="agent" class="form-select form-select-sm" onchange="this.form.submit()">
          <option value="">All agents</option>
          <?php foreach ($agents as $ag): ?>
            <option value="<?= (int)$ag['id'] ?>"<?= $agentFilter === (int)$ag['id'] ? ' selected' : '' ?>><?= notesE($ag['display_name'] ?: $ag['username']) ?></option>
          <?php endforeach; ?>
        </select>
      </form>
    <?php endif; ?>
  </div>

  <ul class="nav nav-tabs mb-3" role="tablist" aria-label="Inbox sections">
    <li class="nav-item" role="presentation">
      <a class="nav-link<?= $tab === 'captures' ? ' active' : '' ?>" href="/admin/inbox.php?tab=captures<?= $agentFilter ? '&amp;agent=' . $agentFilter : '' ?>" role="tab" aria-selected="<?= $tab === 'captures' ? 'true' : 'false' ?>">
        Captures <span class="badge rounded-pill note-nav-badge ms-1" id="tab-count-captures"><?= $captureCount ?></span>
      </a>
    </li>
    <li class="nav-item" role="presentation">
      <a class="nav-link<?= $tab === 'edits' ? ' active' : '' ?>" href="/admin/inbox.php?tab=edits<?= $agentFilter ? '&amp;agent=' . $agentFilter : '' ?>" role="tab" aria-selected="<?= $tab === 'edits' ? 'true' : 'false' ?>">
        Proposed Edits <span class="badge rounded-pill note-nav-badge ms-1" id="tab-count-edits"><?= $editCount ?></span>
      </a>
    </li>
    <li class="nav-item" role="presentation">
      <a class="nav-link<?= $tab === 'resolved' ? ' active' : '' ?>" href="/admin/inbox.php?tab=resolved<?= $agentFilter ? '&amp;agent=' . $agentFilter : '' ?>" role="tab" aria-selected="<?= $tab === 'resolved' ? 'true' : 'false' ?>">
        Resolved
      </a>
    </li>
  </ul>

  <?php if ($tab === 'captures'): ?>
    <?php if ($captures !== []): ?>
      <!-- Two-step Bulk Dismiss trigger + bar (CAPTURE cards only; NO bulk accept) -->
      <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3" id="inbox-bulk-idle-row">
        <span class="note-muted small">Dismiss noisy captures in bulk — accepts are always one-by-one.</span>
        <button type="button" class="btn btn-sm btn-outline-secondary" id="btn-bulk-start">Select to dismiss</button>
      </div>
      <div class="note-bulk-bar mb-3" id="inbox-bulk-bar" data-step="idle">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 w-100">
          <div class="d-flex align-items-center gap-2">
            <span class="small fw-semibold" data-bulk-msg="select" hidden><span id="bulk-selected-count">0</span> capture(s) selected</span>
            <span class="small fw-semibold" data-bulk-msg="confirm" hidden>Dismiss <span id="bulk-confirm-count">0</span> selected capture(s)? They move to Resolved.</span>
          </div>
          <div class="d-flex align-items-center gap-2">
            <button type="button" class="btn btn-sm btn-outline-secondary" id="btn-bulk-all" hidden>Select all</button>
            <button type="button" class="btn btn-sm btn-outline-danger" id="btn-bulk-review" hidden disabled>Dismiss selected…</button>
            <button type="button" class="btn btn-sm btn-danger" id="btn-bulk-confirm" hidden>Confirm dismiss</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="btn-bulk-cancel" hidden>Cancel</button>
          </div>
        </div>
      </div>
    <?php endif; ?>

    <?php if ($captures === []): ?>
      <div class="note-card"><div class="note-card__body note-empty">
        <p class="mb-0">No pending captures. When an agent sends a quick note or clipping, it lands here.</p>
      </div></div>
    <?php else: ?>
      <div class="d-flex flex-column gap-3" id="inbox-captures-list">
        <?php foreach ($captures as $p): ?>
          <article class="note-card note-proposal" data-proposal-id="<?= (int)$p['id'] ?>" data-kind="capture">
            <div class="note-card__body">
              <div class="note-proposal__head">
                <label class="form-check m-0" data-bulk-check-wrap hidden>
                  <input type="checkbox" class="form-check-input note-bulk-check" value="<?= (int)$p['id'] ?>" aria-label="Select capture <?= (int)$p['id'] ?>">
                </label>
                <span class="note-status-pill">Capture</span>
                <span class="note-muted small">from <strong><?= notesE($p['agent_username']) ?></strong></span>
                <?php if (!empty($p['source_label'])): ?>
                  <span class="note-muted small">· via <?= notesE($p['source_label']) ?></span>
                <?php endif; ?>
                <span class="note-muted small ms-auto"><?= notesE($p['created_at']) ?></span>
              </div>
              <h2 class="note-proposal__title"><?= notesE($p['proposed_title'] ?: 'Untitled capture') ?></h2>
              <div class="note-proposal__body"><?= notesE((string)$p['proposed_body_md']) ?></div>
              <?php if (!empty($p['proposed_tags'])): ?>
                <div class="mt-2 d-flex flex-wrap gap-1">
                  <?php foreach ($p['proposed_tags'] as $tg): ?>
                    <span class="note-tag-pill">#<?= notesE(ltrim((string)$tg, '#')) ?></span>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
              <?php if (!empty($p['rationale'])): ?>
                <p class="note-muted small mt-2 mb-0"><em>Why:</em> <?= notesE($p['rationale']) ?></p>
              <?php endif; ?>
              <div class="d-flex flex-wrap align-items-center gap-2 mt-3">
                <select class="form-select form-select-sm" style="width:auto" data-accept-notebook="<?= (int)$p['id'] ?>" aria-label="Destination notebook">
                  <?php foreach ($notebooks as $nb): ?>
                    <option value="<?= (int)$nb['id'] ?>"<?= (int)($p['target_notebook_id'] ?? 0) === (int)$nb['id'] ? ' selected' : '' ?>><?= notesE($nb['name']) ?></option>
                  <?php endforeach; ?>
                </select>
                <button type="button" class="btn btn-sm btn-primary" data-action-accept="<?= (int)$p['id'] ?>">Accept as note</button>
                <button type="button" class="btn btn-sm btn-outline-secondary"
                        data-action-edit="<?= (int)$p['id'] ?>"
                        data-edit-title="<?= notesE((string)($p['proposed_title'] ?? '')) ?>"
                        data-edit-body="<?= notesE((string)($p['proposed_body_md'] ?? '')) ?>"
                        data-edit-kind="capture"
                        data-edit-base="">Edit &amp; accept</button>
                <button type="button" class="btn btn-sm btn-outline-danger ms-auto" data-action-dismiss="<?= (int)$p['id'] ?>">Dismiss</button>
              </div>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

  <?php elseif ($tab === 'edits'): ?>
    <!-- Proposed Edits: STRICTLY one-by-one. NO bulk bar, NO checkboxes. -->
    <?php if ($edits === []): ?>
      <div class="note-card"><div class="note-card__body note-empty">
        <p class="mb-0">No pending proposed edits. Suggested changes to existing notes appear here with a line diff.</p>
      </div></div>
    <?php else: ?>
      <div class="d-flex flex-column gap-3" id="inbox-edits-list">
        <?php foreach ($edits as $p):
          $hunks = $p['diff_hunks'] ?? [];
        ?>
          <article class="note-card note-proposal" data-proposal-id="<?= (int)$p['id'] ?>" data-kind="<?= notesE($p['kind']) ?>">
            <div class="note-card__body">
              <div class="note-proposal__head">
                <span class="note-status-pill"><?= notesE(ucfirst($p['kind'])) ?></span>
                <span class="note-muted small">from <strong><?= notesE($p['agent_username']) ?></strong></span>
                <?php if ($p['target_note_id']): ?>
                  <span class="note-muted small">· on <a href="/admin/index.php?note=<?= (int)$p['target_note_id'] ?>&amp;pane=editor"><?= notesE($p['target_note_title'] ?: ('Note #' . $p['target_note_id'])) ?></a></span>
                <?php endif; ?>
                <?php if (!empty($p['source_label'])): ?>
                  <span class="note-muted small">· <?= notesE($p['source_label']) ?></span>
                <?php endif; ?>
                <span class="note-muted small ms-auto"><?= notesE($p['created_at']) ?></span>
              </div>

              <?php if (!empty($p['is_stale'])): ?>
                <div class="alert alert-warning note-alert py-2 px-3 small mb-2" role="status">
                  <strong>Stale proposal:</strong> based on v<?= (int)$p['base_version'] ?>, but the note is now at v<?= (int)$p['current_target_version'] ?>. Review carefully or use <em>Edit &amp; accept</em>.
                </div>
              <?php endif; ?>

              <?php if (!empty($p['rationale'])): ?>
                <p class="small mb-2"><strong>Rationale:</strong> <?= notesE($p['rationale']) ?></p>
              <?php endif; ?>

              <?php if ($hunks !== []): ?>
                <div class="note-diff" aria-label="Proposed diff">
                  <?php foreach ($hunks as $h): ?>
                    <div class="note-diff__hunk">@@ -<?= (int)$h['old_start'] ?> +<?= (int)$h['new_start'] ?> @@</div>
                    <?php foreach ($h['lines'] as $ln): ?>
                      <span class="note-diff__line" data-op="<?= notesE($ln['op']) ?>"><?= notesE($ln['text']) ?></span>
                    <?php endforeach; ?>
                  <?php endforeach; ?>
                </div>
              <?php else: ?>
                <div class="note-proposal__body"><?= notesE((string)$p['proposed_body_md']) ?></div>
              <?php endif; ?>

              <div class="d-flex flex-wrap align-items-center gap-2 mt-3">
                <button type="button" class="btn btn-sm btn-primary"
                        data-action-accept="<?= (int)$p['id'] ?>"
                        data-expected-version="<?= notesE($p['current_target_version'] ?? $p['base_version'] ?? '') ?>">Accept &amp; merge</button>
                <button type="button" class="btn btn-sm btn-outline-secondary"
                        data-action-edit="<?= (int)$p['id'] ?>"
                        data-edit-title="<?= notesE((string)($p['proposed_title'] ?? $p['target_note_title'] ?? '')) ?>"
                        data-edit-body="<?= notesE((string)($p['proposed_body_md'] ?? '')) ?>"
                        data-edit-kind="<?= notesE($p['kind']) ?>"
                        data-edit-base="<?= notesE($p['current_target_version'] ?? $p['base_version'] ?? '') ?>">Edit &amp; accept</button>
                <button type="button" class="btn btn-sm btn-outline-danger ms-auto" data-action-dismiss="<?= (int)$p['id'] ?>">Dismiss</button>
              </div>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

  <?php else: ?>
    <?php if ($resolved === []): ?>
      <div class="note-card"><div class="note-card__body note-empty">
        <p class="mb-0">No resolved proposals yet.</p>
      </div></div>
    <?php else: ?>
      <div class="d-flex flex-column gap-2">
        <?php foreach ($resolved as $p): ?>
          <article class="note-card">
            <div class="note-card__body py-2 px-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
              <div>
                <span class="note-status-pill me-1"><?= notesE(ucfirst($p['status'])) ?></span>
                <span class="note-muted small me-1"><?= notesE($p['kind']) ?></span>
                <strong><?= notesE($p['proposed_title'] ?: $p['target_note_title'] ?: ('Proposal #' . $p['id'])) ?></strong>
                <span class="note-muted small"> · from <?= notesE($p['agent_username']) ?></span>
                <?php if ($p['status'] === 'accepted' && !empty($p['result_note_id'])): ?>
                  <a class="small ms-2" href="/admin/index.php?note=<?= (int)$p['result_note_id'] ?>&amp;pane=editor">Open note →</a>
                <?php endif; ?>
              </div>
              <span class="note-muted small"><?= notesE($p['resolved_at'] ?? $p['updated_at']) ?></span>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  <?php endif; ?>
</div>

<!-- Edit-before-accept modal -->
<div class="modal fade" id="proposal-edit-modal" tabindex="-1" aria-labelledby="proposal-edit-title" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <form class="modal-content" id="proposal-edit-form">
      <div class="modal-header">
        <h2 class="modal-title h6" id="proposal-edit-title">Edit before accepting</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <input type="hidden" id="pe-id">
        <input type="hidden" id="pe-expected-version">
        <div class="mb-3">
          <label class="form-label small fw-semibold" for="pe-title">Title</label>
          <input type="text" class="form-control" id="pe-title">
        </div>
        <div class="mb-3">
          <label class="form-label small fw-semibold" for="pe-body">Markdown body</label>
          <textarea class="form-control font-monospace" id="pe-body" rows="12"></textarea>
        </div>
        <div class="mb-0">
          <label class="form-label small fw-semibold" for="pe-note">Review note (optional)</label>
          <input type="text" class="form-control form-control-sm" id="pe-note" placeholder="Trimmed wording before merging">
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-sm btn-primary">Save &amp; accept</button>
      </div>
    </form>
  </div>
</div>
<?php
notesRenderFooter(['scripts' => ['/assets/js/inbox-ui.js?v=' . NOTES_ASSET_VERSION]]);
