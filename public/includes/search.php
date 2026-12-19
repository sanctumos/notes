<?php
// Sanctum Notes - SQLite FTS5 search (bm25 ranking, snippets, filter tokens) and full reindex.
//
// Search is scoped to notebooks owned by the calling user and never returns trashed notes. Items never
// contain the full body; they carry a snippet (HTML-escaped with <mark> highlights, or plain text when
// $opts['snippets_only'] is true, the mode P3-1's search_snippets_only agent policy relies on).

require_once __DIR__ . '/links_tags.php';

const NOTES_SEARCH_MARK_OPEN = "\u{E000}";
const NOTES_SEARCH_MARK_CLOSE = "\u{E001}";
const NOTES_SEARCH_DEFAULT_LIMIT = 20;
const NOTES_SEARCH_MAX_LIMIT = 100;
const NOTES_SEARCH_MAX_TERMS = 32;
const NOTES_SEARCH_PLAIN_EXCERPT_CHARS = 200;

/**
 * Split filter tokens (notebook:, tag:, type:, source:, pinned:) from free text.
 *
 * @return array{text:string,filters:array{notebook:?string,tags:list<string>,type:?string,source:?string,pinned:?bool}}
 */
function notesParseSearchQuery(string $rawQuery): array
{
    $filters = ['notebook' => null, 'tags' => [], 'type' => null, 'source' => null, 'pinned' => null];
    $text = preg_replace_callback(
        '/(?<!\S)(notebook|tag|type|source|pinned):("([^"]*)"|\S*)/iu',
        static function (array $m) use (&$filters): string {
            $key = strtolower($m[1]);
            $val = trim(isset($m[3]) && $m[3] !== '' ? $m[3] : trim($m[2], '"'));
            if ($val === '') {
                return ' ';
            }
            switch ($key) {
                case 'notebook':
                    $filters['notebook'] = mb_strtolower($val);
                    break;
                case 'tag':
                    $tag = mb_strtolower(ltrim($val, '#'));
                    if ($tag !== '' && !in_array($tag, $filters['tags'], true)) {
                        $filters['tags'][] = $tag;
                    }
                    break;
                case 'type':
                    $filters['type'] = strtolower($val);
                    break;
                case 'source':
                    $filters['source'] = strtolower($val);
                    break;
                default:
                    $v = strtolower($val);
                    if (in_array($v, ['1', 'true'], true)) {
                        $filters['pinned'] = true;
                    } elseif (in_array($v, ['0', 'false'], true)) {
                        $filters['pinned'] = false;
                    }
            }
            return ' ';
        },
        $rawQuery
    ) ?? $rawQuery;
    return ['text' => trim((string)preg_replace('/\s+/u', ' ', $text)), 'filters' => $filters];
}

/**
 * Turn arbitrary text into a safe FTS5 MATCH expression (implicit AND of quoted terms/phrases).
 * Every term is emitted as a quoted string so operators (OR/AND/NOT/NEAR), column filters (a:b), ^, -, (),
 * and stray quotes are inert. A trailing * on a word means prefix search. Returns '' when nothing searchable.
 */
function notesSanitizeFtsQuery(string $text): string
{
    $parts = [];
    // Balanced "phrases" first, then bare words.
    if (!preg_match_all('/"([^"]*)"|(\S+)/u', $text, $m, PREG_SET_ORDER)) {
        return '';
    }
    foreach ($m as $t) {
        $isPhrase = isset($t[1]) && !isset($t[2]);
        $raw = $isPhrase ? $t[1] : $t[2];
        $prefix = !$isPhrase && str_ends_with($raw, '*');
        // Keep letters/numbers/underscore/space as the tokenizer would; everything else separates words.
        $clean = trim((string)preg_replace('/[^\p{L}\p{N}_]+/u', ' ', $raw));
        if ($clean === '') {
            continue;
        }
        $parts[] = '"' . $clean . '"' . ($prefix ? '*' : '');
        if (count($parts) >= NOTES_SEARCH_MAX_TERMS) {
            break;
        }
    }
    return implode(' ', $parts);
}

/** HTML-escape a snippet that uses private-use mark delimiters and turn the delimiters into <mark>. */
function notesRenderHighlightedSnippet(string $s): string
{
    $s = htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return str_replace([NOTES_SEARCH_MARK_OPEN, NOTES_SEARCH_MARK_CLOSE], ['<mark>', '</mark>'], $s);
}

function notesPlainExcerpt(string $s): string
{
    $s = trim((string)preg_replace('/\s+/u', ' ', str_replace([NOTES_SEARCH_MARK_OPEN, NOTES_SEARCH_MARK_CLOSE], '', $s)));
    return mb_strlen($s) > NOTES_SEARCH_PLAIN_EXCERPT_CHARS ? mb_substr($s, 0, NOTES_SEARCH_PLAIN_EXCERPT_CHARS) . '…' : $s;
}

/**
 * Ranked search over the caller's live notes.
 *
 * $opts: limit (1..100, default 20), offset, snippets_only (bool), plus filter overrides notebook, tag,
 * type, source, pinned (same semantics as the inline tokens). Throws NotesValidationException for an
 * unknown type/source.
 *
 * @return array{items:list<array<string,mixed>>,total:int,filters:array<string,mixed>,query:string}
 */
function notesSearchNotes(PDO $pdo, array $user, string $rawQuery, array $opts = []): array
{
    $parsed = notesParseSearchQuery($rawQuery);
    $f = $parsed['filters'];
    $present = static fn(string $k): bool => isset($opts[$k]) && $opts[$k] !== '' && $opts[$k] !== [];
    if ($present('notebook')) {
        $f['notebook'] = mb_strtolower(trim((string)$opts['notebook']));
    }
    if ($present('tag')) {
        foreach ((array)$opts['tag'] as $t) {
            $t = mb_strtolower(ltrim(trim((string)$t), '#'));
            if ($t !== '' && !in_array($t, $f['tags'], true)) {
                $f['tags'][] = $t;
            }
        }
    }
    if ($present('type')) {
        $f['type'] = strtolower(trim((string)$opts['type']));
    }
    if ($present('source')) {
        $f['source'] = strtolower(trim((string)$opts['source']));
    }
    if ($present('pinned')) {
        $f['pinned'] = in_array(strtolower((string)$opts['pinned']), ['1', 'true'], true);
    }
    if ($f['type'] !== null && !in_array($f['type'], NOTES_NOTE_TYPES, true)) {
        throw new NotesValidationException('Invalid type filter.', 'validation.invalid_note_type');
    }
    if ($f['source'] !== null && !in_array($f['source'], NOTES_SOURCE_TYPES, true)) {
        throw new NotesValidationException('Invalid source filter.', 'validation.invalid_source_type');
    }

    $limit = $present('limit') && is_numeric($opts['limit']) ? max(1, min(NOTES_SEARCH_MAX_LIMIT, (int)$opts['limit'])) : NOTES_SEARCH_DEFAULT_LIMIT;
    $offset = $present('offset') && is_numeric($opts['offset']) ? max(0, (int)$opts['offset']) : 0;
    $snippetsOnly = !empty($opts['snippets_only']);

    $match = notesSanitizeFtsQuery($parsed['text']);
    $where = ['nb.owner_user_id = :owner', 'n.trashed_at IS NULL'];
    $params = [':owner' => (int)$user['id']];
    if ($f['notebook'] !== null) {
        $where[] = 'nb.slug = :nbslug';
        $params[':nbslug'] = $f['notebook'];
    }
    foreach ($f['tags'] as $i => $tag) {
        // A parent tag also matches its nested children (#work matches #work/project).
        $where[] = "EXISTS (SELECT 1 FROM note_tags t WHERE t.note_id = n.id AND (t.normalized_tag = :tag$i OR t.normalized_tag LIKE :tagp$i ESCAPE '\\'))";
        $params[":tag$i"] = $tag;
        $params[":tagp$i"] = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $tag) . '/%';
    }
    if ($f['type'] !== null) {
        $where[] = 'n.note_type = :type';
        $params[':type'] = $f['type'];
    }
    if ($f['source'] !== null) {
        $where[] = 'n.source_type = :source';
        $params[':source'] = $f['source'];
    }
    if ($f['pinned'] !== null) {
        $where[] = 'n.is_pinned = :pinned';
        $params[':pinned'] = $f['pinned'] ? 1 : 0;
    }
    $whereSql = implode(' AND ', $where);

    if ($match !== '') {
        $from = 'FROM notes_fts JOIN notes n ON n.id = notes_fts.note_id JOIN notebooks nb ON nb.id = n.notebook_id';
        $whereSql .= ' AND notes_fts MATCH :match';
        $params[':match'] = $match;
        $select = "n.*, nb.slug AS notebook_slug, bm25(notes_fts, 0.0, 5.0, 1.0, 3.0) AS score,
                   snippet(notes_fts, 2, '" . NOTES_SEARCH_MARK_OPEN . "', '" . NOTES_SEARCH_MARK_CLOSE . "', '…', 24) AS snip";
        $order = 'score ASC, n.is_pinned DESC, n.updated_at DESC, n.id DESC';
    } else {
        $from = 'FROM notes n JOIN notebooks nb ON nb.id = n.notebook_id';
        $select = "n.*, nb.slug AS notebook_slug, 0.0 AS score, substr(n.body_md, 1, 400) AS snip";
        $order = 'n.is_pinned DESC, n.updated_at DESC, n.id DESC';
    }

    $cnt = $pdo->prepare("SELECT COUNT(*) $from WHERE $whereSql");
    $cnt->execute($params);
    $total = (int)$cnt->fetchColumn();

    $stmt = $pdo->prepare("SELECT $select $from WHERE $whereSql ORDER BY $order LIMIT $limit OFFSET $offset");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $tagsByNote = [];
    if ($rows) {
        $ids = array_map(static fn(array $r): int => (int)$r['id'], $rows);
        $tq = $pdo->query('SELECT note_id, normalized_tag FROM note_tags WHERE note_id IN (' . implode(',', $ids) . ') ORDER BY normalized_tag');
        foreach ($tq->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $tagsByNote[(int)$t['note_id']][] = $t['normalized_tag'];
        }
    }

    $items = [];
    foreach ($rows as $r) {
        $snip = (string)$r['snip'];
        $items[] = [
            'id' => (int)$r['id'],
            'notebook_id' => (int)$r['notebook_id'],
            'notebook_slug' => $r['notebook_slug'],
            'slug' => $r['slug'],
            'title' => $r['title'],
            'note_type' => $r['note_type'],
            'is_pinned' => (bool)$r['is_pinned'],
            'source_type' => $r['source_type'],
            'tags' => $tagsByNote[(int)$r['id']] ?? [],
            'updated_at' => $r['updated_at'],
            'score' => $match !== '' ? round(-(float)$r['score'], 6) : 0.0,
            'snippet' => $snippetsOnly ? notesPlainExcerpt($snip) : notesRenderHighlightedSnippet($snip),
            'snippet_format' => $snippetsOnly ? 'text' : 'html',
        ];
    }

    return [
        'items' => $items,
        'total' => $total,
        'filters' => $f,
        'query' => $parsed['text'],
    ];
}

/**
 * Rebuild note_links, note_tags and notes_fts from scratch for every note (trashed notes are left out of
 * all three). Idempotent.
 *
 * @return array{notes:int,links:int,tags:int,fts_rows:int}
 */
function notesReindexAllFts(PDO $pdo): array
{
    return notesTransaction($pdo, static function () use ($pdo): array {
        $pdo->exec('DELETE FROM notes_fts');
        $pdo->exec('DELETE FROM note_links');
        $pdo->exec('DELETE FROM note_tags');
        $ids = $pdo->query('SELECT id FROM notes ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        // Links to notes indexed later are resolved when those notes sync (incoming re-resolution).
        foreach ($ids as $id) {
            notesSyncNoteIndexes($pdo, (int)$id);
            notesUpsertFtsRow($pdo, (int)$id);
        }
        return [
            'notes' => count($ids),
            'links' => (int)$pdo->query('SELECT COUNT(*) FROM note_links')->fetchColumn(),
            'tags' => (int)$pdo->query('SELECT COUNT(*) FROM note_tags')->fetchColumn(),
            'fts_rows' => (int)$pdo->query('SELECT COUNT(*) FROM notes_fts')->fetchColumn(),
        ];
    });
}
