<?php
// Sanctum Notes - timezone-aware Daily Notes engine (get-or-create, quick append, calendar navigation).
//
// Daily notes live in the owner's "Daily Notes" notebook with note_type='daily' and daily_date=YYYY-MM-DD.
// The DB enforces one live note per date (unique partial index), which is what makes creation race-safe.

require_once __DIR__ . '/notes.php';
require_once __DIR__ . '/templates.php';

function notesUserTimezone(array $user): DateTimeZone
{
    $tz = (string)($user['timezone'] ?? 'UTC');
    return new DateTimeZone(notesIsValidTimezone($tz) ? $tz : 'UTC');
}

/** Today's YYYY-MM-DD in the user's timezone (or a validated IANA override). */
function notesTodayDateForUser(array $user, ?string $tzOverride = null): string
{
    if ($tzOverride !== null && $tzOverride !== '') {
        if (!notesIsValidTimezone($tzOverride)) {
            throw new NotesValidationException('tz must be a valid IANA timezone.', 'validation.invalid_timezone');
        }
        $zone = new DateTimeZone($tzOverride);
    } else {
        $zone = notesUserTimezone($user);
    }
    return (new DateTimeImmutable('now', $zone))->format('Y-m-d');
}

function notesFindDailyNote(PDO $pdo, array $user, string $date): ?array
{
    $stmt = $pdo->prepare(
        'SELECT n.* FROM notes n JOIN notebooks nb ON nb.id = n.notebook_id
         WHERE n.daily_date = :d AND n.trashed_at IS NULL AND nb.owner_user_id = :u LIMIT 1'
    );
    $stmt->execute([':d' => $date, ':u' => (int)$user['id']]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : notesShapeNote($row);
}

/** Idempotent: existing live daily note for $date, or a new one from template / default template / heading. */
function notesGetOrCreateDailyNote(PDO $pdo, array $user, ?string $date = null, ?int $templateId = null): array
{
    $date = $date === null ? notesTodayDateForUser($user) : notesValidateDate($date);
    $existing = notesFindDailyNote($pdo, $user, $date);
    if ($existing !== null) {
        return $existing;
    }

    $template = $templateId !== null ? notesRequireTemplate($templateId, $pdo) : notesGetDailyDefaultTemplate($pdo);
    $weekday = (DateTimeImmutable::createFromFormat('!Y-m-d', $date))->format('l');
    $body = $template !== null
        ? notesRenderTemplate($template['body_md'], ['date' => $date, 'title' => $date])
        : "# $date ($weekday)\n";

    try {
        return notesCreateNote([
            'title' => $date,
            'body_md' => $body,
            'note_type' => 'daily',
            'daily_date' => $date,
            'source_type' => notesResolveSourceType($user, null),
        ], (int)$user['id'], $pdo);
    } catch (NotesStateException | PDOException $e) {
        // Lost a race against a concurrent creator: the winner's note is the answer.
        $winner = notesFindDailyNote($pdo, $user, $date);
        if ($winner !== null) {
            return $winner;
        }
        throw $e;
    }
}

/** @return array<string,int> date => note_id for the user's live daily notes in YYYY-MM, ascending. */
function notesListDailyDatesInMonth(PDO $pdo, array $user, string $yearMonth): array
{
    if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $yearMonth) !== 1) {
        throw new NotesValidationException('month must be YYYY-MM.', 'validation.invalid_month');
    }
    $stmt = $pdo->prepare(
        'SELECT n.daily_date, n.id FROM notes n JOIN notebooks nb ON nb.id = n.notebook_id
         WHERE n.daily_date >= :a AND n.daily_date <= :b AND n.trashed_at IS NULL AND nb.owner_user_id = :u
         ORDER BY n.daily_date'
    );
    $stmt->execute([':a' => $yearMonth . '-01', ':b' => $yearMonth . '-31', ':u' => (int)$user['id']]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[$r['daily_date']] = (int)$r['id'];
    }
    return $out;
}

/** @return array{prev_date:?string,prev_note_id:?int,next_date:?string,next_note_id:?int} nearest existing daily notes. */
function notesGetDailyNeighbors(PDO $pdo, array $user, string $date): array
{
    $date = notesValidateDate($date);
    $find = static function (string $op, string $order) use ($pdo, $user, $date): array {
        $stmt = $pdo->prepare(
            "SELECT n.daily_date, n.id FROM notes n JOIN notebooks nb ON nb.id = n.notebook_id
             WHERE n.daily_date $op :d AND n.trashed_at IS NULL AND nb.owner_user_id = :u
             ORDER BY n.daily_date $order LIMIT 1"
        );
        $stmt->execute([':d' => $date, ':u' => (int)$user['id']]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        return $r === false ? [null, null] : [$r['daily_date'], (int)$r['id']];
    };
    [$pd, $pi] = $find('<', 'DESC');
    [$nd, $ni] = $find('>', 'ASC');
    return ['prev_date' => $pd, 'prev_note_id' => $pi, 'next_date' => $nd, 'next_note_id' => $ni];
}

/**
 * Append to the day's note (creating it if needed). With a timestamp the entry is a bullet
 * `- **HH:MM** text` (HH:MM in the user's timezone); continuation lines are indented under it.
 *
 * @return array{note:array<string,mixed>,entry:string,created:bool}
 */
function notesDailyQuickAppend(
    PDO $pdo,
    array $user,
    string $content,
    ?string $date = null,
    bool $withTimestamp = true,
    ?string $sourceType = null,
    ?string $sourceRef = null,
    ?string $sourceUrl = null
): array {
    $content = trim(str_replace("\r\n", "\n", $content));
    if ($content === '') {
        throw new NotesValidationException('content is required.', 'validation.invalid_content');
    }
    if ($sourceType !== null && !in_array($sourceType, NOTES_SOURCE_TYPES, true)) {
        throw new NotesValidationException('source_type must be one of: ' . implode(', ', NOTES_SOURCE_TYPES) . '.', 'validation.invalid_source_type');
    }
    $uid = (int)$user['id'];

    return notesTransaction($pdo, function () use ($pdo, $user, $uid, $content, $date, $withTimestamp, $sourceType, $sourceRef, $sourceUrl): array {
        $date = $date === null ? notesTodayDateForUser($user) : notesValidateDate($date);
        $existed = notesFindDailyNote($pdo, $user, $date) !== null;
        $note = notesGetOrCreateDailyNote($pdo, $user, $date);
        if ($withTimestamp) {
            $time = (new DateTimeImmutable('now', notesUserTimezone($user)))->format('H:i');
            $entry = '- **' . $time . '** ' . str_replace("\n", "\n  ", $content);
        } else {
            $entry = $content;
        }
        $meta = ['change_summary' => 'Quick append'];
        $meta['source_type'] = notesResolveSourceType($user, $sourceType);
        if ($sourceRef !== null) {
            $meta['source_ref'] = $sourceRef;
        }
        if ($sourceUrl !== null) {
            $meta['source_url'] = $sourceUrl;
        }
        $note = notesAppendToNote($note['id'], $entry, $uid, null, $meta, $pdo);
        if (function_exists('notesEmitOutboxEvent')) {
            notesEmitOutboxEvent($pdo, 'daily.appended', 'note', $note['id'], [
                'note_id' => $note['id'], 'daily_date' => $note['daily_date'], 'version' => $note['version'],
            ], $uid);
        }
        notesAuditLog($uid, 'daily.append', 'note', $note['id'], ['daily_date' => $note['daily_date'], 'timestamp' => $withTimestamp], null, $pdo);
        return ['note' => $note, 'entry' => $entry, 'created' => !$existed];
    });
}

/** Newest first. Optional inclusive date bounds. limit clamped to 1..366. @return list<array<string,mixed>> */
function notesListDailyNotes(PDO $pdo, array $user, ?string $fromDate = null, ?string $toDate = null, int $limit = 31): array
{
    $where = ['n.daily_date IS NOT NULL', 'n.trashed_at IS NULL', 'nb.owner_user_id = :u'];
    $params = [':u' => (int)$user['id']];
    if ($fromDate !== null && $fromDate !== '') {
        $where[] = 'n.daily_date >= :from';
        $params[':from'] = notesValidateDate($fromDate);
    }
    if ($toDate !== null && $toDate !== '') {
        $where[] = 'n.daily_date <= :to';
        $params[':to'] = notesValidateDate($toDate);
    }
    $limit = max(1, min(366, $limit));
    $stmt = $pdo->prepare(
        'SELECT n.* FROM notes n JOIN notebooks nb ON nb.id = n.notebook_id WHERE ' . implode(' AND ', $where)
        . ' ORDER BY n.daily_date DESC LIMIT ' . $limit
    );
    $stmt->execute($params);
    return array_map('notesShapeNote', $stmt->fetchAll(PDO::FETCH_ASSOC));
}
