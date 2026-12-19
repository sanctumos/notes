<?php
// Sanctum Notes - SQLite connection, migrations, settings.

require_once __DIR__ . '/config.php';

/** Open a configured PDO SQLite connection (WAL, FKs on, busy timeout) and run migrations. */
function notesOpenDb(string $path): PDO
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
    notesRunMigrations($db);
    return $db;
}

function notesGetDb(): PDO
{
    if (isset($GLOBALS['__notes_db']) && $GLOBALS['__notes_db'] instanceof PDO) {
        return $GLOBALS['__notes_db'];
    }
    return $GLOBALS['__notes_db'] = notesOpenDb(NOTES_DB_PATH);
}

function notesResetDb(): void
{
    unset($GLOBALS['__notes_db']);
}

/** Apply every tools/migrations/*.sql in name order. Migrations are idempotent. */
function notesRunMigrations(PDO $pdo): void
{
    $files = glob(NOTES_MIGRATIONS_DIR . '/*.sql') ?: [];
    sort($files);
    if ($files === []) {
        throw new RuntimeException('No migration files found in ' . NOTES_MIGRATIONS_DIR);
    }
    foreach ($files as $file) {
        $sql = file_get_contents($file);
        if ($sql === false) {
            throw new RuntimeException('Cannot read migration: ' . $file);
        }
        $pdo->exec($sql);
    }
}

function notesUtcNow(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
}

function notesGetSetting(string $key, ?string $default = null, ?PDO $db = null): ?string
{
    $db = $db ?? notesGetDb();
    $stmt = $db->prepare('SELECT value FROM app_settings WHERE key = :k');
    $stmt->execute([':k' => $key]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false || $row['value'] === null) {
        return $default;
    }
    return (string)$row['value'];
}

function notesSetSetting(string $key, ?string $value, ?PDO $db = null): void
{
    $db = $db ?? notesGetDb();
    $stmt = $db->prepare(
        'INSERT INTO app_settings (key, value, updated_at) VALUES (:k, :v, :t)
         ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at'
    );
    $stmt->execute([':k' => $key, ':v' => $value, ':t' => notesUtcNow()]);
}
