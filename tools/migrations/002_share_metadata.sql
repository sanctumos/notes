-- Sanctum Notes - P4-1 share metadata + rate limiter (idempotent; safe to re-run on every boot).
--
-- Columns added to `notes` by public/includes/sharing.php::notesEnsureShareColumns() (guarded by
-- PRAGMA table_info, because SQLite has no ADD COLUMN IF NOT EXISTS and this file is re-executed
-- on every connection):
--     share_allow_md   INTEGER NOT NULL DEFAULT 1   -- 1 = public viewers may download the raw markdown
--     share_created_at TEXT                         -- UTC timestamp the current share token was issued
--
-- Only statements that are natively idempotent live below.

CREATE TABLE IF NOT EXISTS rate_limits (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    bucket_key TEXT NOT NULL,
    hit_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_rate_limits_bucket_hit ON rate_limits(bucket_key, hit_at);
