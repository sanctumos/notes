<?php
// Sanctum Notes - pure-PHP unified line diff engine (no external dependencies).

/** Above this many LCS table cells the middle section falls back to a plain replace (bounded memory). */
const NOTES_DIFF_MAX_CELLS = 4000000;

/**
 * Split text into comparable lines. CRLF/CR are normalised to LF. A final line without a trailing
 * newline gets an internal "no EOL" marker in `key` so that adding/removing a trailing newline is a change.
 *
 * @return list<array{text:string,key:string}>
 */
function notesDiffSplitLines(string $text): array
{
    if ($text === '') {
        return [];
    }
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $parts = explode("\n", $text);
    $endsWithNewline = $parts[count($parts) - 1] === '';
    if ($endsWithNewline) {
        array_pop($parts);
    }
    $lines = [];
    $last = count($parts) - 1;
    foreach ($parts as $i => $line) {
        $key = (!$endsWithNewline && $i === $last) ? $line . "\0noeol" : $line;
        $lines[] = ['text' => $line, 'key' => $key];
    }
    return $lines;
}

/**
 * Structured line diff.
 *
 * @return list<array{op:string,old_line:?int,new_line:?int,text:string}> op is 'ctx'|'add'|'del'
 */
function notesComputeLineDiff(string $old, string $new): array
{
    $a = notesDiffSplitLines($old);
    $b = notesDiffSplitLines($new);
    $n = count($a);
    $m = count($b);

    $prefix = 0;
    while ($prefix < $n && $prefix < $m && $a[$prefix]['key'] === $b[$prefix]['key']) {
        $prefix++;
    }
    $suffix = 0;
    while ($suffix < $n - $prefix && $suffix < $m - $prefix && $a[$n - 1 - $suffix]['key'] === $b[$m - 1 - $suffix]['key']) {
        $suffix++;
    }

    $ops = [];
    for ($i = 0; $i < $prefix; $i++) {
        $ops[] = ['op' => 'ctx', 'old_line' => $i + 1, 'new_line' => $i + 1, 'text' => $a[$i]['text']];
    }

    $aMid = array_slice($a, $prefix, $n - $prefix - $suffix);
    $bMid = array_slice($b, $prefix, $m - $prefix - $suffix);
    $ops = array_merge($ops, notesDiffMiddle($aMid, $bMid, $prefix, $prefix));

    for ($k = $suffix; $k > 0; $k--) {
        $oi = $n - $k;
        $ni = $m - $k;
        $ops[] = ['op' => 'ctx', 'old_line' => $oi + 1, 'new_line' => $ni + 1, 'text' => $a[$oi]['text']];
    }
    return $ops;
}

/**
 * LCS diff of the part between the common prefix and suffix.
 *
 * @param list<array{text:string,key:string}> $a
 * @param list<array{text:string,key:string}> $b
 * @return list<array{op:string,old_line:?int,new_line:?int,text:string}>
 */
function notesDiffMiddle(array $a, array $b, int $oldOffset, int $newOffset): array
{
    $n = count($a);
    $m = count($b);
    $ops = [];
    if ($n === 0 || $m === 0 || ($n + 1) * ($m + 1) > NOTES_DIFF_MAX_CELLS) {
        foreach ($a as $i => $l) {
            $ops[] = ['op' => 'del', 'old_line' => $oldOffset + $i + 1, 'new_line' => null, 'text' => $l['text']];
        }
        foreach ($b as $j => $l) {
            $ops[] = ['op' => 'add', 'old_line' => null, 'new_line' => $newOffset + $j + 1, 'text' => $l['text']];
        }
        return $ops;
    }

    // L[i][j] = LCS length of a[i..] and b[j..]
    $L = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
    for ($i = $n - 1; $i >= 0; $i--) {
        for ($j = $m - 1; $j >= 0; $j--) {
            $L[$i][$j] = $a[$i]['key'] === $b[$j]['key']
                ? $L[$i + 1][$j + 1] + 1
                : max($L[$i + 1][$j], $L[$i][$j + 1]);
        }
    }
    $i = 0;
    $j = 0;
    while ($i < $n || $j < $m) {
        if ($i < $n && $j < $m && $a[$i]['key'] === $b[$j]['key']) {
            $ops[] = ['op' => 'ctx', 'old_line' => $oldOffset + $i + 1, 'new_line' => $newOffset + $j + 1, 'text' => $a[$i]['text']];
            $i++;
            $j++;
        } elseif ($j >= $m || ($i < $n && $L[$i + 1][$j] >= $L[$i][$j + 1])) {
            $ops[] = ['op' => 'del', 'old_line' => $oldOffset + $i + 1, 'new_line' => null, 'text' => $a[$i]['text']];
            $i++;
        } else {
            $ops[] = ['op' => 'add', 'old_line' => null, 'new_line' => $newOffset + $j + 1, 'text' => $b[$j]['text']];
            $j++;
        }
    }
    return $ops;
}

/**
 * @param list<array{op:string,old_line:?int,new_line:?int,text:string}> $ops
 * @return array{added:int,removed:int,unchanged:int}
 */
function notesDiffStats(array $ops): array
{
    $s = ['added' => 0, 'removed' => 0, 'unchanged' => 0];
    foreach ($ops as $op) {
        if ($op['op'] === 'add') {
            $s['added']++;
        } elseif ($op['op'] === 'del') {
            $s['removed']++;
        } else {
            $s['unchanged']++;
        }
    }
    return $s;
}

/** Convenience: ops + stats + unified text in one call. */
function notesDiffTexts(string $old, string $new, string $oldLabel = 'a', string $newLabel = 'b'): array
{
    $ops = notesComputeLineDiff($old, $new);
    return [
        'ops' => $ops,
        'stats' => notesDiffStats($ops),
        'unified' => notesFormatUnifiedDiff($old, $new, $oldLabel, $newLabel),
    ];
}

/** Standard unified diff (3 lines of context). Returns '' when the texts are identical. */
function notesFormatUnifiedDiff(string $old, string $new, string $oldLabel = 'a', string $newLabel = 'b', int $context = 3): string
{
    $ops = notesComputeLineDiff($old, $new);
    $stats = notesDiffStats($ops);
    if ($stats['added'] === 0 && $stats['removed'] === 0) {
        return '';
    }
    $context = max(0, $context);
    $oldCount = count(notesDiffSplitLines($old));
    $newCount = count(notesDiffSplitLines($new));
    $oldNoEol = $old !== '' && !str_ends_with($old, "\n") && !str_ends_with($old, "\r");
    $newNoEol = $new !== '' && !str_ends_with($new, "\n") && !str_ends_with($new, "\r");

    // Mark which ops are inside a hunk (changes plus $context lines around them).
    $total = count($ops);
    $keep = array_fill(0, $total, false);
    foreach ($ops as $idx => $op) {
        if ($op['op'] === 'ctx') {
            continue;
        }
        for ($k = max(0, $idx - $context); $k <= min($total - 1, $idx + $context); $k++) {
            $keep[$k] = true;
        }
    }

    $out = '--- ' . $oldLabel . "\n+++ " . $newLabel . "\n";
    $idx = 0;
    while ($idx < $total) {
        if (!$keep[$idx]) {
            $idx++;
            continue;
        }
        $start = $idx;
        while ($idx < $total && $keep[$idx]) {
            $idx++;
        }
        $hunk = array_slice($ops, $start, $idx - $start);
        $oldStart = null;
        $newStart = null;
        $oldLen = 0;
        $newLen = 0;
        $body = '';
        foreach ($hunk as $op) {
            if ($op['old_line'] !== null) {
                $oldStart ??= $op['old_line'];
                $oldLen++;
            }
            if ($op['new_line'] !== null) {
                $newStart ??= $op['new_line'];
                $newLen++;
            }
            $prefix = $op['op'] === 'add' ? '+' : ($op['op'] === 'del' ? '-' : ' ');
            $body .= $prefix . $op['text'] . "\n";
            $noEol = ($op['op'] === 'del' && $oldNoEol && $op['old_line'] === $oldCount)
                || ($op['op'] === 'add' && $newNoEol && $op['new_line'] === $newCount)
                || ($op['op'] === 'ctx' && $oldNoEol && $op['old_line'] === $oldCount);
            if ($noEol) {
                $body .= "\\ No newline at end of file\n";
            }
        }
        // Unified-diff convention: an empty side reports the line *before* the hunk.
        if ($oldStart === null) {
            $oldStart = notesDiffPrecedingOld($ops, $start);
        }
        if ($newStart === null) {
            $newStart = notesDiffPrecedingNew($ops, $start);
        }
        $out .= '@@ -' . $oldStart . ($oldLen === 1 ? '' : ',' . $oldLen)
            . ' +' . $newStart . ($newLen === 1 ? '' : ',' . $newLen) . " @@\n" . $body;
    }
    return $out;
}

/** Last old line number consumed before op index $start (0 when none). */
function notesDiffPrecedingOld(array $ops, int $start): int
{
    for ($k = $start - 1; $k >= 0; $k--) {
        if ($ops[$k]['old_line'] !== null) {
            return $ops[$k]['old_line'];
        }
    }
    return 0;
}

/** Last new line number consumed before op index $start (0 when none). */
function notesDiffPrecedingNew(array $ops, int $start): int
{
    for ($k = $start - 1; $k >= 0; $k--) {
        if ($ops[$k]['new_line'] !== null) {
            return $ops[$k]['new_line'];
        }
    }
    return 0;
}
