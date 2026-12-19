<?php
// Sanctum Notes - Obsidian-friendly Markdown/Zip import & export (P4-1).
// ZIP reading/writing is implemented in pure PHP (zlib only) so it works without ext-zip.

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/notes.php';
require_once __DIR__ . '/notebooks.php';
require_once __DIR__ . '/links_tags.php';
require_once __DIR__ . '/agent_policies.php';
require_once __DIR__ . '/attachments.php';

const NOTES_IMPORT_MAX_FILES = 500;
const NOTES_IMPORT_MAX_UNCOMPRESSED_BYTES = 52428800; // 50 MiB
const NOTES_IMPORT_MAX_ARCHIVE_BYTES = 52428800;

// ---------------------------------------------------------------------------------------------
// Frontmatter
// ---------------------------------------------------------------------------------------------

function notesYamlParseScalar(string $v): mixed
{
    $v = trim($v);
    if ($v === '' || $v === '~' || strtolower($v) === 'null') {
        return null;
    }
    if ($v[0] === '"' && substr($v, -1) === '"' && strlen($v) >= 2) {
        $d = json_decode($v, true);
        return is_string($d) ? $d : substr($v, 1, -1);
    }
    if ($v[0] === "'" && substr($v, -1) === "'" && strlen($v) >= 2) {
        return str_replace("''", "'", substr($v, 1, -1));
    }
    $l = strtolower($v);
    if (in_array($l, ['true', 'yes', 'on'], true)) {
        return true;
    }
    if (in_array($l, ['false', 'no', 'off'], true)) {
        return false;
    }
    if ($v[0] === '[' && substr($v, -1) === ']') {
        $inner = trim(substr($v, 1, -1));
        return $inner === '' ? [] : array_map('notesYamlParseScalar', notesYamlSplitFlow($inner));
    }
    if (preg_match('/^-?\d+$/', $v) === 1 && strlen($v) < 16) {
        return (int)$v;
    }
    return $v;
}

/** Split a flow-sequence body on commas outside quotes. @return list<string> */
function notesYamlSplitFlow(string $s): array
{
    $out = [];
    $cur = '';
    $q = null;
    for ($i = 0, $n = strlen($s); $i < $n; $i++) {
        $c = $s[$i];
        if ($q !== null) {
            $cur .= $c;
            if ($c === '\\' && $q === '"' && $i + 1 < $n) {
                $cur .= $s[++$i];
            } elseif ($c === $q) {
                $q = null;
            }
        } elseif ($c === '"' || $c === "'") {
            $q = $c;
            $cur .= $c;
        } elseif ($c === ',') {
            $out[] = $cur;
            $cur = '';
        } else {
            $cur .= $c;
        }
    }
    $out[] = $cur;
    return $out;
}

/**
 * Split YAML frontmatter (--- ... ---) off a markdown document. Supports scalars, quoted strings, flow lists
 * (`tags: [a, b]`), block lists and comma separated tag strings. Without valid frontmatter meta is [].
 *
 * @return array{meta:array<string,mixed>,body:string}
 */
function notesParseMarkdownFrontmatter(string $raw): array
{
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
    $text = str_replace("\r\n", "\n", $text);
    if (preg_match('/\A---[ \t]*\n(?:(.*?)\n)?(?:---|\.\.\.)[ \t]*(?:\n|\z)/s', $text, $m) !== 1) {
        return ['meta' => [], 'body' => $text];
    }
    $meta = [];
    $key = null;
    foreach (explode("\n", $m[1] ?? '') as $line) {
        if (trim($line) === '' || ltrim($line)[0] === '#') {
            continue;
        }
        if ($key !== null && preg_match('/^\s*-\s*(.*)$/', $line, $li) === 1) {
            if (!is_array($meta[$key])) {
                $meta[$key] = [];
            }
            $meta[$key][] = notesYamlParseScalar($li[1]);
            continue;
        }
        if (preg_match('/^([A-Za-z0-9_][A-Za-z0-9_ .-]*):(?:\s+(.*)|\s*)$/', $line, $kv) === 1) {
            $key = trim($kv[1]);
            $meta[$key] = notesYamlParseScalar($kv[2] ?? '');
            continue;
        }
        $key = null;
    }
    $body = substr($text, strlen($m[0]));
    return ['meta' => $meta, 'body' => str_starts_with($body, "\n") ? substr($body, 1) : $body];
}

function notesYamlEmitScalar(string $s): string
{
    if (preg_match('/^[A-Za-z0-9][A-Za-z0-9 _.\/()-]*$/', $s) === 1
        && !in_array(strtolower($s), ['true', 'false', 'yes', 'no', 'on', 'off', 'null'], true)
        && preg_match('/^-?\d+$/', $s) !== 1 && substr($s, -1) !== ' ') {
        return $s;
    }
    return json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
}

/**
 * Emit a note as Obsidian markdown with YAML frontmatter (title, tags, created, updated, pinned) + body.
 *
 * @param array<string,mixed> $note title, body_md, created_at, updated_at, is_pinned
 * @param list<string> $tags
 */
function notesFormatMarkdownWithFrontmatter(array $note, array $tags = []): string
{
    $lines = ['---', 'title: ' . notesYamlEmitScalar((string)($note['title'] ?? ''))];
    if ($tags !== []) {
        $lines[] = 'tags:';
        foreach ($tags as $t) {
            $lines[] = '  - ' . notesYamlEmitScalar(ltrim((string)$t, '#'));
        }
    }
    if (!empty($note['created_at'])) {
        $lines[] = 'created: ' . notesYamlEmitScalar((string)$note['created_at']);
    }
    if (!empty($note['updated_at'])) {
        $lines[] = 'updated: ' . notesYamlEmitScalar((string)$note['updated_at']);
    }
    $lines[] = 'pinned: ' . (!empty($note['is_pinned']) ? 'true' : 'false');
    $lines[] = '---';
    $body = rtrim((string)($note['body_md'] ?? ''), "\n");
    return implode("\n", $lines) . "\n\n" . $body . "\n";
}

// ---------------------------------------------------------------------------------------------
// ZIP (pure PHP)
// ---------------------------------------------------------------------------------------------

/**
 * Build a zip archive in memory. @param array<string,string> $entries path => content
 */
function notesZipBuild(array $entries): string
{
    $out = '';
    $central = '';
    $count = 0;
    $dt = getdate();
    $dosTime = ($dt['hours'] << 11) | ($dt['minutes'] << 5) | intdiv($dt['seconds'], 2);
    $dosDate = ((max(1980, $dt['year']) - 1980) << 9) | ($dt['mon'] << 5) | $dt['mday'];
    foreach ($entries as $name => $data) {
        $name = (string)$name;
        $data = (string)$data;
        $crc = crc32($data);
        $deflated = gzdeflate($data, 6);
        $method = 8;
        if ($deflated === false || strlen($deflated) >= strlen($data)) {
            $deflated = $data;
            $method = 0;
        }
        $offset = strlen($out);
        $common = pack('vvvvvVVVvv', 20, 0x0800, $method, $dosTime, $dosDate, $crc, strlen($deflated), strlen($data), strlen($name), 0);
        $out .= "PK\x03\x04" . substr($common, 0, 26) . $name . $deflated;
        $central .= "PK\x01\x02" . pack('vv', 20 | (3 << 8), 20) . substr($common, 2, 24)
            . pack('vvvV', 0, 0, 0, (0100644 << 16)) . pack('V', $offset) . $name;
        $count++;
    }
    $cdOffset = strlen($out);
    return $out . $central . "PK\x05\x06" . pack('vvvvVVv', 0, 0, $count, $count, strlen($central), $cdOffset, 0);
}

/** Validate an archive entry path (ZipSlip). Returns the normalised path ('/' separators). */
function notesZipSafePath(string $name): string
{
    $p = str_replace('\\', '/', $name);
    if ($p === '' || str_contains($p, "\0") || $p[0] === '/' || preg_match('~^[A-Za-z]:~', $p) === 1) {
        throw new NotesValidationException('Archive contains an unsafe path.', 'import.zip_unsafe');
    }
    foreach (explode('/', $p) as $seg) {
        if ($seg === '..') {
            throw new NotesValidationException('Archive contains an unsafe path.', 'import.zip_unsafe');
        }
    }
    return $p;
}

/**
 * Read the central directory of a zip file, enforcing safety limits (entry count, uncompressed size, ZipSlip,
 * symlinks, encryption, zip64). Entry data is read lazily via notesZipReadEntry().
 *
 * @return list<array<string,mixed>>
 */
function notesZipList(string $path): array
{
    $size = is_file($path) ? filesize($path) : false;
    if ($size === false || $size < 22) {
        throw new NotesValidationException('Not a valid zip archive.', 'import.zip_invalid');
    }
    if ($size > NOTES_IMPORT_MAX_ARCHIVE_BYTES) {
        throw new NotesValidationException('Archive is too large.', 'import.zip_too_large');
    }
    $fh = fopen($path, 'rb');
    $tailLen = (int)min($size, 65557);
    fseek($fh, $size - $tailLen);
    $tail = (string)fread($fh, $tailLen);
    $pos = strrpos($tail, "PK\x05\x06");
    if ($pos === false || strlen($tail) - $pos < 22) {
        fclose($fh);
        throw new NotesValidationException('Not a valid zip archive.', 'import.zip_invalid');
    }
    $eocd = unpack('vdisk/vcddisk/vcount/vtotal/Vcdsize/Vcdoffset', substr($tail, $pos + 4, 16));
    if ($eocd['disk'] !== 0 || $eocd['cddisk'] !== 0 || $eocd['count'] !== $eocd['total'] || $eocd['count'] === 0xFFFF
        || $eocd['cdoffset'] === 0xFFFFFFFF || $eocd['cdoffset'] + $eocd['cdsize'] > $size) {
        fclose($fh);
        throw new NotesValidationException('Unsupported or corrupt zip archive.', 'import.zip_invalid');
    }
    if ($eocd['count'] > NOTES_IMPORT_MAX_FILES) {
        fclose($fh);
        throw new NotesValidationException('Archive has too many files (max ' . NOTES_IMPORT_MAX_FILES . ').', 'import.zip_too_many_files');
    }
    fseek($fh, $eocd['cdoffset']);
    $cd = (string)fread($fh, $eocd['cdsize']);
    fclose($fh);

    $entries = [];
    $total = 0;
    $p = 0;
    for ($i = 0; $i < $eocd['count']; $i++) {
        if (substr($cd, $p, 4) !== "PK\x01\x02" || strlen($cd) < $p + 46) {
            throw new NotesValidationException('Corrupt zip directory.', 'import.zip_invalid');
        }
        $h = unpack('vmadeby/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnlen/velen/vclen/vdisk/viattr/Veattr/Voffset', substr($cd, $p + 4, 42));
        $name = substr($cd, $p + 46, $h['nlen']);
        $p += 46 + $h['nlen'] + $h['elen'] + $h['clen'];
        if (strlen($name) !== $h['nlen']) {
            throw new NotesValidationException('Corrupt zip directory.', 'import.zip_invalid');
        }
        $safe = notesZipSafePath($name);
        $isDir = substr($safe, -1) === '/';
        if (($h['flags'] & 1) !== 0) {
            throw new NotesValidationException('Encrypted archives are not supported.', 'import.zip_unsafe');
        }
        if (($h['madeby'] >> 8) === 3 && (($h['eattr'] >> 16) & 0170000) === 0120000) {
            throw new NotesValidationException('Archive contains a symlink.', 'import.zip_unsafe');
        }
        if ($h['usize'] === 0xFFFFFFFF || $h['csize'] === 0xFFFFFFFF || $h['offset'] === 0xFFFFFFFF) {
            throw new NotesValidationException('Zip64 archives are not supported.', 'import.zip_invalid');
        }
        if (!in_array($h['method'], [0, 8], true)) {
            throw new NotesValidationException('Unsupported compression method.', 'import.zip_invalid');
        }
        $total += $h['usize'];
        if ($total > NOTES_IMPORT_MAX_UNCOMPRESSED_BYTES) {
            throw new NotesValidationException('Archive expands to more than 50 MB.', 'import.zip_too_large');
        }
        $entries[] = ['name' => $safe, 'is_dir' => $isDir, 'method' => $h['method'], 'crc' => $h['crc'], 'csize' => $h['csize'], 'usize' => $h['usize'], 'offset' => $h['offset']];
    }
    return $entries;
}

/** Inflate one entry (bounded by its declared size, CRC-checked). @param array<string,mixed> $e */
function notesZipReadEntry(string $path, array $e): string
{
    $fh = fopen($path, 'rb');
    fseek($fh, (int)$e['offset']);
    $lh = (string)fread($fh, 30);
    if (strlen($lh) < 30 || substr($lh, 0, 4) !== "PK\x03\x04") {
        fclose($fh);
        throw new NotesValidationException('Corrupt zip entry.', 'import.zip_invalid');
    }
    $l = unpack('vnlen/velen', substr($lh, 26, 4));
    fseek($fh, (int)$e['offset'] + 30 + $l['nlen'] + $l['elen']);
    $raw = $e['csize'] > 0 ? (string)fread($fh, (int)$e['csize']) : '';
    fclose($fh);
    $data = $e['method'] === 8 ? @gzinflate($raw, (int)$e['usize']) : $raw;
    if (!is_string($data) || strlen($data) !== $e['usize'] || crc32($data) !== $e['crc']) {
        throw new NotesValidationException('Corrupt zip entry.', 'import.zip_invalid');
    }
    return $data;
}

// ---------------------------------------------------------------------------------------------
// Import
// ---------------------------------------------------------------------------------------------

function notesFindOrCreateNotebookByName(PDO $pdo, array $actor, string $name, int &$created): int
{
    $name = trim(mb_substr(trim($name), 0, 100));
    if ($name === '') {
        $name = 'Imported';
    }
    $stmt = $pdo->prepare('SELECT id FROM notebooks WHERE owner_user_id = :o AND archived_at IS NULL AND name = :n COLLATE NOCASE ORDER BY id LIMIT 1');
    $stmt->execute([':o' => (int)$actor['id'], ':n' => $name]);
    $id = $stmt->fetchColumn();
    if ($id !== false) {
        return (int)$id;
    }
    $created++;
    return (int)notesCreateNotebook(['name' => $name], (int)$actor['id'], $pdo)['id'];
}

/** Title: frontmatter title > first H1 > file name. */
function notesImportDeriveTitle(array $meta, string $body, string $path): string
{
    if (isset($meta['title']) && is_scalar($meta['title']) && trim((string)$meta['title']) !== '') {
        return trim((string)$meta['title']);
    }
    if (preg_match('/^#[ \t]+(.+?)[ \t#]*$/m', $body, $m) === 1 && trim($m[1]) !== '') {
        return trim($m[1]);
    }
    return trim((string)preg_replace('/\.(md|markdown)$/i', '', basename($path)));
}

/** Frontmatter tags (list | comma/space string) -> normalised tag words. @return list<string> */
function notesImportMetaTags(array $meta): array
{
    $raw = $meta['tags'] ?? ($meta['tag'] ?? []);
    if (is_string($raw)) {
        $raw = preg_split('/[,\s]+/', $raw) ?: [];
    }
    $out = [];
    foreach ((array)$raw as $t) {
        if (!is_scalar($t)) {
            continue;
        }
        $t = trim((string)$t);
        $t = mb_strtolower(ltrim($t, '#'));
        $t = trim((string)preg_replace('~[^\p{L}\p{N}_/-]+~u', '-', $t), '-');
        if ($t !== '') {
            $out[$t] = true;
        }
    }
    return array_map('strval', array_keys($out));
}

function notesImportParseDate(mixed $v): ?string
{
    if (!is_string($v) || trim($v) === '') {
        return null;
    }
    try {
        return (new DateTimeImmutable(trim($v), new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    } catch (Throwable) {
        return null;
    }
}

/**
 * Import markdown files and/or zip archives. Each $files entry: ['name' => ..., 'tmp_name' => path] or
 * ['name' => ..., 'content' => string] (optional 'title' overrides the derived title).
 * Opts: map_folders_to_notebooks (default true).
 *
 * @return array{imported_count:int,skipped_count:int,notebooks_created:int,note_ids:list<int>,warnings:list<string>}
 */
function notesImportMarkdownFiles(PDO $pdo, array $actor, array $files, ?int $targetNotebookId = null, array $opts = []): array
{
    notesRequireAgentAction($pdo, $actor, 'create_note', $targetNotebookId);
    $mapFolders = !array_key_exists('map_folders_to_notebooks', $opts) || notesParseBool($opts['map_folders_to_notebooks'], 'map_folders_to_notebooks');
    if ($targetNotebookId !== null) {
        notesRequireNotebookAccess($actor, $targetNotebookId, $pdo);
    }
    if ($files === []) {
        throw new NotesValidationException('No files to import.', 'import.no_files');
    }
    // Flatten into [path, content-loader] items.
    $items = [];
    $warnings = [];
    $skipped = 0;
    $temps = [];
    $result = ['imported_count' => 0, 'skipped_count' => 0, 'notebooks_created' => 0, 'note_ids' => [], 'warnings' => []];
    $nbCache = [];
    $created = 0;
    try {
        foreach ($files as $f) {
            $name = str_replace('\\', '/', (string)($f['name'] ?? ''));
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if ($ext === 'zip') {
                $tmp = (string)($f['tmp_name'] ?? '');
                if ($tmp === '' && isset($f['content'])) {
                    $tmp = tempnam(sys_get_temp_dir(), 'notes-imp-');
                    $temps[] = $tmp;
                    file_put_contents($tmp, (string)$f['content']);
                }
                foreach (notesZipList($tmp) as $e) {
                    if ($e['is_dir'] || str_starts_with($e['name'], '__MACOSX/') || str_starts_with(basename($e['name']), '.')) {
                        continue;
                    }
                    if (count($items) >= NOTES_IMPORT_MAX_FILES) {
                        throw new NotesValidationException('Too many files (max ' . NOTES_IMPORT_MAX_FILES . ').', 'import.zip_too_many_files');
                    }
                    $items[] = ['path' => $e['name'], 'zip' => $tmp, 'entry' => $e, 'zipped' => true];
                }
            } else {
                if (count($items) >= NOTES_IMPORT_MAX_FILES) {
                    throw new NotesValidationException('Too many files (max ' . NOTES_IMPORT_MAX_FILES . ').', 'import.zip_too_many_files');
                }
                $items[] = ['path' => notesZipSafePath($name === '' ? 'untitled.md' : basename($name)), 'src' => $f, 'zipped' => false];
            }
        }

        foreach ($items as $it) {
            $path = $it['path'];
            if (!preg_match('/\.(md|markdown)$/i', $path)) {
                $skipped++;
                $warnings[] = 'Skipped non-markdown file: ' . $path;
                continue;
            }
            try {
                if ($it['zipped']) {
                    $raw = notesZipReadEntry($it['zip'], $it['entry']);
                } else {
                    $src = $it['src'];
                    $raw = isset($src['content']) ? (string)$src['content'] : (string)@file_get_contents((string)($src['tmp_name'] ?? ''));
                }
                if (!mb_check_encoding($raw, 'UTF-8')) {
                    $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
                }
                $parsed = notesParseMarkdownFrontmatter($raw);
                $meta = $parsed['meta'];
                $body = $parsed['body'];
                $title = isset($it['src']['title']) && trim((string)$it['src']['title']) !== ''
                    ? trim((string)$it['src']['title']) : notesImportDeriveTitle($meta, $body, $path);
                $title = mb_substr($title, 0, 300);
                // Frontmatter tags become inline #tags so the tag index sees them.
                $have = notesExtractTags($body);
                $extra = [];
                foreach (notesImportMetaTags($meta) as $t) {
                    if (!in_array($t, $have, true)) {
                        $extra[] = '#' . $t;
                    }
                }
                if ($extra !== []) {
                    $body = rtrim($body, "\n") . "\n\n" . implode(' ', $extra) . "\n";
                }
                $dir = dirname($path);
                $nbId = $targetNotebookId;
                if ($mapFolders && $it['zipped'] && $dir !== '.') {
                    $folder = explode('/', $dir)[0];
                    $nbId = $nbCache[mb_strtolower($folder)] ??= notesFindOrCreateNotebookByName($pdo, $actor, $folder, $created);
                }
                $data = ['title' => $title, 'body_md' => $body, 'source_type' => 'import', 'source_ref' => mb_substr($path, 0, 500)];
                if (isset($meta['pinned'])) {
                    $data['is_pinned'] = $meta['pinned'] === true || $meta['pinned'] === 1;
                }
                if ($nbId !== null) {
                    $data['notebook_id'] = $nbId;
                }
                $note = notesCreateNote($data, (int)$actor['id'], $pdo);
                $createdAt = notesImportParseDate($meta['created'] ?? null);
                if ($createdAt !== null) {
                    $pdo->prepare('UPDATE notes SET created_at = :c WHERE id = :id')->execute([':c' => $createdAt, ':id' => $note['id']]);
                }
                $result['note_ids'][] = $note['id'];
            } catch (NotesDomainException $ex) {
                $skipped++;
                $warnings[] = 'Skipped ' . $path . ': ' . $ex->getMessage();
            }
        }
    } finally {
        foreach ($temps as $t) {
            @unlink($t);
        }
    }
    if (function_exists('notesSyncNoteIndexes')) {
        foreach ($result['note_ids'] as $id) {
            notesSyncNoteIndexes($pdo, $id); // resolve [[links]] between notes imported in the same batch
        }
    }
    $result['imported_count'] = count($result['note_ids']);
    $result['skipped_count'] = $skipped;
    $result['notebooks_created'] = $created;
    $result['warnings'] = $warnings;
    notesAuditLog((int)$actor['id'], 'note.import', 'note', null, [
        'imported' => $result['imported_count'], 'skipped' => $skipped, 'notebooks_created' => $created,
    ], null, $pdo);
    return $result;
}

// ---------------------------------------------------------------------------------------------
// Export
// ---------------------------------------------------------------------------------------------

function notesExportSafeName(string $name, string $fallback = 'untitled'): string
{
    $n = preg_replace('/[\\\\\/:*?"<>|\x00-\x1f\x7f]+/u', '-', $name) ?? '';
    $n = trim($n, " .-\t");
    if (mb_strlen($n) > 100) {
        $n = rtrim(mb_substr($n, 0, 100), " .-");
    }
    return $n === '' ? $fallback : $n;
}

/** @return list<string> */
function notesExportNoteTags(PDO $pdo, int $noteId): array
{
    $s = $pdo->prepare('SELECT tag FROM note_tags WHERE note_id = :id ORDER BY normalized_tag');
    $s->execute([':id' => $noteId]);
    return array_map('strval', $s->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Export notes. Opts: note_id | notebook_id | all, format (md|zip; md only valid for note_id), include_attachments.
 *
 * @return array{path:string,filename:string,content_type:string,count:int,attachments_count:int} caller unlinks `path`
 */
function notesExportMarkdownZip(PDO $pdo, array $actor, array $opts = []): array
{
    notesRequireAgentAction($pdo, $actor, 'read_note');
    $format = strtolower((string)($opts['format'] ?? ''));
    if ($format !== '' && !in_array($format, ['md', 'zip'], true)) {
        throw new NotesValidationException('format must be md or zip.', 'validation.invalid_format');
    }
    $withAtt = !empty($opts['include_attachments']) && notesParseBool($opts['include_attachments'], 'include_attachments');
    $hasNote = isset($opts['note_id']) && $opts['note_id'] !== '';
    $hasNb = isset($opts['notebook_id']) && $opts['notebook_id'] !== '';
    $all = !empty($opts['all']) && notesParseBool($opts['all'], 'all');
    if ((int)$hasNote + (int)$hasNb + (int)$all !== 1) {
        throw new NotesValidationException('Specify exactly one of note_id, notebook_id or all.', 'validation.invalid_export');
    }
    if ($format === 'md' && !$hasNote) {
        throw new NotesValidationException('format=md is only available for a single note.', 'validation.invalid_format');
    }

    if ($hasNote) {
        $note = notesRequireNoteAccess($actor, (int)$opts['note_id'], $pdo);
        $notes = [$note];
        $zipName = notesExportSafeName($note['title']);
    } elseif ($hasNb) {
        $nb = notesRequireNotebookAccess($actor, (int)$opts['notebook_id'], $pdo);
        $stmt = $pdo->prepare('SELECT * FROM notes WHERE notebook_id = :n AND trashed_at IS NULL ORDER BY id');
        $stmt->execute([':n' => $nb['id']]);
        $notes = array_map('notesShapeNote', $stmt->fetchAll(PDO::FETCH_ASSOC));
        $zipName = notesExportSafeName($nb['name'], 'notebook');
    } else {
        $stmt = $pdo->prepare(
            'SELECT n.* FROM notes n JOIN notebooks nb ON nb.id = n.notebook_id
             WHERE nb.owner_user_id = :o AND n.trashed_at IS NULL ORDER BY nb.id, n.id'
        );
        $stmt->execute([':o' => (int)$actor['id']]);
        $notes = array_map('notesShapeNote', $stmt->fetchAll(PDO::FETCH_ASSOC));
        $zipName = 'sanctum-notes-export';
    }
    $nbName = static function (int $id) use ($pdo): string {
        $s = $pdo->prepare('SELECT name FROM notebooks WHERE id = :id');
        $s->execute([':id' => $id]);
        return (string)$s->fetchColumn();
    };

    $tmp = tempnam(sys_get_temp_dir(), 'notes-export-');
    if ($hasNote && $format !== 'zip') {
        $n = $notes[0];
        file_put_contents($tmp, notesFormatMarkdownWithFrontmatter($n, notesExportNoteTags($pdo, $n['id'])));
        notesAuditLog((int)$actor['id'], 'note.export', 'note', $n['id'], ['format' => 'md'], null, $pdo);
        return ['path' => $tmp, 'filename' => $zipName . '.md', 'content_type' => 'text/markdown; charset=utf-8', 'count' => 1, 'attachments_count' => 0];
    }

    $entries = [];
    $used = [];
    $attCount = 0;
    $nbFolderCache = [];
    foreach ($notes as $n) {
        $folder = $nbFolderCache[$n['notebook_id']] ??= notesExportSafeName($nbName($n['notebook_id']), 'notebook');
        $base = notesExportSafeName($n['title']);
        $path = $folder . '/' . $base . '.md';
        for ($i = 2; isset($used[mb_strtolower($path)]); $i++) {
            $path = $folder . '/' . $base . ' (' . $i . ').md';
        }
        $used[mb_strtolower($path)] = true;
        if ($withAtt) {
            $as = $pdo->prepare('SELECT * FROM note_attachments WHERE note_id = :n ORDER BY id');
            $as->execute([':n' => $n['id']]);
            $map = [];
            foreach ($as->fetchAll(PDO::FETCH_ASSOC) as $a) {
                $file = notesUploadDir() . '/' . basename((string)$a['stored_name']);
                if (!is_file($file)) {
                    continue;
                }
                $entryName = 'attachments/' . $a['id'] . '-' . notesExportSafeName((string)$a['file_name'], 'file');
                $entries[$entryName] = (string)file_get_contents($file);
                $map[(int)$a['id']] = '../attachments/' . rawurlencode($a['id'] . '-' . notesExportSafeName((string)$a['file_name'], 'file'));
                $attCount++;
            }
            if ($map !== []) {
                $n['body_md'] = (string)preg_replace_callback(
                    '~/api/get-asset\.php\?id=(\d+)(?:&token=[A-Za-z0-9_-]+)?~',
                    static fn(array $m): string => $map[(int)$m[1]] ?? $m[0],
                    $n['body_md']
                );
            }
        }
        $entries[$path] = notesFormatMarkdownWithFrontmatter($n, notesExportNoteTags($pdo, $n['id']));
    }
    file_put_contents($tmp, notesZipBuild($entries));
    notesAuditLog((int)$actor['id'], 'note.export', 'note', $hasNote ? $notes[0]['id'] : null, ['format' => 'zip', 'count' => count($notes)], null, $pdo);
    return ['path' => $tmp, 'filename' => $zipName . '.zip', 'content_type' => 'application/zip', 'count' => count($notes), 'attachments_count' => $attCount];
}
