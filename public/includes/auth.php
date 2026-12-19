<?php
// Sanctum Notes - sessions, users, password auth, API keys.

require_once __DIR__ . '/database.php';

const NOTES_API_KEY_PATTERN = '/^nts_[0-9a-f]{48}$/';

/** Test hook: when set, sessions are plain arrays (no headers/cookies) and API responses throw instead of exit. */
function notesTestMode(): bool
{
    return !empty($GLOBALS['__notes_test_mode']);
}

function notesIsHttps(): bool
{
    $https = strtolower((string)($_SERVER['HTTPS'] ?? ''));
    if ($https !== '' && $https !== 'off') {
        return true;
    }
    return strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function notesStartSession(): void
{
    if (notesTestMode()) {
        if (!isset($_SESSION) || !is_array($_SESSION)) {
            $_SESSION = [];
        }
        return;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_cache_limiter('');
    session_name(NOTES_SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => notesIsHttps(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_start();
}

// ---------------------------------------------------------------- users

/** Strip secrets and normalise types. Never exposes password_hash. */
function notesSanitizeUserRow(array $row): array
{
    return [
        'id' => (int)$row['id'],
        'username' => (string)$row['username'],
        'email' => (string)$row['email'],
        'display_name' => (string)$row['display_name'],
        'role' => (string)$row['role'],
        'account_type' => (string)$row['account_type'],
        'status' => (string)$row['status'],
        'is_active' => $row['status'] === 'active',
        'timezone' => (string)$row['timezone'],
        'skin_slug' => $row['skin_slug'] ?? null,
        'must_change_password' => (bool)$row['must_change_password'],
        'created_at' => (string)$row['created_at'],
        'updated_at' => (string)$row['updated_at'],
    ];
}

/** Raw row (includes password_hash) - internal use only. */
function notesFetchUserRow(string $where, array $params, ?PDO $db): ?array
{
    $db = $db ?? notesGetDb();
    $stmt = $db->prepare("SELECT * FROM users WHERE $where LIMIT 1");
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function notesGetUserById(int $id, ?PDO $db = null): ?array
{
    $row = notesFetchUserRow('id = :v', [':v' => $id], $db);
    return $row === null ? null : notesSanitizeUserRow($row);
}

/** @return list<array<string,mixed>> */
function notesListUsers(array $filters = [], ?PDO $db = null): array
{
    $db = $db ?? notesGetDb();
    $where = [];
    $params = [];
    if (empty($filters['include_disabled'])) {
        $where[] = "status = 'active'";
    }
    if (!empty($filters['account_type'])) {
        $where[] = 'account_type = :at';
        $params[':at'] = (string)$filters['account_type'];
    }
    $stmt = $db->prepare('SELECT * FROM users' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id ASC');
    $stmt->execute($params);
    return array_map('notesSanitizeUserRow', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

function notesValidateSkinSlug(?string $slug): bool
{
    return $slug === null || preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $slug) === 1;
}

function notesIsValidTimezone(string $tz): bool
{
    return in_array($tz, DateTimeZone::listIdentifiers(), true);
}

/**
 * Create a user. New agents get a global default `inbox_capture` agent_policies row.
 * Agents may omit the password (a random unusable one is set).
 *
 * @throws InvalidArgumentException on validation failure or duplicate username/email
 */
function notesCreateUser(array $data, ?PDO $db = null): array
{
    $db = $db ?? notesGetDb();
    $username = trim((string)($data['username'] ?? ''));
    $email = trim((string)($data['email'] ?? ''));
    $display = trim((string)($data['display_name'] ?? ''));
    $role = (string)($data['role'] ?? 'member');
    $type = (string)($data['account_type'] ?? 'human');
    $tz = (string)($data['timezone'] ?? 'UTC');
    $skin = isset($data['skin_slug']) && $data['skin_slug'] !== '' ? (string)$data['skin_slug'] : null;
    $password = isset($data['password']) ? (string)$data['password'] : '';

    if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{1,63}$/', $username) !== 1) {
        throw new InvalidArgumentException('Invalid username (2-64 chars: letters, digits, _ . -).');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Invalid email.');
    }
    if (!in_array($role, ['admin', 'member'], true)) {
        throw new InvalidArgumentException('Invalid role.');
    }
    if (!in_array($type, ['human', 'agent'], true)) {
        throw new InvalidArgumentException('Invalid account_type.');
    }
    if ($type === 'agent' && $role === 'admin') {
        throw new InvalidArgumentException('Agent accounts cannot be admins.');
    }
    if (!notesIsValidTimezone($tz)) {
        throw new InvalidArgumentException('Invalid timezone.');
    }
    if (!notesValidateSkinSlug($skin)) {
        throw new InvalidArgumentException('Invalid skin_slug.');
    }
    if ($password === '' && $type === 'agent') {
        $password = bin2hex(random_bytes(24));
    }
    if (strlen($password) < 8) {
        throw new InvalidArgumentException('Password must be at least 8 characters.');
    }
    if (notesFetchUserRow('lower(username) = lower(:u) OR lower(email) = lower(:e)', [':u' => $username, ':e' => $email], $db) !== null) {
        throw new InvalidArgumentException('Username or email already exists.');
    }

    $now = notesUtcNow();
    $started = !$db->inTransaction();
    if ($started) {
        $db->beginTransaction();
    }
    try {
        $db->prepare(
            "INSERT INTO users (username, email, display_name, password_hash, role, account_type, status, must_change_password, timezone, skin_slug, created_at, updated_at)
             VALUES (:u, :e, :d, :h, :r, :a, 'active', :m, :tz, :s, :t, :t)"
        )->execute([
            ':u' => $username, ':e' => $email, ':d' => $display !== '' ? $display : $username,
            ':h' => password_hash($password, PASSWORD_DEFAULT),
            ':r' => $role, ':a' => $type, ':tz' => $tz, ':s' => $skin,
            ':m' => empty($data['must_change_password']) ? 0 : 1, ':t' => $now,
        ]);
        $uid = (int)$db->lastInsertId();
        if ($type === 'agent') {
            $db->prepare(
                "INSERT OR IGNORE INTO agent_policies (agent_user_id, notebook_id, level, created_at, updated_at)
                 VALUES (:id, NULL, 'inbox_capture', :t, :t)"
            )->execute([':id' => $uid, ':t' => $now]);
        }
        if ($started) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($started) {
            $db->rollBack();
        }
        throw $e;
    }
    return notesGetUserById($uid, $db);
}

/**
 * Update allowed fields: email, display_name, password, role, timezone, skin_slug, status, must_change_password.
 * Returns the updated user, or null when the user does not exist.
 *
 * @throws InvalidArgumentException on invalid values
 */
function notesUpdateUser(int $id, array $fields, ?PDO $db = null): ?array
{
    $db = $db ?? notesGetDb();
    $current = notesGetUserById($id, $db);
    if ($current === null) {
        return null;
    }
    $sets = [];
    $params = [':id' => $id];
    if (array_key_exists('email', $fields)) {
        $email = trim((string)$fields['email']);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Invalid email.');
        }
        if (notesFetchUserRow('lower(email) = lower(:e) AND id != :id', [':e' => $email, ':id' => $id], $db) !== null) {
            throw new InvalidArgumentException('Username or email already exists.');
        }
        $sets[] = 'email = :email';
        $params[':email'] = $email;
    }
    if (array_key_exists('display_name', $fields)) {
        $dn = trim((string)$fields['display_name']);
        if ($dn === '' || mb_strlen($dn) > 100) {
            throw new InvalidArgumentException('Invalid display_name.');
        }
        $sets[] = 'display_name = :dn';
        $params[':dn'] = $dn;
    }
    if (array_key_exists('password', $fields)) {
        $pw = (string)$fields['password'];
        if (strlen($pw) < 8) {
            throw new InvalidArgumentException('Password must be at least 8 characters.');
        }
        $sets[] = 'password_hash = :ph';
        $params[':ph'] = password_hash($pw, PASSWORD_DEFAULT);
    }
    if (array_key_exists('role', $fields)) {
        if (!in_array($fields['role'], ['admin', 'member'], true)) {
            throw new InvalidArgumentException('Invalid role.');
        }
        if ($fields['role'] === 'admin' && $current['account_type'] === 'agent') {
            throw new InvalidArgumentException('Agent accounts cannot be admins.');
        }
        $sets[] = 'role = :role';
        $params[':role'] = $fields['role'];
    }
    if (array_key_exists('timezone', $fields)) {
        if (!is_string($fields['timezone']) || !notesIsValidTimezone($fields['timezone'])) {
            throw new InvalidArgumentException('Invalid timezone.');
        }
        $sets[] = 'timezone = :tz';
        $params[':tz'] = $fields['timezone'];
    }
    if (array_key_exists('skin_slug', $fields)) {
        $skin = $fields['skin_slug'] === null || $fields['skin_slug'] === '' ? null : $fields['skin_slug'];
        if ($skin !== null && (!is_string($skin) || !notesValidateSkinSlug($skin))) {
            throw new InvalidArgumentException('Invalid skin_slug.');
        }
        $sets[] = 'skin_slug = :skin';
        $params[':skin'] = $skin;
    }
    if (array_key_exists('status', $fields)) {
        if (!in_array($fields['status'], ['active', 'disabled'], true)) {
            throw new InvalidArgumentException('Invalid status.');
        }
        $sets[] = 'status = :status';
        $params[':status'] = $fields['status'];
    }
    if (array_key_exists('must_change_password', $fields)) {
        $sets[] = 'must_change_password = :mcp';
        $params[':mcp'] = filter_var($fields['must_change_password'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
    }
    if ($sets) {
        $sets[] = 'updated_at = :now';
        $params[':now'] = notesUtcNow();
        $db->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = :id')->execute($params);
    }
    return notesGetUserById($id, $db);
}

// ------------------------------------------------------- password/session

/** Verify credentials by username or email. Returns the sanitized active user, or null. */
function notesVerifyPassword(string $login, string $password, ?PDO $db = null): ?array
{
    static $dummy = null;
    $dummy = $dummy ?? password_hash('notes-dummy-password', PASSWORD_DEFAULT);
    $row = notesFetchUserRow('lower(username) = lower(:v) OR lower(email) = lower(:v)', [':v' => $login], $db);
    // Always run one hash verification to keep timing uniform for unknown users.
    $ok = password_verify($password, $row['password_hash'] ?? $dummy);
    if ($row === null || !$ok || $row['status'] !== 'active') {
        return null;
    }
    return notesSanitizeUserRow($row);
}

/**
 * Verify credentials and start a session. Only active human accounts can log in.
 * Returns the sanitized user, or null on failure.
 */
function notesLogin(string $login, string $password, ?PDO $db = null): ?array
{
    $user = notesVerifyPassword($login, $password, $db);
    if ($user === null || $user['account_type'] !== 'human') {
        return null;
    }
    notesStartSession();
    if (!notesTestMode()) {
        session_regenerate_id(true);
    }
    $_SESSION['notes_user_id'] = $user['id'];
    unset($_SESSION['notes_csrf']);
    return $user;
}

function notesLogout(): void
{
    notesStartSession();
    $_SESSION = [];
    if (notesTestMode()) {
        return;
    }
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 3600, 'path' => $p['path'], 'domain' => $p['domain'],
            'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Lax',
        ]);
    }
    session_destroy();
}

function notesCurrentUser(?PDO $db = null): ?array
{
    notesStartSession();
    $id = $_SESSION['notes_user_id'] ?? null;
    if (!is_int($id)) {
        return null;
    }
    $user = notesGetUserById($id, $db);
    if ($user === null || !$user['is_active']) {
        unset($_SESSION['notes_user_id']);
        return null;
    }
    return $user;
}

/** Current session user; responds 401 auth.required when there is none. */
function notesRequireSession(?PDO $db = null): array
{
    require_once __DIR__ . '/api_auth.php';
    $user = notesCurrentUser($db);
    if ($user === null) {
        notesApiError('auth.required', 'Authentication required.', 401);
    }
    return $user;
}

// ------------------------------------------------------------- API keys

/**
 * Create a key. Returns metadata plus `api_key` (plaintext, shown only here).
 *
 * @param list<string> $scopes
 */
function notesCreateApiKey(int $userId, string $name, array $scopes = [], string $keyKind = 'standard', ?PDO $db = null): array
{
    $db = $db ?? notesGetDb();
    if (!in_array($keyKind, ['standard', 'companion_bridge'], true)) {
        throw new InvalidArgumentException('Invalid key kind.');
    }
    if (notesGetUserById($userId, $db) === null) {
        throw new InvalidArgumentException('User not found.');
    }
    $name = trim($name);
    if ($name === '') {
        throw new InvalidArgumentException('Key name is required.');
    }
    $scopes = array_values(array_unique(array_map('strval', $scopes)));
    $plain = 'nts_' . bin2hex(random_bytes(24));
    $now = notesUtcNow();
    $db->prepare(
        'INSERT INTO api_keys (user_id, name, key_prefix, key_hash, key_kind, scopes_json, created_at)
         VALUES (:u, :n, :p, :h, :k, :s, :t)'
    )->execute([
        ':u' => $userId, ':n' => $name, ':p' => substr($plain, 0, 12), ':h' => hash('sha256', $plain),
        ':k' => $keyKind, ':s' => json_encode($scopes), ':t' => $now,
    ]);
    return [
        'id' => (int)$db->lastInsertId(),
        'user_id' => $userId,
        'name' => $name,
        'key_prefix' => substr($plain, 0, 12),
        'key_kind' => $keyKind,
        'scopes' => $scopes,
        'created_at' => $now,
        'api_key' => $plain,
    ];
}

/**
 * Metadata only - never key_hash.
 *
 * @return list<array<string,mixed>>
 */
function notesListApiKeys(?int $userId = null, bool $includeCompanion = false, ?PDO $db = null): array
{
    $db = $db ?? notesGetDb();
    $where = [];
    $params = [];
    if ($userId !== null) {
        $where[] = 'user_id = :u';
        $params[':u'] = $userId;
    }
    if (!$includeCompanion) {
        $where[] = "key_kind = 'standard'";
    }
    $stmt = $db->prepare(
        'SELECT id, user_id, name, key_prefix, key_kind, scopes_json, revoked_at, last_used_at, created_at FROM api_keys'
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id ASC'
    );
    $stmt->execute($params);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $scopes = json_decode((string)$r['scopes_json'], true);
        $out[] = [
            'id' => (int)$r['id'],
            'user_id' => (int)$r['user_id'],
            'name' => $r['name'],
            'key_prefix' => $r['key_prefix'],
            'key_kind' => $r['key_kind'],
            'scopes' => is_array($scopes) ? $scopes : [],
            'revoked_at' => $r['revoked_at'],
            'last_used_at' => $r['last_used_at'],
            'created_at' => $r['created_at'],
        ];
    }
    return $out;
}

/** Revoke a key. Allowed for its owner or an active human admin. False if missing, already revoked, or not permitted. */
function notesRevokeApiKey(int $keyId, int $actorUserId, ?PDO $db = null): bool
{
    $db = $db ?? notesGetDb();
    $stmt = $db->prepare('SELECT user_id, revoked_at FROM api_keys WHERE id = :id');
    $stmt->execute([':id' => $keyId]);
    $key = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($key === false || $key['revoked_at'] !== null) {
        return false;
    }
    if ((int)$key['user_id'] !== $actorUserId) {
        $actor = notesGetUserById($actorUserId, $db);
        if ($actor === null || !$actor['is_active'] || $actor['role'] !== 'admin' || $actor['account_type'] !== 'human') {
            return false;
        }
    }
    $db->prepare('UPDATE api_keys SET revoked_at = :t WHERE id = :id AND revoked_at IS NULL')
        ->execute([':t' => notesUtcNow(), ':id' => $keyId]);
    return true;
}

/** Returns the sanitized user plus api_key_id / api_key_kind / api_key_scopes, or null if the key is not valid. */
function notesResolveApiKey(string $rawKey, ?PDO $db = null): ?array
{
    if (preg_match(NOTES_API_KEY_PATTERN, $rawKey) !== 1) {
        return null;
    }
    $db = $db ?? notesGetDb();
    $hash = hash('sha256', $rawKey);
    $stmt = $db->prepare('SELECT * FROM api_keys WHERE key_hash = :h');
    $stmt->execute([':h' => $hash]);
    $key = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($key === false || $key['revoked_at'] !== null) {
        return null;
    }
    $user = notesGetUserById((int)$key['user_id'], $db);
    if ($user === null || !$user['is_active']) {
        return null;
    }
    $db->prepare('UPDATE api_keys SET last_used_at = :t WHERE id = :id')
        ->execute([':t' => notesUtcNow(), ':id' => $key['id']]);
    $scopes = json_decode((string)$key['scopes_json'], true);
    $user['api_key_id'] = (int)$key['id'];
    $user['api_key_kind'] = (string)$key['key_kind'];
    $user['api_key_scopes'] = is_array($scopes) ? $scopes : [];
    return $user;
}

/**
 * Ensure the user has one live hidden `companion_bridge` key (isolated from standard key listings).
 * Only the SHA-256 is stored, so the plaintext `api_key` is present in the result only when the
 * key was just created; an existing key is returned as metadata without `api_key`.
 */
function notesEnsureHiddenCompanionKey(int $userId, ?PDO $db = null): array
{
    $db = $db ?? notesGetDb();
    foreach (notesListApiKeys($userId, true, $db) as $k) {
        if ($k['key_kind'] === 'companion_bridge' && $k['revoked_at'] === null) {
            return $k;
        }
    }
    return notesCreateApiKey($userId, NOTES_COMPANION_NAME . ' bridge', [], 'companion_bridge', $db);
}
