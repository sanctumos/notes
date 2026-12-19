<?php
// Sanctum Notes - Inbox proposals: agent captures and diff proposals, human-only review.
//
// Column mapping onto the P1 `proposals` table (001_initial.sql): kind = proposal_type, proposed_tags = suggested_tags_json,
// source_label = source_ref, resolved_by_user_id = reviewed_by_user_id, resolved_at = reviewed_at,
// result_note_id = applied_note_id. The schema's fourth status is `withdrawn` (there is no `superseded`).

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/notes.php';
require_once __DIR__ . '/revisions.php';
require_once __DIR__ . '/links_tags.php';
require_once __DIR__ . '/agent_policies.php';
require_once __DIR__ . '/outbox.php';

const NOTES_PROPOSAL_KINDS = ['capture', 'append', 'patch', 'summarize'];
const NOTES_PROPOSAL_STATUSES = ['pending', 'accepted', 'dismissed', 'withdrawn'];
const NOTES_PROPOSAL_BULK_MAX = 100;

/** HTTP 422 `bulk_capture_only`: a bulk dismiss contained something other than a pending capture. */
class NotesBulkCaptureOnlyException extends NotesDomainException
{
    /** @param list<int> $offendingIds */
    public function __construct(public array $offendingIds)
    {
        parent::__construct('bulk_capture_only', 'Bulk dismiss accepts pending captures only. Offending ids: ' . implode(', ', $offendingIds) . '.', 422);
    }
}

function notesProposalRequireHuman(array $actor): void
{
    if (($actor['account_type'] ?? '') !== 'human') {
        throw new NotesDomainException('auth.human_required', 'Proposals can only be reviewed by a human account.', 403);
    }
}

function notesProposalActorIsAdmin(array $actor): bool
{
    return ($actor['role'] ?? '') === 'admin' && ($actor['account_type'] ?? '') === 'human';
}

/** @return array{0:string,1:array<string,mixed>} SQL fragment (starting with " AND ") and params limiting rows to what $actor may see. */
function notesProposalVisibility(array $actor): array
{
    if (notesProposalActorIsAdmin($actor)) {
        return ['', []];
    }
    if (($actor['account_type'] ?? '') === 'agent') {
        return [' AND p.created_by_user_id = :vis_u', [':vis_u' => (int)$actor['id']]];
    }
    return [' AND (p.created_by_user_id = :vis_u OR nb.owner_user_id = :vis_u OR nb.id IS NULL)', [':vis_u' => (int)$actor['id']]];
}

const NOTES_PROPOSAL_SELECT =
    'SELECT p.*, u.username AS agent_username, tn.title AS target_note_title, tn.version AS current_target_version,
            tn.body_md AS target_body_md, tn.trashed_at AS target_trashed_at
     FROM proposals p
     LEFT JOIN users u ON u.id = p.created_by_user_id
     LEFT JOIN notes tn ON tn.id = p.target_note_id
     LEFT JOIN notebooks nb ON nb.id = COALESCE(tn.notebook_id, p.target_notebook_id)';

/**
 * Group a line diff into hunks with $context unchanged lines around each change.
 *
 * @return list<array{old_start:int,new_start:int,lines:list<array{op:string,old_line:?int,new_line:?int,text:string}>}>
 */
function notesProposalDiffHunks(string $old, string $new, int $context = 2): array
{
    $ops = notesComputeLineDiff($old, $new);
    $keep = array_fill(0, count($ops), false);
    foreach ($ops as $i => $op) {
        if ($op['op'] !== 'ctx') {
            for ($j = max(0, $i - $context); $j <= min(count($ops) - 1, $i + $context); $j++) {
                $keep[$j] = true;
            }
        }
    }
    $hunks = [];
    $cur = null;
    foreach ($ops as $i => $op) {
        if (!$keep[$i]) {
            $cur = null;
            continue;
        }
        if ($cur === null) {
            $hunks[] = ['old_start' => (int)($op['old_line'] ?? 0), 'new_start' => (int)($op['new_line'] ?? 0), 'lines' => []];
            $cur = count($hunks) - 1;
        }
        $hunks[$cur]['lines'][] = $op;
    }
    return $hunks;
}

/** @param array<string,mixed> $r @return array<string,mixed> */
function notesShapeProposal(PDO $pdo, array $r, bool $withDiff = true): array
{
    $tags = json_decode((string)$r['suggested_tags_json'], true);
    $targetId = $r['target_note_id'] === null ? null : (int)$r['target_note_id'];
    $current = $r['current_target_version'] === null ? null : (int)$r['current_target_version'];
    $base = $r['base_version'] === null ? null : (int)$r['base_version'];
    $kind = (string)$r['proposal_type'];
    $out = [
        'id' => (int)$r['id'],
        'kind' => $kind,
        'proposal_type' => $kind,
        'status' => $r['status'],
        'agent_user_id' => (int)$r['created_by_user_id'],
        'agent_username' => $r['agent_username'],
        'target_note_id' => $targetId,
        'target_note_title' => $r['target_note_title'],
        'target_notebook_id' => $r['target_notebook_id'] === null ? null : (int)$r['target_notebook_id'],
        'base_version' => $base,
        'current_target_version' => $current,
        'is_stale' => $r['status'] === 'pending' && $base !== null && $current !== null && $current !== $base,
        'proposed_title' => $r['proposed_title'],
        'proposed_body_md' => $r['proposed_body_md'],
        'proposed_tags' => is_array($tags) ? array_values($tags) : [],
        'rationale' => $r['rationale'],
        'source_type' => $r['source_type'],
        'source_label' => $r['source_ref'],
        'source_url' => $r['source_url'],
        'resolved_by_user_id' => $r['reviewed_by_user_id'] === null ? null : (int)$r['reviewed_by_user_id'],
        'resolved_at' => $r['reviewed_at'],
        'review_note' => $r['review_note'],
        'result_note_id' => $r['applied_note_id'] === null ? null : (int)$r['applied_note_id'],
        'created_at' => $r['created_at'],
        'updated_at' => $r['updated_at'],
    ];
    if ($withDiff && $kind !== 'capture' && $r['target_body_md'] !== null) {
        $old = (string)$r['target_body_md'];
        if ($base !== null && $current !== null && $base !== $current) {
            $rev = notesGetRevision((int)$targetId, $base, $pdo);
            $old = $rev !== null ? (string)$rev['body_md'] : $old;
        }
        $new = $kind === 'append'
            ? ($old === '' ? (string)$r['proposed_body_md'] : rtrim($old, "\n") . "\n\n" . $r['proposed_body_md'])
            : (string)$r['proposed_body_md'];
        $out['diff_hunks'] = notesProposalDiffHunks($old, $new);
    }
    return $out;
}

/** @return array<string,mixed> raw joined row visible to $actor */
function notesRequireProposalRow(PDO $pdo, array $actor, int $id): array
{
    [$vis, $visParams] = notesProposalVisibility($actor);
    $stmt = $pdo->prepare(NOTES_PROPOSAL_SELECT . ' WHERE p.id = :id' . $vis);
    $stmt->execute([':id' => $id] + $visParams);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        throw new NotesNotFoundException('proposal.not_found', 'Proposal not found.');
    }
    return $row;
}

/** @return list<string> */
function notesProposalNormalizeTags(mixed $tags): array
{
    if ($tags === null || $tags === '') {
        return [];
    }
    if (is_string($tags)) {
        $tags = preg_split('/[\s,]+/', trim($tags)) ?: [];
    }
    if (!is_array($tags) || count($tags) > 20) {
        throw new NotesValidationException('tags must be a list of at most 20 tags.', 'validation.invalid_tags');
    }
    $out = [];
    foreach ($tags as $t) {
        $t = is_string($t) ? mb_strtolower(ltrim(trim($t), '#')) : '';
        if ($t === '') {
            continue;
        }
        if (mb_strlen($t) > 64 || preg_match('~^[\p{L}\p{N}_][\p{L}\p{N}_\-]*(?:/[\p{L}\p{N}_][\p{L}\p{N}_\-]*)*$~u', $t) !== 1) {
            throw new NotesValidationException('Invalid tag.', 'validation.invalid_tags');
        }
        $out[$t] = true;
    }
    return array_map('strval', array_keys($out));
}

function notesProposalOptInt(mixed $v, string $field): ?int
{
    if ($v === null || $v === '') {
        return null;
    }
    if (!is_numeric($v) || (int)$v < 1) {
        throw new NotesValidationException("$field must be a positive integer.", 'validation.invalid_' . $field);
    }
    return (int)$v;
}

/**
 * Input: kind, title, body_md, tags, source_url, source_label, rationale, target_notebook_id, target_note_id.
 * Agents are checked against their policy (submit_proposal + capture_rate_limit) first.
 */
function notesSubmitProposal(PDO $pdo, array $actor, array $input): array
{
    $kind = (string)($input['kind'] ?? $input['proposal_type'] ?? '');
    if (!in_array($kind, NOTES_PROPOSAL_KINDS, true)) {
        throw new NotesValidationException('kind must be one of: ' . implode(', ', NOTES_PROPOSAL_KINDS) . '.', 'validation.invalid_kind');
    }
    $isAgent = ($actor['account_type'] ?? '') === 'agent';
    $title = notesCleanText($input['title'] ?? $input['proposed_title'] ?? '', 'title', 300);
    $body = $input['body_md'] ?? $input['proposed_body_md'] ?? '';
    if (!is_string($body) || strlen($body) > NOTES_MAX_BODY_BYTES) {
        throw new NotesValidationException('body_md must be a string of at most 1 MiB.', 'validation.invalid_body_md');
    }
    $tags = notesProposalNormalizeTags($input['tags'] ?? null);
    $rationale = notesCleanText($input['rationale'] ?? '', 'rationale', 2000);
    $label = notesCleanText($input['source_label'] ?? '', 'source_label', 500);
    $url = notesCleanText($input['source_url'] ?? '', 'source_url', 2000);
    if ($url !== '' && preg_match('#^https?://[^\s]+$#i', $url) !== 1) {
        throw new NotesValidationException('source_url must be an http(s) URL.', 'validation.invalid_source_url');
    }
    if (trim($body) === '') {
        throw new NotesValidationException('body_md is required.', 'validation.invalid_body_md');
    }
    $targetNoteId = notesProposalOptInt($input['target_note_id'] ?? null, 'target_note_id');
    $notebookId = notesProposalOptInt($input['target_notebook_id'] ?? null, 'target_notebook_id');

    $base = null;
    $policyNotebook = $notebookId;
    if ($kind === 'capture') {
        if ($title === '') {
            throw new NotesValidationException('title is required for a capture.', 'validation.invalid_title');
        }
        $targetNoteId = null;
        if ($notebookId !== null) {
            $isAgent ? notesRequireExists(notesGetNotebook($notebookId, $pdo), 'notebook.not_found', 'Notebook not found.')
                : notesRequireNotebookAccess($actor, $notebookId, $pdo);
        }
    } else {
        if ($targetNoteId === null) {
            throw new NotesValidationException('target_note_id is required for ' . $kind . ' proposals.', 'validation.invalid_target_note_id');
        }
        if ($isAgent) {
            $note = notesRequireExists(notesGetNote($targetNoteId, $pdo), 'note.not_found', 'Note not found.');
        } else {
            $note = notesRequireNoteAccess($actor, $targetNoteId, $pdo);
        }
        if ($note['trashed_at'] !== null) {
            throw new NotesStateException('note.trashed', 'Target note is in the trash.');
        }
        $base = $note['version'];
        $notebookId = $note['notebook_id'];
        $policyNotebook = $note['notebook_id'];
    }

    notesRequireAgentAction($pdo, $actor, 'submit_proposal', $policyNotebook);
    notesRequireAgentAction($pdo, $actor, 'capture_rate_limit', $policyNotebook);

    return notesTransaction($pdo, function () use ($pdo, $actor, $kind, $title, $body, $tags, $rationale, $label, $url, $targetNoteId, $notebookId, $base): array {
        $now = notesUtcNow();
        $pdo->prepare(
            'INSERT INTO proposals (proposal_type, status, target_note_id, target_notebook_id, base_version, proposed_title, proposed_body_md,
                rationale, suggested_tags_json, source_type, source_ref, source_url, created_by_user_id, created_at, updated_at)
             VALUES (:k, \'pending\', :tn, :tb, :bv, :t, :b, :r, :tags, :st, :sr, :su, :u, :now, :now)'
        )->execute([
            ':k' => $kind, ':tn' => $targetNoteId, ':tb' => $notebookId, ':bv' => $base, ':t' => $title, ':b' => $body, ':r' => $rationale,
            ':tags' => json_encode($tags), ':st' => notesResolveSourceType($actor, null), ':sr' => $label === '' ? null : $label,
            ':su' => $url === '' ? null : $url, ':u' => (int)$actor['id'], ':now' => $now,
        ]);
        $id = (int)$pdo->lastInsertId();
        notesEmitOutboxEvent($pdo, 'proposal.submitted', 'proposal', $id, [
            'proposal_id' => $id, 'kind' => $kind, 'target_note_id' => $targetNoteId, 'target_notebook_id' => $notebookId,
        ], (int)$actor['id']);
        notesAuditLog((int)$actor['id'], 'proposal.submit', 'proposal', $id, ['kind' => $kind, 'target_note_id' => $targetNoteId], null, $pdo);
        return notesShapeProposal($pdo, notesRequireProposalRow($pdo, $actor, $id));
    });
}

/** @template T @param T|null $v @return T */
function notesRequireExists(?array $v, string $code, string $message): array
{
    if ($v === null) {
        throw new NotesNotFoundException($code, $message);
    }
    return $v;
}

/**
 * Filters: status, kind, agent_user_id, target_note_id, limit (1..200, default 50), offset. Newest first.
 *
 * @return list<array<string,mixed>>
 */
function notesListProposals(PDO $pdo, array $actor, array $opts = []): array
{
    [$vis, $params] = notesProposalVisibility($actor);
    $where = '';
    if (!empty($opts['status'])) {
        if (!in_array($opts['status'], NOTES_PROPOSAL_STATUSES, true)) {
            throw new NotesValidationException('status must be one of: ' . implode(', ', NOTES_PROPOSAL_STATUSES) . '.', 'validation.invalid_status');
        }
        $where .= ' AND p.status = :status';
        $params[':status'] = $opts['status'];
    }
    $kind = $opts['kind'] ?? $opts['proposal_type'] ?? null;
    if (!empty($kind)) {
        if (!in_array($kind, NOTES_PROPOSAL_KINDS, true)) {
            throw new NotesValidationException('kind must be one of: ' . implode(', ', NOTES_PROPOSAL_KINDS) . '.', 'validation.invalid_kind');
        }
        $where .= ' AND p.proposal_type = :kind';
        $params[':kind'] = $kind;
    }
    foreach (['agent_user_id' => 'p.created_by_user_id', 'target_note_id' => 'p.target_note_id'] as $key => $col) {
        if (isset($opts[$key]) && $opts[$key] !== '') {
            $where .= " AND $col = :$key";
            $params[":$key"] = (int)$opts[$key];
        }
    }
    $limit = isset($opts['limit']) && is_numeric($opts['limit']) ? max(1, min(200, (int)$opts['limit'])) : 50;
    $offset = isset($opts['offset']) ? max(0, (int)$opts['offset']) : 0;
    $stmt = $pdo->prepare(NOTES_PROPOSAL_SELECT . ' WHERE 1=1' . $vis . $where . ' ORDER BY p.created_at DESC, p.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset);
    $stmt->execute($params);
    return array_map(fn(array $r): array => notesShapeProposal($pdo, $r), $stmt->fetchAll(PDO::FETCH_ASSOC));
}

function notesGetProposal(PDO $pdo, array $actor, int $id): array
{
    return notesShapeProposal($pdo, notesRequireProposalRow($pdo, $actor, $id));
}

/** @return array{pending:int,captures:int,edits:int} */
function notesGetPendingInboxBreakdown(PDO $pdo, array $actor): array
{
    [$vis, $params] = notesProposalVisibility($actor);
    $stmt = $pdo->prepare(
        'SELECT COALESCE(SUM(p.proposal_type = \'capture\'), 0) AS captures, COUNT(*) AS total FROM proposals p
         LEFT JOIN notes tn ON tn.id = p.target_note_id
         LEFT JOIN notebooks nb ON nb.id = COALESCE(tn.notebook_id, p.target_notebook_id)
         WHERE p.status = \'pending\'' . $vis
    );
    $stmt->execute($params);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    return ['pending' => (int)$r['total'], 'captures' => (int)$r['captures'], 'edits' => (int)$r['total'] - (int)$r['captures']];
}

function notesGetPendingInboxCount(PDO $pdo, array $actor): int
{
    return notesGetPendingInboxBreakdown($pdo, $actor)['pending'];
}

/** Load a visible, still-pending proposal row for a human reviewer. */
function notesRequirePendingForReview(PDO $pdo, array $actor, int $id): array
{
    notesProposalRequireHuman($actor);
    $row = notesRequireProposalRow($pdo, $actor, $id);
    if ($row['status'] !== 'pending') {
        throw new NotesStateException('proposal.not_pending', 'Proposal has already been ' . $row['status'] . '.');
    }
    return $row;
}

/**
 * Human review only. $overrides: title, body_md, notebook_id (capture), review_note, expected_version, force.
 * patch/summarize on a stale base_version throw NotesVersionConflictException (HTTP 409 + live note snapshot)
 * unless force=true or expected_version equals the note's current version.
 */
function notesAcceptProposal(PDO $pdo, array $actor, int $id, array $overrides = []): array
{
    return notesTransaction($pdo, function () use ($pdo, $actor, $id, $overrides): array {
        $row = notesRequirePendingForReview($pdo, $actor, $id);
        $uid = (int)$actor['id'];
        $kind = (string)$row['proposal_type'];
        foreach (['title', 'body_md', 'review_note'] as $f) {
            if (isset($overrides[$f]) && !is_string($overrides[$f])) {
                throw new NotesValidationException("$f must be a string.", 'validation.invalid_' . $f);
            }
        }
        $title = isset($overrides['title']) ? trim($overrides['title']) : (string)$row['proposed_title'];
        $body = $overrides['body_md'] ?? (string)$row['proposed_body_md'];
        $reviewNote = notesCleanText($overrides['review_note'] ?? '', 'review_note', 1000);

        if ($kind === 'capture') {
            $tags = json_decode((string)$row['suggested_tags_json'], true);
            $missing = array_values(array_diff(is_array($tags) ? $tags : [], notesExtractTags($body)));
            if ($missing !== []) {
                $body = rtrim($body, "\n") . "\n\n" . implode(' ', array_map(static fn(string $t): string => '#' . $t, $missing));
            }
            $data = ['title' => $title, 'body_md' => $body, 'source_type' => notesProposalNoteSource((string)$row['source_type']),
                'source_ref' => $row['source_ref'] ?? '', 'source_url' => $row['source_url'] ?? ''];
            $nb = notesProposalOptInt($overrides['notebook_id'] ?? null, 'notebook_id') ?? ($row['target_notebook_id'] === null ? null : (int)$row['target_notebook_id']);
            if ($nb !== null) {
                notesRequireNotebookAccess($actor, $nb, $pdo);
                $data['notebook_id'] = $nb;
            }
            $note = notesCreateNote($data, $uid, $pdo);
        } else {
            if ($row['target_note_id'] === null) {
                throw new NotesStateException('proposal.target_missing', 'The target note no longer exists.');
            }
            $noteId = (int)$row['target_note_id'];
            $summary = ucfirst($kind) . ' via proposal #' . $id;
            if ($kind === 'append') {
                $note = notesAppendToNote($noteId, $body, $uid, null, ['change_summary' => $summary], $pdo);
            } else {
                $current = notesRequireNote($noteId, $pdo);
                $force = filter_var($overrides['force'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $acked = isset($overrides['expected_version']) && is_numeric($overrides['expected_version']) && (int)$overrides['expected_version'] === $current['version'];
                if ($row['base_version'] !== null && (int)$row['base_version'] !== $current['version'] && !$force && !$acked) {
                    throw new NotesVersionConflictException($current, (int)$row['base_version']);
                }
                $fields = ['body_md' => $body, 'change_summary' => $summary];
                if ($title !== '') {
                    $fields['title'] = $title;
                }
                $note = notesUpdateNote($noteId, $fields, $uid, $current['version'], $pdo);
            }
        }

        $now = notesUtcNow();
        $pdo->prepare(
            'UPDATE proposals SET status = \'accepted\', reviewed_by_user_id = :u, reviewed_at = :t, applied_note_id = :n, review_note = :rn, updated_at = :t WHERE id = :id'
        )->execute([':u' => $uid, ':t' => $now, ':n' => $note['id'], ':rn' => $reviewNote, ':id' => $id]);
        notesEmitOutboxEvent($pdo, 'proposal.accepted', 'proposal', $id, ['proposal_id' => $id, 'kind' => $kind, 'result_note_id' => $note['id']], $uid);
        notesAuditLog($uid, 'proposal.accept', 'proposal', $id, ['kind' => $kind, 'result_note_id' => $note['id']], null, $pdo);
        return notesShapeProposal($pdo, notesRequireProposalRow($pdo, $actor, $id), false) + ['result_note' => $note];
    });
}

function notesProposalNoteSource(string $source): string
{
    return in_array($source, NOTES_SOURCE_TYPES, true) ? $source : 'agent';
}

function notesDismissProposal(PDO $pdo, array $actor, int $id, ?string $note = null): array
{
    return notesTransaction($pdo, function () use ($pdo, $actor, $id, $note): array {
        $row = notesRequirePendingForReview($pdo, $actor, $id);
        notesDismissRow($pdo, $actor, $row, notesCleanText($note ?? '', 'note', 1000));
        return notesShapeProposal($pdo, notesRequireProposalRow($pdo, $actor, $id), false);
    });
}

/** @param array<string,mixed> $row */
function notesDismissRow(PDO $pdo, array $actor, array $row, string $reviewNote): void
{
    $now = notesUtcNow();
    $id = (int)$row['id'];
    $pdo->prepare(
        'UPDATE proposals SET status = \'dismissed\', reviewed_by_user_id = :u, reviewed_at = :t, review_note = :rn, updated_at = :t WHERE id = :id AND status = \'pending\''
    )->execute([':u' => (int)$actor['id'], ':t' => $now, ':rn' => $reviewNote, ':id' => $id]);
    notesEmitOutboxEvent($pdo, 'proposal.dismissed', 'proposal', $id, ['proposal_id' => $id, 'kind' => $row['proposal_type']], (int)$actor['id']);
    notesAuditLog((int)$actor['id'], 'proposal.dismiss', 'proposal', $id, ['kind' => $row['proposal_type']], null, $pdo);
}

/**
 * LOCKED UX RULE (VISUAL-SPEC §6.4): every id must be a visible, pending `capture`. Otherwise the WHOLE request is
 * rejected (HTTP 422 bulk_capture_only, offending ids listed) and nothing is dismissed.
 *
 * @param list<mixed> $ids @return array{dismissed_count:int,ids:list<int>}
 */
function notesBulkDismissCaptures(PDO $pdo, array $actor, array $ids): array
{
    notesProposalRequireHuman($actor);
    $clean = [];
    foreach ($ids as $v) {
        if (!is_int($v) && !(is_string($v) && ctype_digit($v))) {
            throw new NotesValidationException('ids must be a list of proposal ids.', 'validation.invalid_ids');
        }
        $clean[(int)$v] = true;
    }
    $ids = array_keys($clean);
    if ($ids === [] || count($ids) > NOTES_PROPOSAL_BULK_MAX) {
        throw new NotesValidationException('ids must contain 1 to ' . NOTES_PROPOSAL_BULK_MAX . ' proposal ids.', 'validation.invalid_ids');
    }
    return notesTransaction($pdo, function () use ($pdo, $actor, $ids): array {
        [$vis, $visParams] = notesProposalVisibility($actor);
        $ph = implode(',', array_map(static fn(int $i): string => ':i' . $i, array_keys($ids)));
        $params = $visParams;
        foreach ($ids as $i => $v) {
            $params[':i' . $i] = $v;
        }
        $stmt = $pdo->prepare(NOTES_PROPOSAL_SELECT . ' WHERE p.id IN (' . $ph . ')' . $vis);
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[(int)$r['id']] = $r;
        }
        $bad = [];
        foreach ($ids as $v) {
            if (!isset($rows[$v]) || $rows[$v]['status'] !== 'pending' || $rows[$v]['proposal_type'] !== 'capture') {
                $bad[] = $v;
            }
        }
        if ($bad !== []) {
            throw new NotesBulkCaptureOnlyException($bad);
        }
        foreach ($ids as $v) {
            notesDismissRow($pdo, $actor, $rows[$v], 'Bulk dismissed');
        }
        notesAuditLog((int)$actor['id'], 'proposal.bulk_dismiss', 'proposal', null, ['ids' => $ids], null, $pdo);
        return ['dismissed_count' => count($ids), 'ids' => $ids];
    });
}
