<?php
// Sanctum Notes - rebuild note_links, note_tags and notes_fts for all notes (CLI only, idempotent).
// Usage: php tools/reindex-fts.php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../public/includes/search.php';

try {
    $r = notesReindexAllFts(notesGetDb());
} catch (Throwable $e) {
    fwrite(STDERR, 'Reindex failed: ' . $e->getMessage() . "\n");
    exit(1);
}
echo "Reindexed {$r['notes']} notes: {$r['fts_rows']} FTS rows, {$r['links']} links, {$r['tags']} tags.\n";
