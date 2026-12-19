<?php
// Sanctum Notes - human sign-in (site default skin, CSRF, session auth) and the forced
// `must_change_password` step (?step=change-password), so Settings keeps exactly its 4 tabs.
require_once __DIR__ . '/../includes/layout.php';

notesSendPageHeaders();
$next = notesSafeNextPath($_POST['next'] ?? $_GET['next'] ?? null);
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$current = notesCurrentUser();
if ($current !== null && $current['account_type'] !== 'human') {
    notesLogout();
    $current = null;
}
$step = $current !== null && $current['must_change_password'] ? 'change-password' : 'login';

if ($current !== null && $step === 'login') {
    notesRedirect($next);
}

$error = null;
$login = '';
if ($method === 'POST') {
    $csrf = $_POST['csrf_token'] ?? null;
    if (!notesVerifyCsrf(is_string($csrf) ? $csrf : null)) {
        http_response_code(403);
        $error = 'Your session expired. Please try again.';
    } elseif ($step === 'login') {
        $login = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        if ($login === '' || $password === '') {
            http_response_code(400);
            $error = 'Enter your username and password.';
        } else {
            $user = notesLogin($login, $password);
            if ($user === null) {
                notesAuditLog(null, 'auth.login_failed', 'user', null, ['login' => mb_substr($login, 0, 100), 'via' => 'admin_login']);
                http_response_code(401);
                $error = 'Invalid username or password.';
            } else {
                notesAuditLog($user['id'], 'auth.login', 'user', $user['id'], ['via' => 'admin_login']);
                notesRedirect($user['must_change_password']
                    ? '/admin/login.php?step=change-password&next=' . rawurlencode($next)
                    : $next, 303);
            }
        }
    } else {
        $new = (string)($_POST['new_password'] ?? '');
        if ($new !== (string)($_POST['confirm_password'] ?? '')) {
            http_response_code(400);
            $error = 'The new passwords do not match.';
        } elseif (notesVerifyPassword($current['username'], $new) !== null) {
            http_response_code(400);
            $error = 'Choose a password different from your current one.';
        } else {
            try {
                notesUpdateUser($current['id'], ['password' => $new, 'must_change_password' => false]);
                notesAuditLog($current['id'], 'user.password_change', 'user', $current['id'], ['via' => 'forced_change']);
                notesFlash('success', 'Password changed.');
                notesRedirect($next, 303);
            } catch (InvalidArgumentException $e) {
                http_response_code(400);
                $error = $e->getMessage();
            }
        }
    }
}

notesRenderHeader($step === 'login' ? 'Sign in' : 'Choose a new password', 'login', [], ['show_nav' => false, 'body_class' => 'note-login-page']);
?>
<div class="note-login">
  <div class="note-card note-login__card">
    <div class="note-card__body">
      <p class="note-login__brand"><span class="note-brand__mark" aria-hidden="true">◆</span> Sanctum Notes</p>
<?php if ($step === 'login'): ?>
      <h1 class="h5 mb-3">Sign in</h1>
      <?php if (isset($_GET['signed_out']) && $error === null): ?>
        <div class="alert alert-success note-alert" role="status">You have been signed out.</div>
      <?php endif; ?>
      <?php if ($error !== null): ?>
        <div class="alert alert-danger note-alert" role="alert" id="login-error"><?= notesE($error) ?></div>
      <?php endif; ?>
      <form method="post" action="/admin/login.php" novalidate>
        <?= notesCsrfField() ?>
        <input type="hidden" name="next" value="<?= notesE($next) ?>">
        <div class="mb-3">
          <label class="form-label" for="username">Username or email</label>
          <input class="form-control" id="username" name="username" type="text" autocomplete="username" required autofocus
                 value="<?= notesE($login) ?>"<?= $error !== null ? ' aria-describedby="login-error"' : '' ?>>
        </div>
        <div class="mb-3">
          <label class="form-label" for="password">Password</label>
          <input class="form-control" id="password" name="password" type="password" autocomplete="current-password" required>
        </div>
        <button type="submit" class="btn btn-primary w-100">Sign in</button>
      </form>
<?php else: ?>
      <h1 class="h5 mb-2">Choose a new password</h1>
      <p class="note-muted">Signed in as <?= notesE($current['username']) ?>. Your administrator asked you to set a new password before continuing.</p>
      <?php if ($error !== null): ?>
        <div class="alert alert-danger note-alert" role="alert" id="password-error"><?= notesE($error) ?></div>
      <?php endif; ?>
      <form method="post" action="/admin/login.php?step=change-password" novalidate>
        <?= notesCsrfField() ?>
        <input type="hidden" name="next" value="<?= notesE($next) ?>">
        <input type="text" name="username" value="<?= notesE($current['username']) ?>" autocomplete="username" hidden>
        <div class="mb-3">
          <label class="form-label" for="new_password">New password</label>
          <input class="form-control" id="new_password" name="new_password" type="password" autocomplete="new-password" minlength="8" required autofocus
                 aria-describedby="new_password_help<?= $error !== null ? ' password-error' : '' ?>">
          <div class="form-text" id="new_password_help">At least 8 characters.</div>
        </div>
        <div class="mb-3">
          <label class="form-label" for="confirm_password">Confirm new password</label>
          <input class="form-control" id="confirm_password" name="confirm_password" type="password" autocomplete="new-password" minlength="8" required>
        </div>
        <button type="submit" class="btn btn-primary w-100">Save password</button>
      </form>
      <form method="post" action="/admin/logout.php" class="mt-3 text-center">
        <?= notesCsrfField() ?>
        <button type="submit" class="btn btn-link btn-sm">Sign out</button>
      </form>
<?php endif; ?>
    </div>
  </div>
</div>
<?php notesRenderFooter(['chrome' => false]);
