<?php
// Sanctum Notes - transactional outbox, webhook CRUD and signed (HMAC-SHA256) dispatcher.
//
// notesEmitOutboxEvent() has the exact 6-arg signature notes.php / daily.php call (inside the note write transaction).
// Delivery bookkeeping lives in `outbox_dispatch` (created lazily, idempotent) because 001_initial.sql only
// tracks consumer acks on `outbox_events`.

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/notebooks.php';
require_once __DIR__ . '/config.php';

const NOTES_OUTBOX_MAX_ATTEMPTS = 6;
const NOTES_OUTBOX_BACKOFF_BASE_SECONDS = 30;
const NOTES_OUTBOX_MAX_LIMIT = 200;

/** Settings-UI event names mapped to the names emitted by the proposal engine. */
const NOTES_WEBHOOK_EVENT_ALIASES = [
    'proposal.submitted' => ['inbox.proposal.created'],
    'proposal.accepted' => ['inbox.proposal.decided'],
    'proposal.dismissed' => ['inbox.proposal.decided'],
];

function notesOutboxEnsureSchema(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS outbox_dispatch (
            event_id INTEGER PRIMARY KEY REFERENCES outbox_events(id) ON DELETE CASCADE,
            status TEXT NOT NULL DEFAULT \'pending\' CHECK (status IN (\'pending\',\'delivered\',\'failed\',\'skipped\')),
            attempts INTEGER NOT NULL DEFAULT 0,
            next_attempt_at TEXT DEFAULT NULL,
            delivered_webhooks_json TEXT NOT NULL DEFAULT \'[]\',
            last_error TEXT DEFAULT NULL,
            updated_at TEXT NOT NULL
        )'
    );
}

function notesOutboxRequireAdmin(array $actor): void
{
    if (($actor['role'] ?? '') !== 'admin' || ($actor['account_type'] ?? '') !== 'human') {
        throw new NotesDomainException('auth.forbidden', 'Administrator access required.', 403);
    }
}

// ---------------------------------------------------------------------------------------------
// Emit / list / ack
// ---------------------------------------------------------------------------------------------

function notesEmitOutboxEvent(PDO $pdo, string $eventType, string $entityType, int $entityId, array $payload, ?int $actorId = null): int
{
    $pdo->prepare(
        'INSERT INTO outbox_events (event_type, entity_type, entity_id, payload_json, actor_user_id, created_at)
         VALUES (:et, :ent, :eid, :p, :a, :t)'
    )->execute([
        ':et' => $eventType, ':ent' => $entityType, ':eid' => $entityId,
        ':p' => json_encode($payload === [] ? new stdClass() : $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
        ':a' => $actorId, ':t' => notesUtcNow(),
    ]);
    return (int)$pdo->lastInsertId();
}

/** @param array<string,mixed> $r @return array<string,mixed> */
function notesShapeOutboxEvent(array $r): array
{
    $payload = json_decode((string)$r['payload_json'], true);
    if ($r['acked_at'] !== null) {
        $status = 'acked';
    } else {
        $status = (string)($r['dispatch_status'] ?? 'pending');
    }
    return [
        'id' => (int)$r['id'],
        'event_type' => $r['event_type'],
        'entity_type' => $r['entity_type'],
        'entity_id' => (int)$r['entity_id'],
        'payload' => is_array($payload) ? $payload : [],
        'actor_user_id' => $r['actor_user_id'] === null ? null : (int)$r['actor_user_id'],
        'status' => $status,
        'delivery_status' => (string)($r['dispatch_status'] ?? 'pending'),
        'attempts' => (int)($r['dispatch_attempts'] ?? 0),
        'acked_at' => $r['acked_at'],
        'acked_by_user_id' => $r['acked_by_user_id'] === null ? null : (int)$r['acked_by_user_id'],
        'created_at' => $r['created_at'],
    ];
}

/**
 * Opts: since_id, status (pending|acked|delivered|failed|skipped), event_type, limit (1..200, default 50).
 * Admins see everything; other callers only events they caused.
 *
 * @return list<array<string,mixed>>
 */
function notesListOutboxEvents(PDO $pdo, array $actor, array $opts = []): array
{
    notesOutboxEnsureSchema($pdo);
    $where = [];
    $params = [];
    if (($actor['role'] ?? '') !== 'admin' || ($actor['account_type'] ?? '') !== 'human') {
        $where[] = 'e.actor_user_id = :actor';
        $params[':actor'] = (int)$actor['id'];
    }
    if (isset($opts['since_id']) && $opts['since_id'] !== '') {
        $where[] = 'e.id > :since';
        $params[':since'] = (int)$opts['since_id'];
    }
    if (isset($opts['event_type']) && $opts['event_type'] !== '') {
        $where[] = 'e.event_type = :et';
        $params[':et'] = (string)$opts['event_type'];
    }
    if (isset($opts['status']) && $opts['status'] !== '') {
        $status = (string)$opts['status'];
        if (!in_array($status, ['pending', 'acked', 'delivered', 'failed', 'skipped'], true)) {
            throw new NotesValidationException('status must be one of: pending, acked, delivered, failed, skipped.', 'validation.invalid_status');
        }
        if ($status === 'acked') {
            $where[] = 'e.acked_at IS NOT NULL';
        } elseif ($status === 'pending') {
            $where[] = 'e.acked_at IS NULL';
        } else {
            $where[] = 'd.status = :ds';
            $params[':ds'] = $status;
        }
    }
    $limit = isset($opts['limit']) && is_numeric($opts['limit']) ? max(1, min(NOTES_OUTBOX_MAX_LIMIT, (int)$opts['limit'])) : 50;
    $stmt = $pdo->prepare(
        'SELECT e.*, d.status AS dispatch_status, d.attempts AS dispatch_attempts
         FROM outbox_events e LEFT JOIN outbox_dispatch d ON d.event_id = e.id'
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY e.id ASC LIMIT ' . $limit
    );
    $stmt->execute($params);
    return array_map('notesShapeOutboxEvent', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/** Idempotent: acking an already-acked event returns it unchanged. */
function notesAckOutboxEvent(PDO $pdo, array $actor, int $eventId): array
{
    notesOutboxEnsureSchema($pdo);
    $load = function () use ($pdo, $eventId): ?array {
        $stmt = $pdo->prepare(
            'SELECT e.*, d.status AS dispatch_status, d.attempts AS dispatch_attempts
             FROM outbox_events e LEFT JOIN outbox_dispatch d ON d.event_id = e.id WHERE e.id = :id'
        );
        $stmt->execute([':id' => $eventId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    };
    $row = $load();
    $isAdmin = ($actor['role'] ?? '') === 'admin' && ($actor['account_type'] ?? '') === 'human';
    if ($row === null || (!$isAdmin && (int)$row['actor_user_id'] !== (int)$actor['id'])) {
        throw new NotesNotFoundException('outbox.not_found', 'Outbox event not found.');
    }
    if ($row['acked_at'] === null) {
        $pdo->prepare('UPDATE outbox_events SET acked_at = :t, acked_by_user_id = :u WHERE id = :id AND acked_at IS NULL')
            ->execute([':t' => notesUtcNow(), ':u' => (int)$actor['id'], ':id' => $eventId]);
        $row = $load();
    }
    return notesShapeOutboxEvent($row);
}

// ---------------------------------------------------------------------------------------------
// Webhook CRUD
// ---------------------------------------------------------------------------------------------

function notesWebhookIsPrivateHost(string $host): bool
{
    $host = strtolower(trim($host, '[]'));
    if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
        return true;
    }
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
            || $host === '::1' || $host === '::' || str_starts_with($host, '::ffff:');
    }
    foreach (gethostbynamel($host) ?: [] as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return true;
        }
    }
    return false;
}

/** Validates scheme and (unless NOTES_ALLOW_LOCAL_WEBHOOKS=1) rejects loopback / private / link-local targets. */
function notesValidateWebhookUrl(mixed $url): string
{
    $url = is_string($url) ? trim($url) : '';
    $parts = parse_url($url);
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    if ($url === '' || strlen($url) > 2000 || !in_array($scheme, ['http', 'https'], true) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
        throw new NotesValidationException('url must be a full http(s) URL without credentials.', 'validation.invalid_url');
    }
    if (!notesEnvBool('NOTES_ALLOW_LOCAL_WEBHOOKS', false) && notesWebhookIsPrivateHost((string)$parts['host'])) {
        throw new NotesValidationException('url must not point at a private, loopback or link-local address.', 'webhook.forbidden_target');
    }
    return $url;
}

/** @return list<string> */
function notesNormalizeWebhookEvents(mixed $events): array
{
    if ($events === null || $events === '' || $events === []) {
        return ['*'];
    }
    if (is_string($events)) {
        $events = preg_split('/\s*,\s*/', trim($events)) ?: [];
    }
    if (!is_array($events)) {
        throw new NotesValidationException('events must be a list of event names.', 'validation.invalid_events');
    }
    $out = [];
    foreach ($events as $e) {
        if (!is_string($e) || preg_match('/^(\*|[a-z0-9_]+(\.[a-z0-9_]+)*(\.\*)?)$/', $e) !== 1) {
            throw new NotesValidationException('Invalid event name.', 'validation.invalid_events');
        }
        $out[$e] = true;
    }
    return $out === [] ? ['*'] : array_map('strval', array_keys($out));
}

/** @param array<string,mixed> $r @return array<string,mixed> */
function notesShapeWebhook(array $r, ?string $revealSecret = null): array
{
    $events = json_decode((string)$r['events_json'], true);
    $out = [
        'id' => (int)$r['id'],
        'name' => $r['name'],
        'url' => $r['url'],
        'events' => is_array($events) ? array_values($events) : ['*'],
        'is_active' => (bool)$r['is_active'],
        'secret_prefix' => substr((string)$r['secret'], 0, 10),
        'last_status_code' => $r['last_status_code'] === null ? null : (int)$r['last_status_code'],
        'last_delivered_at' => $r['last_delivered_at'],
        'last_error' => $r['last_error'],
        'created_by_user_id' => (int)$r['created_by_user_id'],
        'created_at' => $r['created_at'],
        'updated_at' => $r['updated_at'],
    ];
    if ($revealSecret !== null) {
        $out['secret'] = $revealSecret;
    }
    return $out;
}

function notesRequireWebhookRow(PDO $pdo, int $id): array
{
    $stmt = $pdo->prepare('SELECT * FROM webhooks WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        throw new NotesNotFoundException('webhook.not_found', 'Webhook not found.');
    }
    return $row;
}

/** Admin only. The secret is returned in full only here. */
function notesCreateWebhook(PDO $pdo, array $actor, array $input): array
{
    notesOutboxRequireAdmin($actor);
    $url = notesValidateWebhookUrl($input['url'] ?? null);
    $events = notesNormalizeWebhookEvents($input['events'] ?? null);
    $name = notesCleanText($input['name'] ?? '', 'name', 100);
    if ($name === '') {
        $name = (string)parse_url($url, PHP_URL_HOST);
    }
    $secret = isset($input['secret']) && is_string($input['secret']) ? trim($input['secret']) : '';
    if ($secret === '') {
        $secret = 'whsec_' . bin2hex(random_bytes(24));
    } elseif (strlen($secret) < 16 || strlen($secret) > 200) {
        throw new NotesValidationException('secret must be 16-200 characters.', 'validation.invalid_secret');
    }
    $now = notesUtcNow();
    $pdo->prepare(
        'INSERT INTO webhooks (name, url, secret, events_json, is_active, created_by_user_id, created_at, updated_at)
         VALUES (:n, :u, :s, :e, :a, :by, :t, :t)'
    )->execute([
        ':n' => $name, ':u' => $url, ':s' => $secret, ':e' => json_encode($events),
        ':a' => array_key_exists('is_active', $input) && !filter_var($input['is_active'], FILTER_VALIDATE_BOOLEAN) ? 0 : 1,
        ':by' => (int)$actor['id'], ':t' => $now,
    ]);
    $id = (int)$pdo->lastInsertId();
    notesAuditLog((int)$actor['id'], 'webhook.create', 'webhook', $id, ['url' => $url, 'events' => $events], null, $pdo);
    return notesShapeWebhook(notesRequireWebhookRow($pdo, $id), $secret);
}

/** @return list<array<string,mixed>> admin only; secrets redacted down to a prefix. */
function notesListWebhooks(PDO $pdo, array $actor): array
{
    notesOutboxRequireAdmin($actor);
    return array_map('notesShapeWebhook', $pdo->query('SELECT * FROM webhooks ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC));
}

function notesUpdateWebhook(PDO $pdo, array $actor, int $id, array $input): array
{
    notesOutboxRequireAdmin($actor);
    $row = notesRequireWebhookRow($pdo, $id);
    $sets = [];
    $params = [':id' => $id];
    if (array_key_exists('url', $input)) {
        $sets['url'] = notesValidateWebhookUrl($input['url']);
    }
    if (array_key_exists('events', $input)) {
        $sets['events_json'] = json_encode(notesNormalizeWebhookEvents($input['events']));
    }
    if (array_key_exists('name', $input)) {
        $name = notesCleanText($input['name'], 'name', 100, true);
        $sets['name'] = $name;
    }
    if (array_key_exists('is_active', $input)) {
        $sets['is_active'] = filter_var($input['is_active'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
    }
    if ($sets !== []) {
        $sets['updated_at'] = notesUtcNow();
        $assign = [];
        foreach ($sets as $col => $val) {
            $assign[] = "$col = :v_$col";
            $params[":v_$col"] = $val;
        }
        $pdo->prepare('UPDATE webhooks SET ' . implode(', ', $assign) . ' WHERE id = :id')->execute($params);
        notesAuditLog((int)$actor['id'], 'webhook.update', 'webhook', $id, ['changed' => array_keys($sets)], null, $pdo);
    }
    return notesShapeWebhook(notesRequireWebhookRow($pdo, $id));
}

function notesDeleteWebhook(PDO $pdo, array $actor, int $id): void
{
    notesOutboxRequireAdmin($actor);
    $row = notesRequireWebhookRow($pdo, $id);
    $pdo->prepare('DELETE FROM webhooks WHERE id = :id')->execute([':id' => $id]);
    notesAuditLog((int)$actor['id'], 'webhook.delete', 'webhook', $id, ['url' => $row['url']], null, $pdo);
}

// ---------------------------------------------------------------------------------------------
// Signing + dispatch
// ---------------------------------------------------------------------------------------------

/** Value for the X-Notes-Signature header: "sha256=<hex>" over "$timestamp.$rawBody". */
function notesSignWebhookPayload(string $secret, string $timestamp, string $rawBody): string
{
    return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
}

/**
 * Default HTTP sender. Signature of every sender: fn(string $url, array $headers, string $body, int $timeout): array{status:int,error:?string}
 *
 * @param list<string> $headers "Name: value" lines
 * @return array{status:int,error:?string}
 */
function notesDefaultHttpSender(string $url, array $headers, string $body, int $timeout = 10): array
{
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body,
        'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 0,
    ]]);
    $result = @file_get_contents($url, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int)$m[1];
        }
    }
    if ($result === false && $status === 0) {
        return ['status' => 0, 'error' => 'Connection failed'];
    }
    return ['status' => $status, 'error' => null];
}

function notesWebhookMatchesEvent(array $webhook, string $eventType): bool
{
    $names = [$eventType, ...(NOTES_WEBHOOK_EVENT_ALIASES[$eventType] ?? [])];
    $events = json_decode((string)$webhook['events_json'], true);
    foreach (is_array($events) ? $events : ['*'] as $pattern) {
        if (!is_string($pattern)) {
            continue;
        }
        foreach ($names as $name) {
            if ($pattern === '*' || $pattern === $name || (str_ends_with($pattern, '.*') && str_starts_with($name, substr($pattern, 0, -1)))) {
                return true;
            }
        }
    }
    return false;
}

/**
 * Send one signed delivery. Records last_status_code / last_delivered_at / last_error on the webhook.
 *
 * @param array<string,mixed> $webhook row @param array<string,mixed> $envelope
 * @return array{ok:bool,status:int,error:?string}
 */
function notesDeliverToWebhook(PDO $pdo, array $webhook, array $envelope, string $eventType, callable $sender): array
{
    $body = (string)json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    $ts = (string)time();
    $headers = [
        'Content-Type: application/json',
        'User-Agent: SanctumNotes-Webhook/' . NOTES_APP_VERSION,
        'X-Notes-Event: ' . $eventType,
        'X-Notes-Timestamp: ' . $ts,
        'X-Notes-Signature: ' . notesSignWebhookPayload((string)$webhook['secret'], $ts, $body),
    ];
    try {
        if (!notesEnvBool('NOTES_ALLOW_LOCAL_WEBHOOKS', false) && notesWebhookIsPrivateHost((string)parse_url((string)$webhook['url'], PHP_URL_HOST))) {
            $res = ['status' => 0, 'error' => 'Blocked: private or loopback target'];
        } else {
            $res = $sender((string)$webhook['url'], $headers, $body, 10);
        }
    } catch (Throwable $e) {
        $res = ['status' => 0, 'error' => mb_substr($e->getMessage(), 0, 200)];
    }
    $status = (int)($res['status'] ?? 0);
    $ok = $status >= 200 && $status < 300;
    $error = $ok ? null : mb_substr((string)($res['error'] ?? ('HTTP ' . $status)), 0, 300);
    $pdo->prepare(
        'UPDATE webhooks SET last_status_code = :s, last_error = :e, last_delivered_at = COALESCE(:t, last_delivered_at) WHERE id = :id'
    )->execute([':s' => $status, ':e' => $error, ':t' => $ok ? notesUtcNow() : null, ':id' => (int)$webhook['id']]);
    return ['ok' => $ok, 'status' => $status, 'error' => $error];
}

/** Seconds to wait after the $attempt-th failed attempt (30s, 60s, 120s, ... capped at 6h). */
function notesOutboxBackoffSeconds(int $attempt): int
{
    return min(21600, NOTES_OUTBOX_BACKOFF_BASE_SECONDS * (2 ** max(0, $attempt - 1)));
}

/**
 * Deliver pending outbox events to every matching active webhook. Failed deliveries are retried with exponential
 * backoff (`next_attempt_at`) and marked `failed` after NOTES_OUTBOX_MAX_ATTEMPTS. Webhooks that already got the
 * event are never re-sent on retry. Events with no subscriber are marked `skipped`.
 *
 * @return array{processed:int,delivered:int,failed:int,retried:int,skipped:int}
 */
function notesDispatchOutbox(PDO $pdo, ?callable $httpSender = null, int $limit = 50): array
{
    notesOutboxEnsureSchema($pdo);
    $sender = $httpSender ?? 'notesDefaultHttpSender';
    $limit = max(1, min(500, $limit));
    $now = notesUtcNow();
    $stmt = $pdo->prepare(
        'SELECT e.*, d.attempts AS d_attempts, d.delivered_webhooks_json AS d_done
         FROM outbox_events e LEFT JOIN outbox_dispatch d ON d.event_id = e.id
         WHERE d.event_id IS NULL OR (d.status = \'pending\' AND d.next_attempt_at <= :now)
         ORDER BY e.id ASC LIMIT ' . $limit
    );
    $stmt->execute([':now' => $now]);
    $events = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $hooks = $pdo->query('SELECT * FROM webhooks WHERE is_active = 1 ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
    $summary = ['processed' => 0, 'delivered' => 0, 'failed' => 0, 'retried' => 0, 'skipped' => 0];

    foreach ($events as $ev) {
        $summary['processed']++;
        $type = (string)$ev['event_type'];
        $payload = json_decode((string)$ev['payload_json'], true);
        $envelope = [
            'id' => (int)$ev['id'], 'event' => $type, 'entity_type' => $ev['entity_type'], 'entity_id' => (int)$ev['entity_id'],
            'actor_user_id' => $ev['actor_user_id'] === null ? null : (int)$ev['actor_user_id'],
            'created_at' => $ev['created_at'], 'data' => is_array($payload) ? $payload : new stdClass(),
        ];
        $done = json_decode((string)($ev['d_done'] ?? '[]'), true);
        $done = is_array($done) ? array_map('intval', $done) : [];
        $targets = array_values(array_filter($hooks, fn(array $h): bool => notesWebhookMatchesEvent($h, $type)));
        $attempts = (int)($ev['d_attempts'] ?? 0) + 1;
        $lastError = null;
        $allOk = true;
        foreach ($targets as $h) {
            if (in_array((int)$h['id'], $done, true)) {
                continue;
            }
            $r = notesDeliverToWebhook($pdo, $h, $envelope, $type, $sender);
            if ($r['ok']) {
                $done[] = (int)$h['id'];
            } else {
                $allOk = false;
                $lastError = '#' . $h['id'] . ': ' . $r['error'];
            }
        }
        if ($targets === []) {
            $status = 'skipped';
            $next = null;
            $summary['skipped']++;
        } elseif ($allOk) {
            $status = 'delivered';
            $next = null;
            $summary['delivered']++;
        } elseif ($attempts >= NOTES_OUTBOX_MAX_ATTEMPTS) {
            $status = 'failed';
            $next = null;
            $summary['failed']++;
        } else {
            $status = 'pending';
            $next = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+' . notesOutboxBackoffSeconds($attempts) . ' seconds')->format('Y-m-d\TH:i:s\Z');
            $summary['retried']++;
        }
        $pdo->prepare(
            'INSERT INTO outbox_dispatch (event_id, status, attempts, next_attempt_at, delivered_webhooks_json, last_error, updated_at)
             VALUES (:id, :s, :a, :n, :d, :e, :t)
             ON CONFLICT(event_id) DO UPDATE SET status = :s, attempts = :a, next_attempt_at = :n,
                delivered_webhooks_json = :d, last_error = :e, updated_at = :t'
        )->execute([':id' => (int)$ev['id'], ':s' => $status, ':a' => $attempts, ':n' => $next, ':d' => json_encode($done), ':e' => $lastError, ':t' => $now]);
    }
    return $summary;
}

/**
 * Send a signed `webhook.test` payload. Also callable the way settings.php does: notesWebhookSendTest($webhookId).
 *
 * @return array{ok:bool,status:int,error:?string,message:string}
 */
function notesWebhookSendTest(PDO|int $pdo, int|callable|null $webhookId = null, ?callable $httpSender = null): array
{
    if (!$pdo instanceof PDO) {
        if (is_callable($webhookId)) {
            $httpSender = $webhookId;
        }
        [$webhookId, $pdo] = [$pdo, notesGetDb()];
    }
    $row = notesRequireWebhookRow($pdo, (int)$webhookId);
    $envelope = [
        'id' => 0, 'event' => 'webhook.test', 'entity_type' => 'webhook', 'entity_id' => (int)$row['id'],
        'actor_user_id' => null, 'created_at' => notesUtcNow(), 'data' => ['message' => 'Test delivery from Sanctum Notes.'],
    ];
    $r = notesDeliverToWebhook($pdo, $row, $envelope, 'webhook.test', $httpSender ?? 'notesDefaultHttpSender');
    $r['message'] = $r['ok'] ? 'Test delivered (HTTP ' . $r['status'] . ').' : 'Test failed: ' . $r['error'];
    return $r;
}
