<?php
// Sanctum Notes - Settings (VISUAL-SPEC §1, §9). Tabs are real links; each tab has at most one primary Save.
// Appearance (default) · Share Links · Webhooks · Import / Export (its own route: this page 302s there).
// Works before P3-2/P4-1 populate anything: share links and webhooks are read straight from the P1 schema.
require_once __DIR__ . '/../includes/layout.php';

$webhookEvents = ['note.created', 'note.updated', 'note.deleted', 'inbox.proposal.created', 'inbox.proposal.decided'];

$user = notesRequirePage();
$isAdmin = notesIsAdmin($user);
$db = notesGetDb();

$tab = (string)($_GET['tab'] ?? 'appearance');
if ($tab === 'import-export') {
    notesRedirect('/admin/import-export.php', 302);
}
if (!in_array($tab, ['appearance', 'share', 'webhooks'], true)) {
    $tab = 'appearance';
}

/** First existing column among $candidates on $table, or null. */
$column = static function (string $table, array $candidates) use ($db): ?string {
    $cols = array_column($db->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC), 'name');
    foreach ($candidates as $c) {
        if (in_array($c, $cols, true)) {
            return $c;
        }
    }
    return null;
};

// ------------------------------------------------------------------ POST actions (PRG)
if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $back = match ($action) {
        'save_share_accent', 'revoke_share' => 'share',
        'create_webhook', 'toggle_webhook', 'delete_webhook', 'test_webhook' => 'webhooks',
        default => 'appearance',
    };
    $csrf = $_POST['csrf_token'] ?? null;
    if (!notesVerifyCsrf(is_string($csrf) ? $csrf : null)) {
        notesFlash('danger', 'Your session expired. Please try again.');
        notesRedirect('/admin/settings.php?tab=' . $back, 303);
    }
    $requireAdmin = static function () use ($isAdmin): void {
        if (!$isAdmin) {
            throw new InvalidArgumentException('Only administrators can change this setting.');
        }
    };
    try {
        switch ($action) {
            case 'save_skin':
                $slug = notesSaveUserSkin($user['id'], (string)($_POST['skin_slug'] ?? ''));
                notesAuditLog($user['id'], 'user.skin_update', 'user', $user['id'], ['skin_slug' => $slug]);
                notesFlash('success', $slug === null ? 'Using the site default skin.' : 'Skin set to ' . notesSkinLabel($slug) . '.');
                break;

            case 'save_default_skin':
                $requireAdmin();
                $slug = notesSetDefaultSkin((string)($_POST['default_skin_slug'] ?? ''));
                notesAuditLog($user['id'], 'settings.update', 'app_setting', null, ['key' => 'default_skin_slug', 'value' => $slug]);
                notesFlash('success', 'Site default skin set to ' . notesSkinLabel($slug) . '.');
                break;

            case 'save_share_accent':
                $requireAdmin();
                $raw = (string)($_POST['share_accent'] ?? '');
                try {
                    $accent = notesSetShareAccent($raw);
                } catch (InvalidArgumentException $e) {
                    $_SESSION['notes_field_errors'] = ['share_accent' => $e->getMessage()];
                    $_SESSION['notes_field_values'] = ['share_accent' => $raw];
                    notesRedirect('/admin/settings.php?tab=share', 303);
                }
                notesAuditLog($user['id'], 'settings.update', 'app_setting', null, ['key' => 'share_accent', 'value' => $accent]);
                notesFlash('success', 'Public page accent saved.');
                break;

            case 'revoke_share':
                $noteId = (int)($_POST['note_id'] ?? 0);
                $stmt = $db->prepare('SELECT id, created_by_user_id FROM notes WHERE id = :id AND share_token IS NOT NULL');
                $stmt->execute([':id' => $noteId]);
                $note = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($note === false || (!$isAdmin && (int)$note['created_by_user_id'] !== $user['id'])) {
                    throw new InvalidArgumentException('That share link no longer exists.');
                }
                $db->prepare('UPDATE notes SET share_token = NULL, share_expires_at = NULL WHERE id = :id')->execute([':id' => $noteId]);
                notesAuditLog($user['id'], 'note.share_revoke', 'note', $noteId);
                notesFlash('success', 'Share link revoked.');
                break;

            case 'create_webhook':
                $requireAdmin();
                $url = trim((string)($_POST['url'] ?? ''));
                $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
                if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true)) {
                    throw new InvalidArgumentException('Enter a full http(s) URL.');
                }
                $events = array_values(array_intersect($webhookEvents, (array)($_POST['events'] ?? [])));
                if ($events === []) {
                    throw new InvalidArgumentException('Pick at least one event.');
                }
                $name = trim((string)($_POST['name'] ?? '')) ?: (string)parse_url($url, PHP_URL_HOST);
                $secret = 'whsec_' . bin2hex(random_bytes(24));
                $now = notesUtcNow();
                $db->prepare(
                    'INSERT INTO webhooks (name, url, secret, events_json, is_active, created_by_user_id, created_at, updated_at)
                     VALUES (:n, :u, :s, :e, 1, :by, :t, :t)'
                )->execute([':n' => mb_substr($name, 0, 100), ':u' => $url, ':s' => $secret, ':e' => json_encode($events), ':by' => $user['id'], ':t' => $now]);
                $hookId = (int)$db->lastInsertId();
                notesAuditLog($user['id'], 'webhook.create', 'webhook', $hookId, ['url' => $url, 'events' => $events]);
                // The signing secret is shown exactly once, on the next page view.
                $_SESSION['notes_webhook_secret'] = ['id' => $hookId, 'secret' => $secret];
                notesFlash('success', 'Webhook added.');
                break;

            case 'toggle_webhook':
                $requireAdmin();
                $hookId = (int)($_POST['webhook_id'] ?? 0);
                $active = !empty($_POST['is_active']) ? 1 : 0;
                $stmt = $db->prepare('UPDATE webhooks SET is_active = :a, updated_at = :t WHERE id = :id');
                $stmt->execute([':a' => $active, ':t' => notesUtcNow(), ':id' => $hookId]);
                if ($stmt->rowCount() === 0) {
                    throw new InvalidArgumentException('That webhook no longer exists.');
                }
                notesAuditLog($user['id'], 'webhook.update', 'webhook', $hookId, ['is_active' => (bool)$active]);
                notesFlash('success', $active ? 'Webhook enabled.' : 'Webhook paused.');
                break;

            case 'delete_webhook':
                $requireAdmin();
                $hookId = (int)($_POST['webhook_id'] ?? 0);
                $stmt = $db->prepare('DELETE FROM webhooks WHERE id = :id');
                $stmt->execute([':id' => $hookId]);
                if ($stmt->rowCount() === 0) {
                    throw new InvalidArgumentException('That webhook no longer exists.');
                }
                notesAuditLog($user['id'], 'webhook.delete', 'webhook', $hookId);
                notesFlash('success', 'Webhook deleted.');
                break;

            case 'test_webhook':
                $requireAdmin();
                if (!function_exists('notesWebhookSendTest')) {
                    throw new InvalidArgumentException('Test deliveries are available once webhook dispatch is installed.');
                }
                $result = notesWebhookSendTest((int)($_POST['webhook_id'] ?? 0));
                notesFlash(!empty($result['ok']) ? 'success' : 'danger', (string)($result['message'] ?? 'Test sent.'));
                break;

            default:
                throw new InvalidArgumentException('Unknown action.');
        }
    } catch (InvalidArgumentException $e) {
        notesFlash('danger', $e->getMessage());
    }
    notesRedirect('/admin/settings.php?tab=' . $back, 303);
}

// ------------------------------------------------------------------ view data
$siteDefault = notesGetDefaultSkin();
$ownSkin = notesSkinNormalizeSlug($user['skin_slug'] ?? null);
$fieldErrors = is_array($_SESSION['notes_field_errors'] ?? null) ? $_SESSION['notes_field_errors'] : [];
$fieldValues = is_array($_SESSION['notes_field_values'] ?? null) ? $_SESSION['notes_field_values'] : [];
$newSecret = is_array($_SESSION['notes_webhook_secret'] ?? null) ? $_SESSION['notes_webhook_secret'] : null;
unset($_SESSION['notes_field_errors'], $_SESSION['notes_field_values'], $_SESSION['notes_webhook_secret']);

/** Inline --note-* declarations from a skin file, so its preview renders in that skin's real palette. */
$previewStyle = static function (string $slug): string {
    $decls = [];
    foreach (notesSkinTokens($slug) as $name => $value) {
        $decls[] = '--' . $name . ':' . $value;
    }
    return implode(';', $decls);
};

$fmtDate = static function (?string $iso): string {
    if ($iso === null || $iso === '') {
        return '—';
    }
    try {
        return (new DateTimeImmutable($iso))->format('M j, Y');
    } catch (Exception) {
        return $iso;
    }
};

$shares = [];
$mdColumn = null;
$shareCreatedColumn = null;
if ($tab === 'share') {
    $mdColumn = $column('notes', ['share_allow_md', 'share_allow_download', 'share_md_download']);
    $shareCreatedColumn = $column('notes', ['share_created_at']);
    $sql = 'SELECT id, title, share_token, share_expires_at, created_at'
        . ($shareCreatedColumn ? ', ' . $shareCreatedColumn . ' AS share_created' : '')
        . ($mdColumn ? ', ' . $mdColumn . ' AS share_md' : '')
        . ' FROM notes WHERE share_token IS NOT NULL AND trashed_at IS NULL'
        . ' AND (share_expires_at IS NULL OR share_expires_at > :now)'
        . ($isAdmin ? '' : ' AND created_by_user_id = :me')
        . ' ORDER BY updated_at DESC LIMIT 500';
    $stmt = $db->prepare($sql);
    $stmt->execute($isAdmin ? [':now' => notesUtcNow()] : [':now' => notesUtcNow(), ':me' => $user['id']]);
    $shares = $stmt->fetchAll(PDO::FETCH_ASSOC);
}
$shareAccent = notesGetShareAccent();

$webhooks = [];
if ($tab === 'webhooks' && $isAdmin) {
    $webhooks = $db->query('SELECT * FROM webhooks ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
}

notesRenderHeader('Settings', 'settings', $user, ['context' => ['page' => 'settings'], 'db' => $db]);
?>
<div class="note-page">
  <div class="page-header">
    <div>
      <h1 class="page-header__title">Settings</h1>
      <p class="page-header__subtitle">Appearance, sharing, webhooks and import/export.</p>
    </div>
  </div>
  <?php notesRenderSettingsTabs($tab); ?>

<?php if ($tab === 'appearance'): ?>
  <section class="note-card mb-4" aria-labelledby="skin-heading">
    <div class="note-card__body">
      <h2 class="note-section-title" id="skin-heading">Your skin</h2>
      <form method="post" action="/admin/settings.php?tab=appearance">
        <?= notesCsrfField() ?>
        <input type="hidden" name="action" value="save_skin">
        <div class="note-skin-grid mb-3" role="radiogroup" aria-labelledby="skin-heading">
          <?php foreach (notesSkinCatalog() as $slug => $skin): ?>
          <label class="note-skin-card" data-skin-card="<?= notesE($slug) ?>">
            <span class="note-skin-card__head">
              <input class="form-check-input mt-0" type="radio" name="skin_slug" value="<?= notesE($slug) ?>"<?= $ownSkin === $slug ? ' checked' : '' ?>>
              <span class="note-skin-card__name"><?= notesE($skin['label']) ?></span>
            </span>
            <span class="note-skin-card__desc"><?= notesE($skin['description']) ?></span>
            <span class="note-skin-preview" data-skin-preview="<?= notesE($slug) ?>" style="<?= notesE($previewStyle($slug)) ?>" aria-hidden="true">
              <span class="note-row" data-nb="1">
                <span class="note-row__title">Field notes on FTS5</span>
                <span class="note-row__snippet">Tokenizer trial results from Tuesday.</span>
                <span class="note-row__meta"><span class="note-nb-dot" data-nb="3"></span> Research · 2h ago</span>
              </span>
              <span class="note-editor-sample">Trigram trades index size for substring matching.</span>
              <span class="note-diff">
                <span class="note-diff__line" data-op="del">Trigram was 3x larger</span>
                <span class="note-diff__line" data-op="add">Trigram was 3.1× larger</span>
              </span>
            </span>
          </label>
          <?php endforeach; ?>
        </div>
        <div class="form-check mb-3">
          <input class="form-check-input" type="radio" name="skin_slug" value="" id="skin-default"<?= $ownSkin === null ? ' checked' : '' ?>>
          <label class="form-check-label" for="skin-default">Use the site default (<?= notesE(notesSkinLabel($siteDefault)) ?>)</label>
        </div>
        <button type="submit" class="btn btn-primary">Save</button>
        <?php if ($isAdmin): ?>
          <span class="form-text ms-2">Admins can preview any skin with <code>?preview_skin=</code>; previews are never saved.</span>
        <?php endif; ?>
      </form>
    </div>
  </section>

  <?php if ($isAdmin): ?>
  <section class="note-card mb-4" aria-labelledby="site-heading">
    <div class="note-card__body">
      <h2 class="note-section-title" id="site-heading">Site default skin</h2>
      <form method="post" action="/admin/settings.php?tab=appearance" class="row g-2 align-items-end">
        <?= notesCsrfField() ?>
        <input type="hidden" name="action" value="save_default_skin">
        <div class="col-sm-6 col-lg-4">
          <label class="form-label" for="default_skin_slug">Used for sign-in and anyone without their own skin</label>
          <select class="form-select" id="default_skin_slug" name="default_skin_slug">
            <?php foreach (notesSkinCatalog() as $slug => $skin): ?>
              <option value="<?= notesE($slug) ?>"<?= $slug === $siteDefault ? ' selected' : '' ?>><?= notesE($skin['label']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-auto"><button type="submit" class="btn btn-outline-primary">Save default</button></div>
      </form>
    </div>
  </section>
  <?php endif; ?>

<?php elseif ($tab === 'share'): ?>
  <section class="note-card mb-4" aria-labelledby="share-heading">
    <div class="note-card__body">
      <h2 class="note-section-title" id="share-heading">Active share links</h2>
      <?php if ($shares === []): ?>
        <p class="note-muted mb-0" data-empty="share">No active share links. Create one from a note's <strong>⋯ → Share link…</strong> menu.</p>
      <?php else: ?>
      <div class="note-table-wrap">
        <table class="table note-table mb-0" id="share-links">
          <thead><tr><th scope="col">Note</th><th scope="col">Created</th><th scope="col">Expires</th><th scope="col"><code>.md</code> download</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
          <tbody>
          <?php foreach ($shares as $s): ?>
            <tr data-share-note-id="<?= (int)$s['id'] ?>">
              <td><?= notesE($s['title'] !== '' ? $s['title'] : 'Untitled') ?></td>
              <td><?= notesE($fmtDate($s['share_created'] ?? null)) ?></td>
              <td><?= $s['share_expires_at'] === null ? 'Never' : notesE($fmtDate($s['share_expires_at'])) ?></td>
              <td><?= $mdColumn === null ? '<span class="note-muted">—</span>' : (!empty($s['share_md']) ? 'On' : 'Off') ?></td>
              <td class="text-nowrap">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-copy-link="/share.php?token=<?= notesE(rawurlencode((string)$s['share_token'])) ?>">Copy link</button>
                <form method="post" action="/admin/settings.php?tab=share" class="d-inline" data-confirm="Revoke this share link? Anyone with the link will see “This link isn't available.”" data-confirm-label="Revoke">
                  <?= notesCsrfField() ?>
                  <input type="hidden" name="action" value="revoke_share">
                  <input type="hidden" name="note_id" value="<?= (int)$s['id'] ?>">
                  <button type="submit" class="btn btn-sm btn-link">Revoke</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>
  </section>

  <section class="note-card mb-4" aria-labelledby="accent-heading">
    <div class="note-card__body">
      <h2 class="note-section-title" id="accent-heading">Public page accent</h2>
      <?php if ($isAdmin): ?>
      <form method="post" action="/admin/settings.php?tab=share" novalidate>
        <?= notesCsrfField() ?>
        <input type="hidden" name="action" value="save_share_accent">
        <label class="form-label" for="share_accent">Link and button colour on <code>/share.php</code></label>
        <div class="note-accent-row">
          <input type="color" class="form-control form-control-color<?= isset($fieldErrors['share_accent']) ? ' is-invalid' : '' ?>" id="share_accent" name="share_accent"
                 value="<?= notesE(notesNormalizeHex((string)($fieldValues['share_accent'] ?? '')) ?? $shareAccent) ?>"
                 aria-describedby="share_accent_help<?= isset($fieldErrors['share_accent']) ? ' share_accent_error' : '' ?>"
                 <?= isset($fieldErrors['share_accent']) ? 'aria-invalid="true"' : '' ?>>
          <span class="note-share-preview" style="--share-accent:<?= notesE($shareAccent) ?>;--share-on-accent:#ffffff">Download .md</span>
          <span class="form-text">Current <?= notesE($shareAccent) ?> · <?= number_format(notesHexContrastRatio($shareAccent, '#ffffff'), 2) ?>:1 on white</span>
          <button type="submit" class="btn btn-primary">Save</button>
        </div>
        <?php if (isset($fieldErrors['share_accent'])): ?>
          <div class="note-field-error mt-1" id="share_accent_error" role="alert"><?= notesE($fieldErrors['share_accent']) ?></div>
        <?php endif; ?>
        <div class="form-text" id="share_accent_help">Default <code>#0047ff</code>. Needs at least 4.5:1 contrast against white.</div>
      </form>
      <?php else: ?>
        <p class="note-muted mb-0">Shared pages use <code><?= notesE($shareAccent) ?></code>. Only administrators can change it.</p>
      <?php endif; ?>
    </div>
  </section>

<?php else: ?>
  <?php if (!$isAdmin): ?>
  <section class="note-card mb-4"><div class="note-card__body">
    <p class="note-muted mb-0">Only administrators can manage webhooks.</p>
  </div></section>
  <?php else: ?>
  <?php if ($newSecret !== null): ?>
    <div class="alert alert-warning note-alert" role="status" id="webhook-secret">
      <strong>Signing secret for webhook #<?= (int)$newSecret['id'] ?>.</strong> Copy it now; it is shown only once.
      <code class="note-secret mt-2"><?= notesE($newSecret['secret']) ?></code>
    </div>
  <?php endif; ?>
  <section class="note-card mb-4" aria-labelledby="hooks-heading">
    <div class="note-card__body">
      <h2 class="note-section-title" id="hooks-heading">Endpoints</h2>
      <?php if ($webhooks === []): ?>
        <p class="note-muted" data-empty="webhooks">No webhooks yet.</p>
      <?php else: ?>
      <div class="note-table-wrap mb-3">
        <table class="table note-table mb-0" id="webhook-list">
          <thead><tr><th scope="col">URL</th><th scope="col">Events</th><th scope="col">Active</th><th scope="col">Last delivery</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
          <tbody>
          <?php foreach ($webhooks as $h):
              $events = json_decode((string)$h['events_json'], true);
              $events = is_array($events) ? $events : [];
              $code = $h['last_status_code'] === null ? null : (int)$h['last_status_code'];
              $state = $h['last_delivered_at'] === null ? 'none' : ($code !== null && $code >= 200 && $code < 300 && $h['last_error'] === null ? 'ok' : 'error');
          ?>
            <tr data-webhook-id="<?= (int)$h['id'] ?>">
              <td><strong><?= notesE($h['name']) ?></strong><br><span class="note-muted"><?= notesE($h['url']) ?></span></td>
              <td><?= notesE(implode(', ', $events)) ?></td>
              <td>
                <form method="post" action="/admin/settings.php?tab=webhooks" class="form-check form-switch m-0">
                  <?= notesCsrfField() ?>
                  <input type="hidden" name="action" value="toggle_webhook">
                  <input type="hidden" name="webhook_id" value="<?= (int)$h['id'] ?>">
                  <input class="form-check-input" type="checkbox" role="switch" name="is_active" value="1" id="hook-active-<?= (int)$h['id'] ?>"
                         <?= (int)$h['is_active'] === 1 ? 'checked' : '' ?> data-autosubmit>
                  <label class="form-check-label visually-hidden" for="hook-active-<?= (int)$h['id'] ?>">Active</label>
                  <noscript><button type="submit" class="btn btn-sm btn-link">Apply</button></noscript>
                </form>
              </td>
              <td>
                <span class="note-status-pill" data-state="<?= $state ?>"<?= $h['last_error'] !== null ? ' title="' . notesE($h['last_error']) . '" data-bs-toggle="tooltip"' : '' ?>>
                  <?= $state === 'none' ? 'Never' : notesE($fmtDate($h['last_delivered_at'])) . ' · ' . ($code ?? '—') ?>
                </span>
              </td>
              <td class="text-nowrap">
                <form method="post" action="/admin/settings.php?tab=webhooks" class="d-inline">
                  <?= notesCsrfField() ?>
                  <input type="hidden" name="action" value="test_webhook">
                  <input type="hidden" name="webhook_id" value="<?= (int)$h['id'] ?>">
                  <button type="submit" class="btn btn-sm btn-outline-secondary"<?= function_exists('notesWebhookSendTest') ? '' : ' disabled title="Available once webhook dispatch is installed"' ?>>Send test</button>
                </form>
                <form method="post" action="/admin/settings.php?tab=webhooks" class="d-inline" data-confirm="Delete this webhook? Deliveries stop immediately." data-confirm-label="Delete">
                  <?= notesCsrfField() ?>
                  <input type="hidden" name="action" value="delete_webhook">
                  <input type="hidden" name="webhook_id" value="<?= (int)$h['id'] ?>">
                  <button type="submit" class="btn btn-sm btn-link">Delete</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>

      <h3 class="h6 mt-3">Add an endpoint</h3>
      <form method="post" action="/admin/settings.php?tab=webhooks" class="row g-3">
        <?= notesCsrfField() ?>
        <input type="hidden" name="action" value="create_webhook">
        <div class="col-md-4">
          <label class="form-label" for="hook-name">Name</label>
          <input class="form-control" id="hook-name" name="name" type="text" maxlength="100" placeholder="Optional">
        </div>
        <div class="col-md-8">
          <label class="form-label" for="hook-url">URL</label>
          <input class="form-control" id="hook-url" name="url" type="url" required placeholder="https://example.com/hooks/notes">
        </div>
        <fieldset class="col-12">
          <legend class="form-label fs-6">Events</legend>
          <div class="note-events">
            <?php foreach ($webhookEvents as $i => $ev): ?>
            <div class="form-check">
              <input class="form-check-input" type="checkbox" name="events[]" value="<?= notesE($ev) ?>" id="hook-ev-<?= $i ?>" checked>
              <label class="form-check-label" for="hook-ev-<?= $i ?>"><code><?= notesE($ev) ?></code></label>
            </div>
            <?php endforeach; ?>
          </div>
        </fieldset>
        <div class="col-12"><button type="submit" class="btn btn-primary">Save</button></div>
      </form>
    </div>
  </section>
  <?php endif; ?>
<?php endif; ?>
</div>

<div class="modal fade" id="note-confirm-modal" tabindex="-1" aria-labelledby="note-confirm-title" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
    <div class="modal-header"><h2 class="modal-title h5" id="note-confirm-title">Are you sure?</h2>
      <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body"><p class="mb-0" id="note-confirm-text"></p></div>
    <div class="modal-footer">
      <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
      <button type="button" class="btn btn-danger" id="note-confirm-go">Confirm</button>
    </div>
  </div></div>
</div>
<script>
(function () {
  'use strict';
  var pending = null;
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form.hasAttribute('data-confirm') || form.dataset.confirmed === '1' || !window.bootstrap) { return; }
    e.preventDefault();
    pending = form;
    document.getElementById('note-confirm-text').textContent = form.getAttribute('data-confirm');
    document.getElementById('note-confirm-go').textContent = form.getAttribute('data-confirm-label') || 'Confirm';
    window.bootstrap.Modal.getOrCreateInstance(document.getElementById('note-confirm-modal')).show();
  });
  document.getElementById('note-confirm-go').addEventListener('click', function () {
    if (pending) { pending.dataset.confirmed = '1'; pending.submit(); }
  });
  document.querySelectorAll('[data-autosubmit]').forEach(function (el) {
    el.addEventListener('change', function () { el.form.submit(); });
  });
  document.querySelectorAll('[data-copy-link]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var url = window.location.origin + btn.getAttribute('data-copy-link');
      var done = function () { var t = btn.textContent; btn.textContent = 'Copied'; setTimeout(function () { btn.textContent = t; }, 1500); };
      if (navigator.clipboard) { navigator.clipboard.writeText(url).then(done, function () { window.prompt('Copy link', url); }); }
      else { window.prompt('Copy link', url); }
    });
  });
  document.addEventListener('DOMContentLoaded', function () {
    if (!window.bootstrap) { return; }
    document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function (el) { new window.bootstrap.Tooltip(el); });
  });
})();
</script>
<?php notesRenderFooter();
