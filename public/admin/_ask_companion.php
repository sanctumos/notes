<?php
// Ask {companion} bubble + boot script (VISUAL-SPEC §10, §12). Included by notesRenderFooter() on every admin page
// that renders chrome (never on /admin/companion.php). The chat itself renders into the shared drawer's companion
// tab via /assets/js/companion-boot.js. A safe no-op (prints nothing) while the companion is disabled.
require_once __DIR__ . '/../includes/companion_bridge.php';

if (notesCompanionEnabled()) {
    $notesCompanionName = notesCompanionBridgeName();
    $notesCompanionLabel = 'Ask ' . $notesCompanionName;
    ?>
<link rel="stylesheet" href="/assets/vendor/sanctum-companion-shell/css/companion.css?v=<?= notesE(NOTES_ASSET_VERSION) ?>">
<button type="button" class="note-companion-bubble" aria-label="<?= notesE($notesCompanionLabel) ?>" aria-controls="note-drawer"
        data-attention="0" data-companion-enabled="1" data-companion-name="<?= notesE($notesCompanionName) ?>" title="<?= notesE($notesCompanionLabel) ?>">
  <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 11.5a8.4 8.4 0 0 1-9 8.4 8.6 8.6 0 0 1-3.6-.8L3 20l1-4.6A8.4 8.4 0 1 1 21 11.5z"/></svg>
</button>
<script type="module" src="/assets/js/companion-boot.js?v=<?= notesE(NOTES_ASSET_VERSION) ?>"></script>
<?php
}
