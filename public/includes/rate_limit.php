<?php
// Sanctum Notes - SQLite sliding-window rate limiter (table `rate_limits`, one row per accepted hit).

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/notes.php';
require_once __DIR__ . '/api_auth.php';

/** HTTP 429 carrying a Retry-After value. */
class NotesRateLimitException extends NotesDomainException
{
    public function __construct(public int $retryAfter, public int $resetAt)
    {
        parent::__construct('rate_limit.exceeded', 'Too many requests. Please try again later.', 429);
    }
}

function notesEnsureRateLimitTable(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS rate_limits (
        id INTEGER PRIMARY KEY AUTOINCREMENT, bucket_key TEXT NOT NULL, hit_at INTEGER NOT NULL)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_rate_limits_bucket_hit ON rate_limits(bucket_key, hit_at)');
}

/**
 * Consume one hit from $bucketKey if fewer than $maxHits were accepted in the last $windowSeconds.
 * Denied hits are not recorded.
 *
 * @return array{allowed:bool,limit:int,remaining:int,retry_after:int,reset_at:int}
 */
function notesCheckRateLimit(PDO $pdo, string $bucketKey, int $maxHits, int $windowSeconds, ?int $nowTs = null): array
{
    if ($bucketKey === '' || $maxHits < 1 || $windowSeconds < 1) {
        throw new InvalidArgumentException('Invalid rate limit parameters.');
    }
    notesEnsureRateLimitTable($pdo);
    $now = $nowTs ?? time();
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->exec('BEGIN IMMEDIATE');
    }
    try {
        $pdo->prepare('DELETE FROM rate_limits WHERE bucket_key = :k AND hit_at <= :cut')
            ->execute([':k' => $bucketKey, ':cut' => $now - $windowSeconds]);
        $pdo->prepare('DELETE FROM rate_limits WHERE hit_at <= :cut')->execute([':cut' => $now - 86400]);
        $stmt = $pdo->prepare('SELECT COUNT(*), MIN(hit_at) FROM rate_limits WHERE bucket_key = :k');
        $stmt->execute([':k' => $bucketKey]);
        [$count, $oldest] = array_values($stmt->fetch(PDO::FETCH_NUM));
        $count = (int)$count;
        $allowed = $count < $maxHits;
        if ($allowed) {
            $pdo->prepare('INSERT INTO rate_limits (bucket_key, hit_at) VALUES (:k, :t)')->execute([':k' => $bucketKey, ':t' => $now]);
            $oldest = $oldest === null ? $now : (int)$oldest;
            $count++;
        }
        if ($own) {
            $pdo->exec('COMMIT');
        }
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->exec('ROLLBACK');
        }
        throw $e;
    }
    $resetAt = (int)$oldest + $windowSeconds;
    return [
        'allowed' => $allowed,
        'limit' => $maxHits,
        'remaining' => max(0, $maxHits - $count),
        'retry_after' => $allowed ? 0 : max(1, $resetAt - $now),
        'reset_at' => $resetAt,
    ];
}

/** Like notesCheckRateLimit() but throws NotesRateLimitException (HTTP 429 + Retry-After) when denied. */
function notesRequireRateLimit(PDO $pdo, string $bucketKey, int $maxHits, int $windowSeconds, ?int $nowTs = null): array
{
    $r = notesCheckRateLimit($pdo, $bucketKey, $maxHits, $windowSeconds, $nowTs);
    if (!$r['allowed']) {
        throw new NotesRateLimitException($r['retry_after'], $r['reset_at']);
    }
    return $r;
}

/** notesApiHandleException() plus 429 + Retry-After support. */
function notesApiHandleExceptionRl(Throwable $e): void
{
    if ($e instanceof NotesRateLimitException) {
        notesJsonResponse([
            'success' => false,
            'error' => $e->getMessage(),
            'error_object' => ['code' => $e->errorCode, 'message' => $e->getMessage(), 'details' => ['retry_after' => $e->retryAfter, 'reset_at' => $e->resetAt]],
        ], 429, ['Retry-After' => (string)$e->retryAfter]);
    }
    notesApiHandleException($e);
}
