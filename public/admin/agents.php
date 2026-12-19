<?php
// Sanctum Notes - Agents, API keys & 5-level policy controls (admin-only, VISUAL-SPEC §8).
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/notebooks.php';
require_once __DIR__ . '/../includes/agent_policies.php';

$user = notesRequirePage();
$db = notesGetDb();
$isAdmin = (($user['role'] ?? '') === 'admin');

notesRenderHeader('Agents', 'agents', $user, [
    'db' => $db,
    'context' => ['page' => 'agents'],
]);

if (!$isAdmin):
    http_response_code(403);
?>
<div class="note-page">
  <div class="note-card"><div class="note-card__body">
    <h1 class="h5">Admin access required</h1>
    <p class="note-muted mb-0">Only workspace administrators can create agents, mint API keys, or edit agent policies.</p>
  </div></div>
</div>
<?php
    notesRenderFooter();
    return;
endif;

$levels = notesAgentPolicyLevels();
$notebooks = notesListNotebooks([], $db);
$agents = $db->query(
    "SELECT id, username, display_name, email, created_at
     FROM users WHERE account_type = 'agent' ORDER BY username ASC"
)->fetchAll(PDO::FETCH_ASSOC);

$allPolicies = notesListAgentPolicies($db, $user);
$policyByAgent = [];
foreach ($allPolicies as $pol) {
    $aid = (int)$pol['agent_user_id'];
    if ($pol['notebook_id'] === null) {
        $policyByAgent[$aid]['global'] = $pol;
    } else {
        $policyByAgent[$aid]['overrides'][] = $pol;
    }
}

$keysStmt = $db->query(
    "SELECT k.id, k.user_id, k.name, k.key_prefix, k.key_kind, k.revoked_at, k.last_used_at, k.created_at
     FROM api_keys k JOIN users u ON u.id = k.user_id
     WHERE u.account_type = 'agent' ORDER BY k.created_at DESC"
);
$keysByAgent = [];
foreach ($keysStmt ? $keysStmt->fetchAll(PDO::FETCH_ASSOC) : [] as $k) {
    $keysByAgent[(int)$k['user_id']][] = $k;
}

$auditStmt = $db->query(
    "SELECT a.id, a.action, a.entity_type, a.entity_id, a.created_at, u.username
     FROM audit_logs a LEFT JOIN users u ON u.id = a.actor_user_id
     WHERE a.action LIKE 'agent%' OR a.action LIKE 'api_key%' OR a.action LIKE 'proposal%' OR a.action LIKE 'policy%'
     ORDER BY a.created_at DESC, a.id DESC LIMIT 20"
);
$auditRows = $auditStmt ? $auditStmt->fetchAll(PDO::FETCH_ASSOC) : [];
?>
<div class="note-page" id="note-agents-page">
  <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div>
      <h1 class="h4 m-0 fw-bold">Agents &amp; Policies</h1>
      <p class="note-muted small mb-0">Every new agent starts at <strong>Capture &amp; Propose</strong>. Override globally or per notebook.</p>
    </div>
    <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#create-agent-modal">＋ New agent</button>
  </div>

  <?php if ($agents === []): ?>
    <div class="note-card mb-4"><div class="note-card__body note-empty">
      <p class="mb-2">No agent accounts yet.</p>
      <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#create-agent-modal">Create your first agent</button>
    </div></div>
  <?php else: ?>
    <div class="d-flex flex-column gap-4 mb-4">
      <?php foreach ($agents as $ag):
        $aid = (int)$ag['id'];
        $gp = $policyByAgent[$aid]['global'] ?? [
            'level' => NOTES_POLICY_DEFAULT_LEVEL,
            'max_captures_per_hour' => NOTES_POLICY_DEFAULT_MAX_CAPTURES,
            'allow_public_share' => false,
        ];
        $overrides = $policyByAgent[$aid]['overrides'] ?? [];
        $keys = $keysByAgent[$aid] ?? [];
      ?>
        <section class="note-card" data-agent-card="<?= $aid ?>">
          <div class="note-card__body">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
              <div>
                <h2 class="h5 m-0 fw-bold"><?= notesE($ag['display_name'] ?: $ag['username']) ?></h2>
                <div class="note-muted small">@<?= notesE($ag['username']) ?> · <?= notesE($ag['email']) ?></div>
              </div>
              <span class="note-status-pill"><?= notesE($levels[$gp['level']]['label'] ?? $gp['level']) ?></span>
            </div>

            <!-- 5-level global policy -->
            <form class="mb-4" data-policy-form="<?= $aid ?>">
              <h3 class="h6 mb-2">Global access level</h3>
              <?php foreach ($levels as $slug => $meta): ?>
                <label class="note-policy-option">
                  <input type="radio" class="form-check-input mt-1" name="level_<?= $aid ?>" value="<?= notesE($slug) ?>"<?= $gp['level'] === $slug ? ' checked' : '' ?>>
                  <span>
                    <strong><?= notesE($meta['label']) ?></strong>
                    <?php if (!empty($meta['is_default'])): ?><span class="note-status-pill ms-1">Default</span><?php endif; ?>
                    <div class="note-muted small"><?= notesE($meta['sentence']) ?></div>
                  </span>
                </label>
              <?php endforeach; ?>
              <div class="d-flex flex-wrap align-items-center gap-3 mt-3">
                <div class="d-flex align-items-center gap-2">
                  <label class="small note-muted" for="cap-rate-<?= $aid ?>">Max captures / hour</label>
                  <input type="number" class="form-control form-control-sm" id="cap-rate-<?= $aid ?>" name="max_captures_per_hour" min="1" max="1000" value="<?= (int)$gp['max_captures_per_hour'] ?>" style="width:6rem">
                </div>
                <div class="form-check m-0">
                  <input type="checkbox" class="form-check-input" id="allow-share-<?= $aid ?>" name="allow_public_share"<?= !empty($gp['allow_public_share']) ? ' checked' : '' ?>>
                  <label class="form-check-label small" for="allow-share-<?= $aid ?>">Allow public sharing (Full Manage only)</label>
                </div>
                <button type="submit" class="btn btn-sm btn-primary ms-auto">Save policy</button>
              </div>
            </form>

            <!-- Per-notebook overrides -->
            <div class="mb-4">
              <h3 class="h6 mb-2">Per-notebook overrides</h3>
              <?php if ($overrides !== []): ?>
                <div class="d-flex flex-column gap-2 mb-2">
                  <?php foreach ($overrides as $ov): ?>
                    <div class="d-flex align-items-center justify-content-between gap-2 note-drawer-item m-0">
                      <span><strong><?= notesE($ov['notebook_name'] ?? ('Notebook #' . $ov['notebook_id'])) ?></strong> → <?= notesE($levels[$ov['level']]['label'] ?? $ov['level']) ?></span>
                      <button type="button" class="btn btn-sm btn-outline-danger" data-delete-override="<?= $aid ?>" data-notebook-id="<?= (int)$ov['notebook_id'] ?>">Remove</button>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php else: ?>
                <p class="note-muted small mb-2">No notebook overrides; global level applies everywhere.</p>
              <?php endif; ?>
              <?php if ($notebooks !== []): ?>
                <form class="d-flex flex-wrap align-items-center gap-2" data-override-form="<?= $aid ?>">
                  <select name="notebook_id" class="form-select form-select-sm" style="width:auto" aria-label="Notebook">
                    <?php foreach ($notebooks as $nb): ?>
                      <option value="<?= (int)$nb['id'] ?>"><?= notesE($nb['name']) ?></option>
                    <?php endforeach; ?>
                  </select>
                  <select name="level" class="form-select form-select-sm" style="width:auto" aria-label="Override level">
                    <?php foreach ($levels as $slug => $meta): ?>
                      <option value="<?= notesE($slug) ?>"><?= notesE($meta['label']) ?></option>
                    <?php endforeach; ?>
                  </select>
                  <button type="submit" class="btn btn-sm btn-outline-secondary">Add override</button>
                </form>
              <?php endif; ?>
            </div>

            <!-- API Keys -->
            <div>
              <h3 class="h6 mb-2">API keys</h3>
              <form class="d-flex flex-wrap align-items-center gap-2 mb-2" data-mint-key-form="<?= $aid ?>">
                <input type="text" name="name" class="form-control form-control-sm" placeholder="Key label (e.g. smcp-prod)" required style="max-width:16rem">
                <select name="key_kind" class="form-select form-select-sm" style="width:auto" aria-label="Key kind">
                  <option value="standard">Standard API key</option>
                  <option value="companion_bridge">Companion bridge key</option>
                </select>
                <button type="submit" class="btn btn-sm btn-outline-primary">Mint key</button>
              </form>
              <div class="alert alert-success note-alert small py-2 px-3" data-minted-box="<?= $aid ?>" hidden>
                <strong>Copy this key now — it is shown only once:</strong>
                <div class="input-group input-group-sm mt-1">
                  <input type="text" class="form-control font-monospace" readonly data-minted-value="<?= $aid ?>">
                  <button type="button" class="btn btn-outline-secondary" data-copy-minted="<?= $aid ?>">Copy</button>
                </div>
              </div>
              <?php if ($keys !== []): ?>
                <div class="table-responsive">
                  <table class="table table-sm align-middle mb-0 small">
                    <thead><tr><th>Name</th><th>Prefix</th><th>Kind</th><th>Created</th><th>Last used</th><th></th></tr></thead>
                    <tbody>
                      <?php foreach ($keys as $k): ?>
                        <tr>
                          <td><?= notesE($k['name']) ?></td>
                          <td><code><?= notesE($k['key_prefix']) ?>…</code></td>
                          <td><?= notesE($k['key_kind']) ?></td>
                          <td class="note-muted"><?= notesE($k['created_at']) ?></td>
                          <td class="note-muted"><?= notesE($k['last_used_at'] ?: 'Never') ?></td>
                          <td class="text-end">
                            <?php if ($k['revoked_at']): ?>
                              <span class="note-muted">Revoked</span>
                            <?php else: ?>
                              <button type="button" class="btn btn-sm btn-outline-danger" data-revoke-key="<?= (int)$k['id'] ?>">Revoke</button>
                            <?php endif; ?>
                          </td>
                        </tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              <?php else: ?>
                <p class="note-muted small mb-0">No keys minted for this agent yet.</p>
              <?php endif; ?>
            </div>
          </div>
        </section>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <!-- Recent Audit Log -->
  <section class="note-card">
    <div class="note-card__body">
      <h2 class="h6 mb-2">Recent agent &amp; policy audit</h2>
      <?php if ($auditRows === []): ?>
        <p class="note-muted small mb-0">No audit entries yet.</p>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table table-sm mb-0 small">
            <thead><tr><th>When</th><th>Actor</th><th>Action</th><th>Target</th></tr></thead>
            <tbody>
              <?php foreach ($auditRows as $r): ?>
                <tr>
                  <td class="note-muted"><?= notesE($r['created_at']) ?></td>
                  <td><?= notesE($r['username'] ?: 'system') ?></td>
                  <td><code><?= notesE($r['action']) ?></code></td>
                  <td class="note-muted"><?= notesE(trim(($r['entity_type'] ?? '') . ' #' . ($r['entity_id'] ?? ''), ' #')) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>
  </section>
</div>

<!-- Create Agent Modal -->
<div class="modal fade" id="create-agent-modal" tabindex="-1" aria-labelledby="create-agent-title" aria-hidden="true">
  <div class="modal-dialog">
    <form class="modal-content" id="create-agent-form">
      <div class="modal-header">
        <h2 class="modal-title h6" id="create-agent-title">New agent account</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label small fw-semibold" for="ag-username">Username</label>
          <input type="text" class="form-control" id="ag-username" name="username" required placeholder="archivist" pattern="[A-Za-z0-9][A-Za-z0-9_.-]{1,63}">
        </div>
        <div class="mb-3">
          <label class="form-label small fw-semibold" for="ag-display">Display name</label>
          <input type="text" class="form-control" id="ag-display" name="display_name" placeholder="The Archivist">
        </div>
        <div class="mb-0">
          <label class="form-label small fw-semibold" for="ag-email">Email</label>
          <input type="email" class="form-control" id="ag-email" name="email" required placeholder="archivist@example.local">
        </div>
        <p class="note-muted small mt-2 mb-0">Starts with default policy <strong>Capture &amp; Propose</strong> and cannot log in interactively.</p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-sm btn-primary">Create agent</button>
      </div>
    </form>
  </div>
</div>
<?php
notesRenderFooter(['scripts' => ['/assets/js/inbox-ui.js?v=' . NOTES_ASSET_VERSION]]);
