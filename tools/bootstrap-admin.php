<?php
// Sanctum Notes - idempotent initial admin bootstrap (CLI only).
// Usage: php tools/bootstrap-admin.php --username=U --email=E --password=P | --pass-file=/path
// Env fallbacks: NOTES_ADMIN_USERNAME, NOTES_ADMIN_EMAIL, NOTES_ADMIN_PASSWORD

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../public/includes/database.php';

$opts = getopt('', ['username:', 'email:', 'password:', 'pass-file:']);

$username = $opts['username'] ?? notesEnv('NOTES_ADMIN_USERNAME');
$email = $opts['email'] ?? notesEnv('NOTES_ADMIN_EMAIL');
$password = $opts['password'] ?? null;
if ($password === null && isset($opts['pass-file'])) {
    $content = is_file($opts['pass-file']) ? file_get_contents($opts['pass-file']) : false;
    if ($content === false) {
        fwrite(STDERR, "Cannot read pass file\n");
        exit(1);
    }
    $password = rtrim($content, "\r\n");
}
$password = $password ?? notesEnv('NOTES_ADMIN_PASSWORD');

if (!$username || !$email || !$password) {
    fwrite(STDERR, "Missing required credentials: --username, --email, --password (or env / --pass-file)\n");
    exit(1);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Invalid email\n");
    exit(1);
}

$db = notesGetDb();
$now = notesUtcNow();
$hash = password_hash($password, PASSWORD_DEFAULT);

$db->beginTransaction();
try {
    $stmt = $db->prepare('SELECT id FROM users WHERE username = :u OR email = :e ORDER BY (username = :u) DESC LIMIT 1');
    $stmt->execute([':u' => $username, ':e' => $email]);
    $uid = $stmt->fetchColumn();
    if ($uid === false) {
        $db->prepare(
            "INSERT INTO users (username, email, display_name, password_hash, role, account_type, status, created_at, updated_at)
             VALUES (:u, :e, :u, :h, 'admin', 'human', 'active', :t, :t)"
        )->execute([':u' => $username, ':e' => $email, ':h' => $hash, ':t' => $now]);
        $uid = (int)$db->lastInsertId();
        $action = 'created';
    } else {
        $uid = (int)$uid;
        $db->prepare(
            "UPDATE users SET username = :u, email = :e, password_hash = :h, role = 'admin', account_type = 'human',
             status = 'active', updated_at = :t WHERE id = :id"
        )->execute([':u' => $username, ':e' => $email, ':h' => $hash, ':t' => $now, ':id' => $uid]);
        $action = 'updated';
    }

    $notebooks = [
        ['slug' => 'personal', 'name' => 'Personal', 'is_default' => 1, 'is_daily' => 0, 'sort_order' => 0, 'color' => 'note-1'],
        ['slug' => 'daily-notes', 'name' => 'Daily Notes', 'is_default' => 0, 'is_daily' => 1, 'sort_order' => 1, 'color' => 'note-2'],
    ];
    foreach ($notebooks as $nb) {
        $col = $nb['is_default'] === 1 ? 'is_default' : 'is_daily';
        $chk = $db->prepare("SELECT COUNT(*) FROM notebooks WHERE owner_user_id = :id AND {$col} = 1");
        $chk->execute([':id' => $uid]);
        if ((int)$chk->fetchColumn() > 0) {
            continue;
        }
        $db->prepare(
            'INSERT OR IGNORE INTO notebooks (owner_user_id, slug, name, color_token, is_default, is_daily, sort_order, created_at, updated_at)
             VALUES (:id, :s, :n, :c, :d, :y, :o, :t, :t)'
        )->execute([
            ':id' => $uid, ':s' => $nb['slug'], ':n' => $nb['name'], ':c' => $nb['color'],
            ':d' => $nb['is_default'], ':y' => $nb['is_daily'], ':o' => $nb['sort_order'], ':t' => $now,
        ]);
    }

    $defaults = [
        'default_skin_slug' => 'hey',
        'share_accent' => '#0047ff',
        'companion_name' => 'Ask Archivist',
    ];
    foreach ($defaults as $k => $v) {
        $db->prepare('INSERT OR IGNORE INTO app_settings (key, value, updated_at) VALUES (:k, :v, :t)')
            ->execute([':k' => $k, ':v' => $v, ':t' => $now]);
    }
    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, 'Bootstrap failed: ' . $e->getMessage() . "\n");
    exit(1);
}

echo "Admin user {$action}: {$username} (id {$uid})\n";
exit(0);
