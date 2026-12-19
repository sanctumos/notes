<?php
// Sanctum Notes - wiki links ([[Target]] / [[Target|Alias]]), #tags, backlinks and graph metadata.
//
// Defines notesSyncNoteIndexes(), the hook notes.php calls (when defined) inside every create/update/
// trash/restore transaction. It re-indexes note_links + note_tags for the note, re-resolves dangling
// links pointing at it, and refreshes notes_fts.tags_text.
//
// Scope rule: links resolve only among NON-trashed notes owned (via notebook) by the same user as the
// source note. Code (fenced blocks, inline spans) is never parsed for links or tags.

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/notes.php';

const NOTES_MAX_LINK_TARGET_CHARS = 200;
const NOTES_MAX_TAG_CHARS = 100;
const NOTES_SNIPPET_CONTEXT_BYTES = 70;

/**
 * Blank out fenced code blocks (``` / ~~~) and inline `code` spans. Every byte is replaced by a space
 * (newlines are kept) so byte offsets into the stripped text still match the original markdown.
 */
function notesStripCodeBlocks(string $md): string
{
    $blank = static fn(array $m): string => preg_replace('/[^\n]/', ' ', $m[0]) ?? '';
    // Fenced blocks: opening fence of 3+ ` or ~ ... matching closing fence (or end of document).
    $md = preg_replace_callback(
        '/^[ \t]{0,3}(`{3,}|~{3,})[^\n]*\n.*?(?:^[ \t]{0,3}\1[`~]*[ \t]*$|\z)/ms',
        $blank,
        $md
    ) ?? $md;
    // Inline spans: N backticks ... same N backticks.
    return preg_replace_callback('/(?<!`)(`+)(?!`).+?(?<!`)\1(?!`)/s', $blank, $md) ?? $md;
}

/**
 * @return list<array{target:string,normalized:string,text:string}> unique (by normalized target) wiki links
 *   in document order; text is the alias when given, else the target.
 */
function notesExtractWikiLinks(string $md): array
{
    $links = [];
    $clean = notesStripCodeBlocks($md);
    if (!preg_match_all('/\[\[([^\[\]\n]+?)\]\]/u', $clean, $m)) {
        return [];
    }
    foreach ($m[1] as $inner) {
        $parts = explode('|', $inner, 2);
        $target = trim($parts[0]);
        $alias = isset($parts[1]) ? trim($parts[1]) : '';
        if ($target === '' || mb_strlen($target) > NOTES_MAX_LINK_TARGET_CHARS) {
            continue;
        }
        $norm = mb_strtolower($target);
        if (!isset($links[$norm])) {
            $links[$norm] = ['target' => $target, 'normalized' => $norm, 'text' => $alias !== '' ? $alias : $target];
        }
    }
    return array_values($links);
}

/**
 * Unique lowercase tags (#tag, #parent/child) in document order. Ignores headings, URLs and anchors,
 * wiki-link/markdown-link internals, hex colors (#fff, #0047ff) and pure numbers (#123).
 *
 * @return list<string>
 */
function notesExtractTags(string $md): array
{
    $text = notesStripCodeBlocks($md);
    $text = preg_replace('/\[\[[^\]\n]*\]\]/u', ' ', $text) ?? $text;       // wiki links
    $text = preg_replace('/\]\([^)\n]*\)/u', '] ', $text) ?? $text;        // markdown link/image destinations
    $text = preg_replace('~(?:[a-z][a-z0-9+.\-]*://|www\.)\S+~iu', ' ', $text) ?? $text; // bare URLs
    $seg = '[\p{L}\p{N}_][\p{L}\p{N}_\-]*';
    if (!preg_match_all('~(?<![\p{L}\p{N}_&/#\\\\])#(' . $seg . '(?:/' . $seg . ')*)~u', $text, $m)) {
        return [];
    }
    $tags = [];
    foreach ($m[1] as $raw) {
        $tag = mb_strtolower(rtrim($raw, '-'));
        if ($tag === '' || mb_strlen($tag) > NOTES_MAX_TAG_CHARS || ctype_digit($tag)) {
            continue;
        }
        if (preg_match('/^(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/', $tag)) {
            continue;
        }
        $tags[$tag] = true;
    }
    return array_map('strval', array_keys($tags));
}

/** Register mb_strtolower as SQL function notes_lower() once per connection (SQLite lower() is ASCII-only). */
function notesRegisterSqlFunctions(PDO $pdo): void
{
    static $seen = null;
    $seen ??= new WeakMap();
    if (!isset($seen[$pdo])) {
        $pdo->sqliteCreateFunction('notes_lower', static fn($v) => $v === null ? null : mb_strtolower((string)$v), 1);
        $seen[$pdo] = true;
    }
}

/** Owner user id of a note (via its notebook), or null when the note does not exist. */
function notesNoteOwnerId(PDO $pdo, int $noteId): ?int
{
    $stmt = $pdo->prepare('SELECT nb.owner_user_id FROM notes n JOIN notebooks nb ON nb.id = n.notebook_id WHERE n.id = :id');
    $stmt->execute([':id' => $noteId]);
    $v = $stmt->fetchColumn();
    return $v === false ? null : (int)$v;
}

/** Resolve a normalized link target to a live note id in the owner's scope (title match beats slug match). */
function notesResolveLinkTarget(PDO $pdo, int $ownerId, string $normalized): ?int
{
    notesRegisterSqlFunctions($pdo);
    $stmt = $pdo->prepare(
        'SELECT n.id FROM notes n JOIN notebooks nb ON nb.id = n.notebook_id
         WHERE nb.owner_user_id = :o AND n.trashed_at IS NULL
           AND (notes_lower(n.title) = :t OR notes_lower(n.slug) = :t)
         ORDER BY (notes_lower(n.title) = :t) DESC, n.id ASC LIMIT 1'
    );
    $stmt->execute([':o' => $ownerId, ':t' => $normalized]);
    $v = $stmt->fetchColumn();
    return $v === false ? null : (int)$v;
}

/**
 * Re-index outgoing links + tags of $noteId, re-resolve incoming links, refresh notes_fts.tags_text.
 * Trashed notes have no outgoing links/tags and are unresolvable targets (restoring re-syncs them).
 */
function notesSyncNoteIndexes(PDO $pdo, int $noteId): void
{
    $stmt = $pdo->prepare('SELECT body_md, trashed_at FROM notes WHERE id = :id');
    $stmt->execute([':id' => $noteId]);
    $note = $stmt->fetch(PDO::FETCH_ASSOC);
    $ownerId = $note === false ? null : notesNoteOwnerId($pdo, $noteId);

    $pdo->prepare('DELETE FROM note_links WHERE source_note_id = :id')->execute([':id' => $noteId]);
    $pdo->prepare('DELETE FROM note_tags WHERE note_id = :id')->execute([':id' => $noteId]);
    if ($note === false || $ownerId === null) {
        return;
    }
    $live = $note['trashed_at'] === null;
    $now = notesUtcNow();

    if ($live) {
        $ins = $pdo->prepare(
            'INSERT INTO note_links (source_note_id, target_note_id, target_title, normalized_target, link_text, created_at)
             VALUES (:s, :t, :title, :norm, :text, :now)'
        );
        foreach (notesExtractWikiLinks((string)$note['body_md']) as $l) {
            $ins->execute([
                ':s' => $noteId, ':t' => notesResolveLinkTarget($pdo, $ownerId, $l['normalized']),
                ':title' => $l['target'], ':norm' => $l['normalized'], ':text' => $l['text'], ':now' => $now,
            ]);
        }
        $tagIns = $pdo->prepare('INSERT INTO note_tags (note_id, tag, normalized_tag, created_at) VALUES (:n, :tag, :tag, :now)');
        foreach (notesExtractTags((string)$note['body_md']) as $tag) {
            $tagIns->execute([':n' => $noteId, ':tag' => $tag, ':now' => $now]);
        }
    }

    // Links elsewhere that pointed at this note (renamed / trashed) or could now point at it (created / renamed / restored).
    notesRegisterSqlFunctions($pdo);
    $cand = $pdo->prepare(
        'SELECT l.id, l.normalized_target FROM note_links l
         JOIN notes s ON s.id = l.source_note_id JOIN notebooks sb ON sb.id = s.notebook_id
         WHERE l.source_note_id != :id AND (l.target_note_id = :id OR (l.target_note_id IS NULL AND sb.owner_user_id = :o))'
    );
    $cand->execute([':id' => $noteId, ':o' => $ownerId]);
    $upd = $pdo->prepare('UPDATE note_links SET target_note_id = :t WHERE id = :id');
    foreach ($cand->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $upd->execute([':t' => notesResolveLinkTarget($pdo, $ownerId, (string)$row['normalized_target']), ':id' => $row['id']]);
    }

    // tags_text in the FTS row (no-op when the note has no FTS row, e.g. trashed).
    $tags = $pdo->prepare('SELECT tag FROM note_tags WHERE note_id = :id ORDER BY normalized_tag');
    $tags->execute([':id' => $noteId]);
    $pdo->prepare('UPDATE notes_fts SET tags_text = :t WHERE note_id = :id')
        ->execute([':t' => implode(' ', $tags->fetchAll(PDO::FETCH_COLUMN)), ':id' => $noteId]);
}

/** Context (±NOTES_SNIPPET_CONTEXT_BYTES) around the first [[...]] in $body whose target normalizes to $normalized. */
function notesLinkSnippet(string $body, string $normalized): string
{
    $clean = notesStripCodeBlocks($body);
    if (preg_match_all('/\[\[([^\[\]\n]+?)\]\]/u', $clean, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[0] as $i => [$whole, $off]) {
            if (mb_strtolower(trim(explode('|', $m[1][$i][0], 2)[0])) !== $normalized) {
                continue;
            }
            $start = max(0, $off - NOTES_SNIPPET_CONTEXT_BYTES);
            $len = strlen($whole) + ($off - $start) + NOTES_SNIPPET_CONTEXT_BYTES;
            $s = trim((string)preg_replace('/\s+/u', ' ', mb_strcut($body, $start, $len, 'UTF-8')));
            return ($start > 0 ? '…' : '') . $s . ($start + $len < strlen($body) ? '…' : '');
        }
    }
    return '';
}

/**
 * Backlink panel data for a note the caller can access.
 *
 * @return array{note_id:int,incoming:list<array<string,mixed>>,outgoing:list<array<string,mixed>>,unresolved:list<array<string,mixed>>}
 */
function notesGetBacklinks(PDO $pdo, array $user, int $noteId): array
{
    notesRequireNoteAccess($user, $noteId, $pdo);

    $in = $pdo->prepare(
        'SELECT l.normalized_target, l.link_text, s.id, s.title, s.slug, s.body_md, s.updated_at
         FROM note_links l JOIN notes s ON s.id = l.source_note_id
         WHERE l.target_note_id = :id AND s.trashed_at IS NULL AND s.id != :id
         ORDER BY s.updated_at DESC, s.id DESC, l.id'
    );
    $in->execute([':id' => $noteId]);
    $incoming = [];
    foreach ($in->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (isset($incoming[$r['id']])) {
            continue;
        }
        $incoming[$r['id']] = [
            'note_id' => (int)$r['id'], 'title' => $r['title'], 'slug' => $r['slug'],
            'link_text' => $r['link_text'], 'updated_at' => $r['updated_at'],
            'snippet' => notesLinkSnippet((string)$r['body_md'], (string)$r['normalized_target']),
        ];
    }

    $out = $pdo->prepare(
        'SELECT l.target_title, l.normalized_target, l.link_text, l.target_note_id, t.title, t.slug
         FROM note_links l LEFT JOIN notes t ON t.id = l.target_note_id AND t.trashed_at IS NULL
         WHERE l.source_note_id = :id ORDER BY l.id'
    );
    $out->execute([':id' => $noteId]);
    $outgoing = [];
    $unresolved = [];
    foreach ($out->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($r['title'] === null) {
            $unresolved[] = ['target' => $r['target_title'], 'normalized' => $r['normalized_target'], 'link_text' => $r['link_text']];
        } else {
            $outgoing[] = [
                'note_id' => (int)$r['target_note_id'], 'title' => $r['title'], 'slug' => $r['slug'],
                'target' => $r['target_title'], 'link_text' => $r['link_text'],
            ];
        }
    }
    return ['note_id' => $noteId, 'incoming' => array_values($incoming), 'outgoing' => $outgoing, 'unresolved' => $unresolved];
}

/** @return list<array{tag:string,count:int}> tags on the user's live notes, count desc then name asc. */
function notesListTags(PDO $pdo, array $user): array
{
    $stmt = $pdo->prepare(
        'SELECT t.normalized_tag AS tag, COUNT(DISTINCT n.id) AS c
         FROM note_tags t JOIN notes n ON n.id = t.note_id JOIN notebooks nb ON nb.id = n.notebook_id
         WHERE nb.owner_user_id = :o AND n.trashed_at IS NULL
         GROUP BY t.normalized_tag ORDER BY c DESC, tag ASC'
    );
    $stmt->execute([':o' => (int)$user['id']]);
    return array_map(static fn(array $r): array => ['tag' => $r['tag'], 'count' => (int)$r['c']], $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Lightweight link-graph stats for the user's live notes.
 *
 * @return array{total_notes:int,linked_notes:int,orphan_notes:int,resolved_links:int,unresolved_links:int,unresolved_targets:list<array<string,mixed>>}
 */
function notesGraphSummary(PDO $pdo, array $user): array
{
    $p = [':o' => (int)$user['id']];
    $scalar = static function (string $sql) use ($pdo, $p): int {
        $s = $pdo->prepare($sql);
        $s->execute($p);
        return (int)$s->fetchColumn();
    };
    $live = 'FROM notes n JOIN notebooks nb ON nb.id = n.notebook_id WHERE nb.owner_user_id = :o AND n.trashed_at IS NULL';
    $total = $scalar("SELECT COUNT(*) $live");
    $linked = $scalar(
        "SELECT COUNT(*) $live AND (
            EXISTS (SELECT 1 FROM note_links l JOIN notes t ON t.id = l.target_note_id AND t.trashed_at IS NULL
                    WHERE l.source_note_id = n.id AND t.id != n.id)
            OR EXISTS (SELECT 1 FROM note_links l JOIN notes s ON s.id = l.source_note_id AND s.trashed_at IS NULL
                    WHERE l.target_note_id = n.id AND s.id != n.id))"
    );
    $links = 'FROM note_links l JOIN notes n ON n.id = l.source_note_id JOIN notebooks nb ON nb.id = n.notebook_id
              WHERE nb.owner_user_id = :o AND n.trashed_at IS NULL';
    $resolved = $scalar("SELECT COUNT(*) $links AND l.target_note_id IS NOT NULL");
    $unres = $pdo->prepare(
        "SELECT l.normalized_target AS normalized, MIN(l.target_title) AS target, COUNT(*) AS mentions,
                COUNT(DISTINCT l.source_note_id) AS sources
         $links AND l.target_note_id IS NULL
         GROUP BY l.normalized_target ORDER BY mentions DESC, normalized ASC"
    );
    $unres->execute($p);
    $targets = array_map(static fn(array $r): array => [
        'target' => $r['target'], 'normalized' => $r['normalized'], 'mentions' => (int)$r['mentions'], 'source_notes' => (int)$r['sources'],
    ], $unres->fetchAll(PDO::FETCH_ASSOC));

    return [
        'total_notes' => $total,
        'linked_notes' => $linked,
        'orphan_notes' => $total - $linked,
        'resolved_links' => $resolved,
        'unresolved_links' => array_sum(array_column($targets, 'mentions')),
        'unresolved_targets' => $targets,
    ];
}
