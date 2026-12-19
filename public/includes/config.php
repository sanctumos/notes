<?php
// Sanctum Notes - configuration and environment helpers.

/** Read an env var; returns $default when unset or empty. */
function notesEnv(string $name, ?string $default = null): ?string
{
    $v = getenv($name);
    return ($v === false || $v === '') ? $default : $v;
}

function notesEnvBool(string $name, bool $default = false): bool
{
    $v = notesEnv($name);
    if ($v === null) {
        return $default;
    }
    return in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
}

function notesEnvInt(string $name, int $default): int
{
    $v = notesEnv($name);
    return ($v !== null && preg_match('/^\d+$/', $v) === 1) ? (int)$v : $default;
}

if (!defined('NOTES_APP_VERSION')) {
    define('NOTES_APP_VERSION', '0.1.0');
}
if (!defined('NOTES_ROOT')) {
    define('NOTES_ROOT', dirname(__DIR__, 2));
}
if (!defined('NOTES_DB_PATH')) {
    define('NOTES_DB_PATH', notesEnv('NOTES_DB_PATH', NOTES_ROOT . '/db/notes.db'));
}
if (!defined('NOTES_COMPANION_DB_PATH')) {
    define('NOTES_COMPANION_DB_PATH', notesEnv('NOTES_COMPANION_DB_PATH', NOTES_ROOT . '/db/companion.db'));
}
if (!defined('NOTES_ASSET_STORAGE_DIR')) {
    define('NOTES_ASSET_STORAGE_DIR', notesEnv('NOTES_ASSET_STORAGE_DIR', NOTES_ROOT . '/public/uploads/note-assets'));
}
if (!defined('NOTES_ASSET_MAX_BYTES')) {
    define('NOTES_ASSET_MAX_BYTES', notesEnvInt('NOTES_ASSET_MAX_BYTES', 10 * 1024 * 1024));
}
if (!defined('NOTES_COMPANION_ENABLED')) {
    define('NOTES_COMPANION_ENABLED', notesEnvBool('NOTES_COMPANION_ENABLED', false));
}
if (!defined('NOTES_COMPANION_NAME')) {
    define('NOTES_COMPANION_NAME', notesEnv('NOTES_COMPANION_NAME', 'Ask Archivist'));
}
if (!defined('NOTES_SESSION_NAME')) {
    define('NOTES_SESSION_NAME', notesEnv('NOTES_SESSION_NAME', 'sanctum_notes_session'));
}
if (!defined('NOTES_MIGRATIONS_DIR')) {
    define('NOTES_MIGRATIONS_DIR', NOTES_ROOT . '/tools/migrations');
}
