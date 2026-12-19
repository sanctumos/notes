<?php
// Sanctum Notes - sign out. POST + CSRF clears the session; a GET only shows a confirm button.
require_once __DIR__ . '/../includes/layout.php';

notesSendPageHeaders();
$user = notesCurrentUser();
if ($user === null) {
    notesRedirect('/admin/login.php');
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'POST') {
    $token = $_POST['csrf_token'] ?? null;
    if (notesVerifyCsrf(is_string($token) ? $token : null)) {
        notesAuditLog($user['id'], 'auth.logout', 'user', $user['id'], ['via' => 'admin_logout']);
        notesLogout();
        notesRedirect('/admin/login.php?signed_out=1', 303);
    }
    http_response_code(403);
}

notesRenderHeader('Sign out', 'logout', [], ['show_nav' => false, 'body_class' => 'note-login-page']);
?>
<div class="note-login">
  <div class="note-card note-login__card">
    <div class="note-card__body">
      <h1 class="note-login__brand">Sign out?</h1>
      <?php if ($method === 'POST'): ?>
        <div class="alert alert-danger note-alert" role="alert">Your session expired. Please try again.</div>
      <?php endif; ?>
      <p class="note-muted">Signed in as <?= notesE($user['username']) ?>.</p>
      <form method="post" action="/admin/logout.php" class="d-flex flex-wrap gap-2">
        <?= notesCsrfField() ?>
        <button type="submit" class="btn btn-primary">Sign out</button>
        <a class="btn btn-outline-secondary" href="/admin/index.php">Cancel</a>
      </form>
    </div>
  </div>
</div>
<?php notesRenderFooter(['chrome' => false]);
