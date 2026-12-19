<?php
// Sanctum Notes - "Ask {companion}" pull bridge (separate SQLite DB). Modeled on Calendar's Ask Amy bridge.
//
// The browser (or a user companion token) enqueues messages; the companion agent (Athena / Archivist) polls
// /companion-bridge/api/v1/poll.php with the dedicated poll key, acks what it picked up and posts replies.
// This code never makes an outbound network call.
//
// Secrets: per-user hidden `companion_bridge` API keys live in api_keys (key_kind = 'companion_bridge', hidden from
// list-api-keys.php). api_keys stores only a SHA-256, so the plaintext is kept AES-256-GCM encrypted in the
// companion DB under a key derived from NOTES_COMPANION_POLL_KEY + a per-install secret; it is only ever returned
// by the poll-key-authenticated poll endpoint - never in HTML, session JSON or the user's key listing.

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/api_auth.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/notes.php';

const NOTES_COMPANION_MAX_BODY = 16384;          // bytes, user messages
const NOTES_COMPANION_MAX_REPLY = 65536;         // bytes, companion replies
const NOTES_COMPANION_MAX_SELECTION = 4000;      // chars of selection_text handed to the companion
const NOTES_COMPANION_MAX_TITLE = 200;
const NOTES_COMPANION_RATE_MAX = 30;             // user messages ...
const NOTES_COMPANION_RATE_WINDOW = 60;          // ... per this many seconds

// ------------------------------------------------------------ config

function notesCompanionDbPath(): string
{
    return notesEnv('NOTES_COMPANION_DB_PATH', NOTES_ROOT . '/db/companion_bridge_webchat.db');
}

/** Dynamic (env is re-read) so tests and per-process servers can flip it; the constant is the fallback. */
function notesCompanionEnabled(): bool
{
    return notesEnvBool('NOTES_COMPANION_ENABLED', NOTES_COMPANION_ENABLED);
}

/** Bare companion name: an explicit NOTES_COMPANION_NAME env wins, then app_settings.companion_name, else `Archivist`. */
function notesCompanionBridgeName(?PDO $db = null): string
{
    $env = getenv('NOTES_COMPANION_NAME');
    if ($env !== false && trim($env) !== '') {
        return notesCompanionName($env);
    }
    $stored = notesGetSetting('companion_name', null, $db);
    if ($stored !== null && trim($stored) !== '') {
        return notesCompanionName($stored);
    }
    return notesCompanionName();
}

/** Dedicated poll key: env NOTES_COMPANION_POLL_KEY, else app_settings.companion_poll_key. */
function notesCompanionPollKey(?PDO $db = null): ?string
{
    $env = getenv('NOTES_COMPANION_POLL_KEY');
    if ($env !== false && trim($env) !== '') {
        return trim($env);
    }
    $stored = notesGetSetting('companion_poll_key', null, $db);
    return $stored !== null && trim($stored) !== '' ? trim($stored) : null;
}

// ------------------------------------------------------------ companion DB

function notesCompanionEnsureSchema(PDO $db): void
{
    $db->exec(
        "CREATE TABLE IF NOT EXISTS companion_threads (
            id TEXT PRIMARY KEY,
            user_id INTEGER NOT NULL,
            title TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_companion_threads_user ON companion_threads(user_id, updated_at);
        CREATE TABLE IF NOT EXISTS companion_messages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            thread_id TEXT NOT NULL REFERENCES companion_threads(id) ON DELETE CASCADE,
            user_id INTEGER NOT NULL,
            direction TEXT NOT NULL CHECK (direction IN ('in','out')),
            body TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','acked','replied','delivered')),
            metadata_json TEXT DEFAULT NULL,
            in_reply_to_id INTEGER DEFAULT NULL,
            created_at TEXT NOT NULL,
            acked_at TEXT DEFAULT NULL,
            replied_at TEXT DEFAULT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_companion_msgs_thread ON companion_messages(thread_id, id);
        CREATE INDEX IF NOT EXISTS idx_companion_msgs_pending ON companion_messages(direction, status, id);
        CREATE TABLE IF NOT EXISTS companion_cursors (
            consumer TEXT NOT NULL,
            cursor_name TEXT NOT NULL,
            last_id INTEGER NOT NULL DEFAULT 0,
            updated_at TEXT NOT NULL,
            PRIMARY KEY (consumer, cursor_name)
        );
        CREATE TABLE IF NOT EXISTS companion_tokens (
            user_id INTEGER PRIMARY KEY,
            api_key_id INTEGER NOT NULL,
            token_ciphertext TEXT NOT NULL,
            created_at TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS companion_rate (
            bucket TEXT PRIMARY KEY,
            window_start INTEGER NOT NULL,
            hits INTEGER NOT NULL
        );"
    );
}

/** Open (and idempotently migrate) a companion bridge DB: WAL, FKs on, busy timeout. */
function notesCompanionOpenDb(string $path): PDO
{
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $db = new PDO('sqlite:' . $path);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec('PRAGMA journal_mode = WAL');
    $db->exec('PRAGMA foreign_keys = ON');
    notesCompanionEnsureSchema($db);
    return $db;
}

function notesCompanionDb(): PDO
{
    if (isset($GLOBALS['__notes_companion_db']) && $GLOBALS['__notes_companion_db'] instanceof PDO) {
        return $GLOBALS['__notes_companion_db'];
    }
    return $GLOBALS['__notes_companion_db'] = notesCompanionOpenDb(notesCompanionDbPath());
}

function notesCompanionResetDb(): void
{
    unset($GLOBALS['__notes_companion_db']);
}

// ------------------------------------------------------------ per-user hidden bridge key

function notesCompanionTokenSecret(?PDO $notesDb = null): string
{
    $secret = notesGetSetting('companion_bridge_secret', null, $notesDb);
    if ($secret === null || $secret === '') {
        $secret = bin2hex(random_bytes(32));
        notesSetSetting('companion_bridge_secret', $secret, $notesDb);
    }
    return hash('sha256', (string)notesCompanionPollKey($notesDb) . '|' . $secret, true);
}

function notesCompanionEncrypt(string $plain, string $key): string
{
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . (string)$ct);
}

function notesCompanionDecrypt(string $blob, string $key): ?string
{
    $raw = base64_decode($blob, true);
    if ($raw === false || strlen($raw) < 29) {
        return null;
    }
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $plain === false ? null : $plain;
}

/**
 * The user's hidden companion bridge key in plaintext (created or rotated on demand). Only for the
 * poll-key-authenticated poll endpoint; never put it in a page or a user-facing listing.
 */
function notesCompanionUserToken(int $userId, ?PDO $notesDb = null, ?PDO $cdb = null): string
{
    $notesDb = $notesDb ?? notesGetDb();
    $cdb = $cdb ?? notesCompanionDb();
    $secret = notesCompanionTokenSecret($notesDb);
    $stmt = $cdb->prepare('SELECT token_ciphertext FROM companion_tokens WHERE user_id = :u');
    $stmt->execute([':u' => $userId]);
    $blob = $stmt->fetchColumn();
    if (is_string($blob)) {
        $plain = notesCompanionDecrypt($blob, $secret);
        if ($plain !== null) {
            $live = $notesDb->prepare(
                "SELECT 1 FROM api_keys WHERE key_hash = :h AND user_id = :u AND key_kind = 'companion_bridge' AND revoked_at IS NULL"
            );
            $live->execute([':h' => hash('sha256', $plain), ':u' => $userId]);
            if ($live->fetchColumn() !== false) {
                return $plain;
            }
        }
    }
    // Missing, undecryptable (poll key rotated) or revoked: rotate.
    $notesDb->prepare("UPDATE api_keys SET revoked_at = :t WHERE user_id = :u AND key_kind = 'companion_bridge' AND revoked_at IS NULL")
        ->execute([':t' => notesUtcNow(), ':u' => $userId]);
    $key = notesCreateApiKey($userId, notesCompanionBridgeName($notesDb) . ' bridge', [], 'companion_bridge', $notesDb);
    $cdb->prepare(
        'INSERT INTO companion_tokens (user_id, api_key_id, token_ciphertext, created_at) VALUES (:u, :k, :c, :t)
         ON CONFLICT(user_id) DO UPDATE SET api_key_id = excluded.api_key_id, token_ciphertext = excluded.token_ciphertext, created_at = excluded.created_at'
    )->execute([':u' => $userId, ':k' => $key['id'], ':c' => notesCompanionEncrypt($key['api_key'], $secret), ':t' => notesUtcNow()]);
    return $key['api_key'];
}

// ------------------------------------------------------------ auth (fail closed)

function notesCompanionBearer(): ?string
{
    $h = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if ($h === '') {
        return null;
    }
    return preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $h, $m) === 1 ? $m[1] : '';
}

function notesCompanionRequireEnabled(): void
{
    if (!notesCompanionEnabled()) {
        notesApiError('companion.disabled', 'The companion is not enabled.', 503);
    }
}

/**
 * Human session (CSRF on writes) or that human's own `companion_bridge` Bearer token.
 * A Bearer header that is present but invalid never falls back to the session. Standard keys are refused.
 *
 * @return array<string,mixed> user + auth_method
 */
function notesCompanionRequireUser(bool $write, ?PDO $notesDb = null): array
{
    notesCompanionRequireEnabled();
    $bearer = notesCompanionBearer();
    if ($bearer !== null) {
        $user = notesResolveApiKey($bearer, $notesDb);
        if ($user === null) {
            notesApiError('auth.invalid_api_key', 'Invalid or revoked token.', 401);
        }
        if (($user['api_key_kind'] ?? '') !== 'companion_bridge' || ($user['account_type'] ?? '') !== 'human') {
            notesApiError('auth.forbidden', 'A companion bridge token for a human account is required.', 403);
        }
        $user['auth_method'] = 'companion_token';
        return $user;
    }
    $user = notesCurrentUser($notesDb);
    if ($user === null) {
        notesApiError('auth.required', 'Authentication required.', 401);
    }
    notesRequireHuman($user);
    if ($write) {
        notesRequireCsrf();
    }
    $user['auth_method'] = 'session';
    return $user;
}

/**
 * The companion agent: the dedicated poll key, or an agent account's own `companion_bridge` key.
 *
 * @return array{kind:string,consumer:string}
 */
function notesCompanionRequirePoller(?PDO $notesDb = null): array
{
    notesCompanionRequireEnabled();
    $bearer = notesCompanionBearer();
    if ($bearer === null || $bearer === '') {
        notesApiError('auth.required', 'Bearer poll key required.', 401);
    }
    $poll = notesCompanionPollKey($notesDb);
    if ($poll !== null && hash_equals($poll, $bearer)) {
        return ['kind' => 'poll_key', 'consumer' => 'poll_key'];
    }
    $agent = notesResolveApiKey($bearer, $notesDb);
    if ($agent === null) {
        notesApiError('auth.invalid_api_key', 'Invalid poll key.', 401);
    }
    if (($agent['api_key_kind'] ?? '') !== 'companion_bridge' || ($agent['account_type'] ?? '') !== 'agent') {
        notesApiError('auth.forbidden', 'Only the companion agent may poll.', 403);
    }
    return ['kind' => 'agent_key', 'consumer' => 'agent:' . (int)$agent['id']];
}

// ------------------------------------------------------------ rate limit

function notesCompanionRateLimit(string $bucket, int $max, int $windowSeconds, PDO $cdb, ?int $now = null): void
{
    $now = $now ?? time();
    $cdb->exec('BEGIN IMMEDIATE');
    try {
        $stmt = $cdb->prepare('SELECT window_start, hits FROM companion_rate WHERE bucket = :b');
        $stmt->execute([':b' => $bucket]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false || $now - (int)$row['window_start'] >= $windowSeconds) {
            $cdb->prepare('INSERT OR REPLACE INTO companion_rate (bucket, window_start, hits) VALUES (:b, :w, 1)')
                ->execute([':b' => $bucket, ':w' => $now]);
            $cdb->exec('COMMIT');
            return;
        }
        if ((int)$row['hits'] >= $max) {
            $cdb->exec('COMMIT');
            throw new NotesDomainException('companion.rate_limited', 'Too many messages. Please slow down.', 429);
        }
        $cdb->prepare('UPDATE companion_rate SET hits = hits + 1 WHERE bucket = :b')->execute([':b' => $bucket]);
        $cdb->exec('COMMIT');
    } catch (NotesDomainException $e) {
        throw $e;
    } catch (Throwable $e) {
        $cdb->exec('ROLLBACK');
        throw $e;
    }
}

// ------------------------------------------------------------ context handoff

/**
 * Whitelist the open-note context. `note_id` is kept only when the user may read that note (the title then comes
 * from the DB, not the client); `selection_text` is capped. Everything is stored in metadata_json.
 *
 * @param array<string,mixed> $ctx
 * @return array{note_id:?int,note_title:?string,note_version:?int,selection_text:?string,page:?string}
 */
function notesCompanionNormalizeContext(array $ctx, array $user, ?PDO $notesDb = null): array
{
    $out = ['note_id' => null, 'note_title' => null, 'note_version' => null, 'selection_text' => null,
        'page' => in_array($ctx['page'] ?? null, NOTES_CONTEXT_PAGES, true) ? $ctx['page'] : null];
    $id = $ctx['note_id'] ?? null;
    if ((is_int($id) && $id > 0) || (is_string($id) && preg_match('/^[1-9]\d{0,11}$/', $id) === 1)) {
        try {
            $note = notesRequireNoteAccess($user, (int)$id, $notesDb);
            $out['note_id'] = (int)$note['id'];
            $out['note_title'] = mb_substr((string)$note['title'], 0, NOTES_COMPANION_MAX_TITLE);
            $out['note_version'] = (int)$note['version'];
        } catch (NotesNotFoundException) {
            // Unknown or someone else's note: silently dropped, existence is never revealed.
        }
    }
    $sel = $ctx['selection_text'] ?? null;
    if (is_string($sel) && trim($sel) !== '') {
        $out['selection_text'] = mb_substr($sel, 0, NOTES_COMPANION_MAX_SELECTION);
    }
    return $out;
}

// ------------------------------------------------------------ threads + messages

function notesCompanionThreadOwnedBy(string $threadId, int $userId, PDO $cdb): bool
{
    $stmt = $cdb->prepare('SELECT 1 FROM companion_threads WHERE id = :t AND user_id = :u');
    $stmt->execute([':t' => $threadId, ':u' => $userId]);
    return $stmt->fetchColumn() !== false;
}

/** @return array<string,mixed> */
function notesCompanionCreateThread(int $userId, string $title = '', ?PDO $cdb = null): array
{
    $cdb = $cdb ?? notesCompanionDb();
    $now = notesUtcNow();
    $id = bin2hex(random_bytes(16));
    $title = mb_substr(trim($title), 0, NOTES_COMPANION_MAX_TITLE);
    $cdb->prepare('INSERT INTO companion_threads (id, user_id, title, created_at, updated_at) VALUES (:i, :u, :ti, :n, :n)')
        ->execute([':i' => $id, ':u' => $userId, ':ti' => $title, ':n' => $now]);
    return ['id' => $id, 'title' => $title, 'created_at' => $now, 'updated_at' => $now];
}

/** The user's own threads, most recently active first. @return list<array<string,mixed>> */
function notesCompanionListThreads(int $userId, ?PDO $cdb = null): array
{
    $cdb = $cdb ?? notesCompanionDb();
    $stmt = $cdb->prepare(
        'SELECT t.id, t.title, t.created_at, t.updated_at,
                (SELECT COUNT(*) FROM companion_messages m WHERE m.thread_id = t.id) AS message_count
         FROM companion_threads t WHERE t.user_id = :u ORDER BY t.updated_at DESC, t.rowid DESC'
    );
    $stmt->execute([':u' => $userId]);
    return array_map(static fn(array $r): array => [
        'id' => (string)$r['id'], 'title' => (string)$r['title'], 'message_count' => (int)$r['message_count'],
        'created_at' => (string)$r['created_at'], 'updated_at' => (string)$r['updated_at'],
    ], $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/** Browser-safe projection: only a context chip (note id + title) - never selection text or keys. */
function notesCompanionFormatMessage(array $r): array
{
    $meta = $r['metadata_json'] !== null ? json_decode((string)$r['metadata_json'], true) : null;
    $ctx = is_array($meta) && is_array($meta['context'] ?? null) ? $meta['context'] : null;
    return [
        'id' => (int)$r['id'],
        'thread_id' => (string)$r['thread_id'],
        'direction' => (string)$r['direction'],
        'body' => (string)$r['body'],
        'status' => (string)$r['status'],
        'in_reply_to_id' => $r['in_reply_to_id'] !== null ? (int)$r['in_reply_to_id'] : null,
        'note' => $ctx !== null && ($ctx['note_id'] ?? null) !== null
            ? ['id' => (int)$ctx['note_id'], 'title' => (string)($ctx['note_title'] ?? '')] : null,
        'has_selection' => $ctx !== null && ($ctx['selection_text'] ?? null) !== null,
        'created_at' => (string)$r['created_at'],
    ];
}

function notesCompanionValidateBody(mixed $body, int $maxBytes, string $label): string
{
    if (!is_string($body) || trim($body) === '') {
        throw new NotesValidationException($label . ' body is required.', 'companion.body_required');
    }
    $body = trim($body);
    if (strlen($body) > $maxBytes) {
        throw new NotesDomainException('companion.message_too_long', $label . ' is too long (max ' . intdiv($maxBytes, 1024) . ' KB).', 413);
    }
    return $body;
}

/**
 * Queue a user message for the companion. Without $threadId the user's latest thread is reused (or created).
 *
 * @param array<string,mixed> $context
 * @return array{thread_id:string,message:array<string,mixed>}
 */
function notesCompanionSendMessage(array $user, mixed $body, array $context = [], ?string $threadId = null, ?PDO $notesDb = null, ?PDO $cdb = null): array
{
    $cdb = $cdb ?? notesCompanionDb();
    $body = notesCompanionValidateBody($body, NOTES_COMPANION_MAX_BODY, 'Message');
    $userId = (int)$user['id'];
    if ($threadId !== null && $threadId !== '') {
        if (!notesCompanionThreadOwnedBy($threadId, $userId, $cdb)) {
            throw new NotesNotFoundException('companion.thread_not_found', 'Thread not found.');
        }
    } else {
        $threads = notesCompanionListThreads($userId, $cdb);
        $threadId = $threads !== [] ? $threads[0]['id'] : notesCompanionCreateThread($userId, '', $cdb)['id'];
    }
    notesCompanionRateLimit('send:' . $userId, NOTES_COMPANION_RATE_MAX, NOTES_COMPANION_RATE_WINDOW, $cdb);
    $meta = ['context' => notesCompanionNormalizeContext($context, $user, $notesDb)];
    $now = notesUtcNow();
    $cdb->prepare(
        "INSERT INTO companion_messages (thread_id, user_id, direction, body, status, metadata_json, created_at)
         VALUES (:t, :u, 'in', :b, 'pending', :m, :n)"
    )->execute([':t' => $threadId, ':u' => $userId, ':b' => $body, ':m' => json_encode($meta, JSON_UNESCAPED_UNICODE), ':n' => $now]);
    $id = (int)$cdb->lastInsertId();
    $cdb->prepare('UPDATE companion_threads SET updated_at = :n WHERE id = :t')->execute([':n' => $now, ':t' => $threadId]);
    $row = $cdb->query('SELECT * FROM companion_messages WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
    return ['thread_id' => $threadId, 'message' => notesCompanionFormatMessage($row)];
}

/**
 * Messages of one of the user's own threads, oldest first. Someone else's thread is a 404 (no existence leak).
 *
 * @return list<array<string,mixed>>
 */
function notesCompanionListMessages(int $userId, string $threadId, int $afterId = 0, int $limit = 100, ?PDO $cdb = null): array
{
    $cdb = $cdb ?? notesCompanionDb();
    if (!notesCompanionThreadOwnedBy($threadId, $userId, $cdb)) {
        throw new NotesNotFoundException('companion.thread_not_found', 'Thread not found.');
    }
    $stmt = $cdb->prepare('SELECT * FROM companion_messages WHERE thread_id = :t AND id > :a ORDER BY id ASC LIMIT :l');
    $stmt->bindValue(':t', $threadId);
    $stmt->bindValue(':a', max(0, $afterId), PDO::PARAM_INT);
    $stmt->bindValue(':l', max(1, min(500, $limit)), PDO::PARAM_INT);
    $stmt->execute();
    return array_map('notesCompanionFormatMessage', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

// ------------------------------------------------------------ companion (agent) side

function notesCompanionSetCursor(PDO $cdb, string $consumer, string $name, int $lastId): void
{
    $cdb->prepare(
        'INSERT INTO companion_cursors (consumer, cursor_name, last_id, updated_at) VALUES (:c, :n, :l, :t)
         ON CONFLICT(consumer, cursor_name) DO UPDATE SET last_id = MAX(last_id, excluded.last_id), updated_at = excluded.updated_at'
    )->execute([':c' => $consumer, ':n' => $name, ':l' => $lastId, ':t' => notesUtcNow()]);
}

function notesCompanionGetCursor(PDO $cdb, string $consumer, string $name): int
{
    $stmt = $cdb->prepare('SELECT last_id FROM companion_cursors WHERE consumer = :c AND cursor_name = :n');
    $stmt->execute([':c' => $consumer, ':n' => $name]);
    return (int)$stmt->fetchColumn();
}

/**
 * Un-acked inbound messages with id > $sinceId, oldest first (at-least-once: they repeat until acked).
 * Each item carries the full note context and the user's hidden bridge key - poller-authenticated callers only.
 *
 * @return array{messages:list<array<string,mixed>>,next_since_id:int}
 */
function notesCompanionPoll(int $sinceId = 0, int $limit = 20, string $consumer = 'poll_key', ?PDO $notesDb = null, ?PDO $cdb = null): array
{
    $cdb = $cdb ?? notesCompanionDb();
    $stmt = $cdb->prepare("SELECT * FROM companion_messages WHERE direction = 'in' AND status = 'pending' AND id > :s ORDER BY id ASC LIMIT :l");
    $stmt->bindValue(':s', max(0, $sinceId), PDO::PARAM_INT);
    $stmt->bindValue(':l', max(1, min(100, $limit)), PDO::PARAM_INT);
    $stmt->execute();
    $out = [];
    $next = max(0, $sinceId);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $next = max($next, (int)$r['id']);
        $user = notesGetUserById((int)$r['user_id'], $notesDb);
        if ($user === null || !$user['is_active']) {
            continue;
        }
        $meta = $r['metadata_json'] !== null ? json_decode((string)$r['metadata_json'], true) : null;
        $out[] = [
            'message_id' => (int)$r['id'],
            'thread_id' => (string)$r['thread_id'],
            'user_id' => (int)$r['user_id'],
            'username' => (string)$user['username'],
            'timezone' => (string)($user['timezone'] ?? 'UTC'),
            'body' => (string)$r['body'],
            'context' => is_array($meta) && is_array($meta['context'] ?? null) ? $meta['context'] : null,
            'created_at' => (string)$r['created_at'],
            'api_key' => notesCompanionUserToken((int)$r['user_id'], $notesDb, $cdb),
        ];
    }
    notesCompanionSetCursor($cdb, $consumer, 'polled', $next);
    return ['messages' => $out, 'next_since_id' => $next];
}

/**
 * Mark polled inbound messages as acked (they stop being redelivered). Returns how many changed.
 *
 * @param list<mixed> $ids
 */
function notesCompanionAck(array $ids, string $consumer = 'poll_key', ?PDO $cdb = null): int
{
    $cdb = $cdb ?? notesCompanionDb();
    $clean = array_values(array_unique(array_filter(
        array_map(static fn($v): int => is_int($v) || (is_string($v) && ctype_digit($v)) ? (int)$v : 0, $ids),
        static fn(int $v): bool => $v > 0
    )));
    if ($clean === [] || count($clean) > 500) {
        throw new NotesValidationException('ids must be 1-500 positive message ids.', 'companion.invalid_ids');
    }
    $now = notesUtcNow();
    $upd = $cdb->prepare("UPDATE companion_messages SET status = 'acked', acked_at = :n WHERE id = :i AND direction = 'in' AND status = 'pending'");
    $count = 0;
    $top = 0;
    foreach ($clean as $id) {
        $upd->execute([':n' => $now, ':i' => $id]);
        if ($upd->rowCount() > 0) {
            $count++;
            $top = max($top, $id);
        }
    }
    notesCompanionSetCursor($cdb, $consumer, 'acked', $top);
    return $count;
}

/**
 * Post the companion's reply into a thread (any thread - the poller is trusted) and mark the inbound message replied.
 * Without $inReplyToId the oldest still-open inbound message of the thread is answered.
 *
 * @param array<string,mixed> $metadata
 * @return array<string,mixed> browser-safe message
 */
function notesCompanionReply(string $threadId, mixed $body, ?int $inReplyToId = null, array $metadata = [], ?PDO $cdb = null): array
{
    $cdb = $cdb ?? notesCompanionDb();
    $body = notesCompanionValidateBody($body, NOTES_COMPANION_MAX_REPLY, 'Reply');
    $stmt = $cdb->prepare('SELECT user_id FROM companion_threads WHERE id = :t');
    $stmt->execute([':t' => $threadId]);
    $userId = $stmt->fetchColumn();
    if ($userId === false) {
        throw new NotesNotFoundException('companion.thread_not_found', 'Thread not found.');
    }
    if ($inReplyToId === null) {
        $q = $cdb->prepare("SELECT id FROM companion_messages WHERE thread_id = :t AND direction = 'in' AND status IN ('pending','acked') ORDER BY id ASC LIMIT 1");
        $q->execute([':t' => $threadId]);
        $found = $q->fetchColumn();
        $inReplyToId = $found === false ? null : (int)$found;
    } else {
        $q = $cdb->prepare("SELECT 1 FROM companion_messages WHERE id = :i AND thread_id = :t AND direction = 'in'");
        $q->execute([':i' => $inReplyToId, ':t' => $threadId]);
        if ($q->fetchColumn() === false) {
            throw new NotesNotFoundException('companion.message_not_found', 'Inbound message not found in this thread.');
        }
    }
    $now = notesUtcNow();
    $cdb->exec('BEGIN IMMEDIATE');
    try {
        $cdb->prepare(
            "INSERT INTO companion_messages (thread_id, user_id, direction, body, status, metadata_json, in_reply_to_id, created_at)
             VALUES (:t, :u, 'out', :b, 'delivered', :m, :r, :n)"
        )->execute([
            ':t' => $threadId, ':u' => (int)$userId, ':b' => $body,
            ':m' => $metadata === [] ? null : json_encode($metadata, JSON_UNESCAPED_UNICODE), ':r' => $inReplyToId, ':n' => $now,
        ]);
        $id = (int)$cdb->lastInsertId();
        if ($inReplyToId !== null) {
            $cdb->prepare("UPDATE companion_messages SET status = 'replied', replied_at = :n, acked_at = COALESCE(acked_at, :n) WHERE id = :i")
                ->execute([':n' => $now, ':i' => $inReplyToId]);
        }
        $cdb->prepare('UPDATE companion_threads SET updated_at = :n WHERE id = :t')->execute([':n' => $now, ':t' => $threadId]);
        $cdb->exec('COMMIT');
    } catch (Throwable $e) {
        $cdb->exec('ROLLBACK');
        throw $e;
    }
    return notesCompanionFormatMessage($cdb->query('SELECT * FROM companion_messages WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC));
}

// ------------------------------------------------------------ endpoint handlers (thin files call these)

function notesCompanionApiHealth(): void
{
    notesRequireMethod('GET');
    $ok = true;
    try {
        notesCompanionDb()->query('SELECT 1 FROM companion_threads LIMIT 1');
    } catch (Throwable) {
        $ok = false;
    }
    notesJsonResponse([
        'success' => $ok, 'status' => $ok ? 'ok' : 'error', 'app' => 'sanctum-notes-companion-bridge',
        'enabled' => notesCompanionEnabled(), 'db_ok' => $ok, 'time_utc' => notesUtcNow(),
    ], $ok ? 200 : 503);
}

function notesCompanionApiThreads(): void
{
    notesRequireMethod('GET', 'POST');
    $write = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
    $user = notesCompanionRequireUser($write);
    if ($write) {
        $in = notesRequestInput();
        notesApiSuccess(['thread' => notesCompanionCreateThread((int)$user['id'], (string)($in['title'] ?? ''))], [], 201);
    }
    notesApiSuccess(['threads' => notesCompanionListThreads((int)$user['id'])]);
}

function notesCompanionApiMessages(): void
{
    notesRequireMethod('GET', 'POST');
    $write = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
    $user = notesCompanionRequireUser($write);
    if ($write) {
        $in = notesRequestInput();
        $ctx = $in['context'] ?? [];
        $thread = isset($in['thread_id']) && is_string($in['thread_id']) ? $in['thread_id'] : null;
        notesApiSuccess(notesCompanionSendMessage($user, $in['body'] ?? $in['message'] ?? null, is_array($ctx) ? $ctx : [], $thread), [], 201);
    }
    $thread = (string)($_GET['thread_id'] ?? '');
    if ($thread === '') {
        notesApiError('companion.thread_required', 'thread_id is required.', 400);
    }
    $messages = notesCompanionListMessages((int)$user['id'], $thread, (int)($_GET['after_id'] ?? 0), (int)($_GET['limit'] ?? 100));
    notesApiSuccess(['thread_id' => $thread, 'messages' => $messages]);
}

function notesCompanionApiPoll(): void
{
    notesRequireMethod('GET');
    $poller = notesCompanionRequirePoller();
    $limit = (int)($_GET['limit'] ?? 20);
    notesApiSuccess(notesCompanionPoll((int)($_GET['since_id'] ?? 0), $limit > 0 ? $limit : 20, $poller['consumer']));
}

function notesCompanionApiAck(): void
{
    notesRequireMethod('POST');
    $poller = notesCompanionRequirePoller();
    $in = notesRequestInput();
    $ids = $in['ids'] ?? $in['message_ids'] ?? null;
    notesApiSuccess(['acked' => notesCompanionAck(is_array($ids) ? $ids : [], $poller['consumer'])]);
}

function notesCompanionApiReply(): void
{
    notesRequireMethod('POST');
    notesCompanionRequirePoller();
    $in = notesRequestInput();
    $thread = isset($in['thread_id']) && is_string($in['thread_id']) ? $in['thread_id'] : '';
    $replyTo = $in['in_reply_to_id'] ?? null;
    $meta = $in['metadata'] ?? [];
    notesApiSuccess(['message' => notesCompanionReply(
        $thread,
        $in['body'] ?? null,
        is_int($replyTo) || (is_string($replyTo) && ctype_digit($replyTo)) ? (int)$replyTo : null,
        is_array($meta) ? $meta : []
    )], [], 201);
}
