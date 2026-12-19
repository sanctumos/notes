<?php
// Sanctum Notes - fullscreen Ask {companion} page (VISUAL-SPEC §1, §10). Same skin + nav, no bubble, no bottom bar.
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/companion_bridge.php';

$user = notesRequirePage();
$name = notesCompanionBridgeName();
$label = 'Ask ' . $name;
$enabled = notesCompanionEnabled();

// Context handed over from the drawer's "⤢ Expand" link (?ctx=<url-encoded JSON>); validated to the §2.3 keys.
$ctx = [];
if (isset($_GET['ctx']) && is_string($_GET['ctx']) && strlen($_GET['ctx']) < 2000) {
    $decoded = json_decode($_GET['ctx'], true);
    $ctx = is_array($decoded) ? $decoded : [];
}

notesRenderHeader($label, 'companion', $user, ['context' => $ctx, 'bottom_bar' => false, 'hide_bottom_bar' => true]);
?>
<div class="container-xl note-page">
  <div class="note-page-header">
    <h1 class="h3 mb-1"><?= notesE($label) ?></h1>
    <p class="note-muted mb-0">Your notes companion. It can see the note you had open when you expanded this page.</p>
  </div>
  <link rel="stylesheet" href="/assets/vendor/sanctum-companion-shell/css/companion.css?v=<?= notesE(NOTES_ASSET_VERSION) ?>">
  <div id="companion-app" data-companion-enabled="<?= $enabled ? '1' : '0' ?>" data-companion-name="<?= notesE($name) ?>"></div>
</div>
<?php notesRenderFooter(['scripts' => ['/assets/js/companion-boot.js?v=' . NOTES_ASSET_VERSION]]); ?>
