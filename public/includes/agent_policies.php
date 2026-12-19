<?php
// Sanctum Notes - 5-level agent policy engine & enforcement (P3-1).
//
// Levels (least -> most permissive; docs/VISUAL-SPEC.md §8):
//   search_snippets_only(1) < read_full(2) < inbox_capture(3, default) < append_and_create(4) < full_manage(5)
// Resolution: exact notebook override, else global row (notebook_id IS NULL), else inbox_capture.
// Human accounts are never restricted by this engine.

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/notebooks.php';

const NOTES_POLICY_DEFAULT_LEVEL = 'inbox_capture';
const NOTES_POLICY_DEFAULT_MAX_CAPTURES = 60;
const NOTES_POLICY_ACTIONS = [
    'search', 'read_note', 'read_revisions', 'submit_proposal', 'create_note',
    'append_note', 'update_note', 'delete_note', 'share_note', 'capture_rate_limit',
];

/** Minimum level rank for each action. */
const NOTES_POLICY_ACTION_RANK = [
    'search' => 1, 'read_note' => 2, 'read_revisions' => 2, 'submit_proposal' => 3,
    'capture_rate_limit' => 3, 'create_note' => 4, 'append_note' => 4,
    'update_note' => 5, 'delete_note' => 5, 'share_note' => 5,
];

/** HTTP 403 raised when the effective policy forbids an action. $errorCode is e.g. policy.snippets_only. */
class NotesPolicyDeniedException extends NotesDomainException
{
    /** @param array<string,mixed> $decision */
    public function __construct(string $errorCode, string $message, public array $decision = [])
    {
        parent::__construct($errorCode, $message, 403);
    }
}

/** @return array<string,array{level:string,rank:int,label:string,sentence:string}> keyed by level, ordered by rank */
function notesAgentPolicyLevels(): array
{
    $defs = [
        ['search_snippets_only', 'Snippets Only', 'Can run full-text search and see titles, tags, and short snippets; never sees full note bodies.'],
        ['read_full', 'Read Full', 'Can search and read full notes, backlinks, and revision history in scope; cannot submit or edit anything.'],
        ['inbox_capture', 'Capture & Propose', 'Can search, read, and send captures and suggested edits to your Inbox; never changes a note on its own.'],
        ['append_and_create', 'Create & Append', 'Can create notes and append to Today or notes in scope without asking; overwrites and deletes still go to Inbox.'],
        ['full_manage', 'Full Manage', 'Can create, edit, and organize notes in scope directly; every change is versioned in History and audit-logged.'],
    ];
    $out = [];
    foreach ($defs as $i => [$level, $label, $sentence]) {
        $out[$level] = [
            'level' => $level, 'rank' => $i + 1, 'label' => $label, 'sentence' => $sentence,
            'is_default' => $level === NOTES_POLICY_DEFAULT_LEVEL,
        ];
    }
    return $out;
}

function notesPolicyRank(string $level): int
{
    return notesAgentPolicyLevels()[$level]['rank'] ?? 0;
}

/** @param array<string,mixed> $r @return array<string,mixed> */
function notesFormatAgentPolicy(array $r): array
{
    $meta = notesAgentPolicyLevels()[$r['level']];
    return [
        'id' => (int)$r['id'],
        'agent_user_id' => (int)$r['agent_user_id'],
        'notebook_id' => $r['notebook_id'] === null ? null : (int)$r['notebook_id'],
        'level' => $r['level'],
        'rank' => $meta['rank'],
        'label' => $meta['label'],
        'sentence' => $meta['sentence'],
        'max_captures_per_hour' => (int)$r['max_captures_per_hour'],
        'allow_public_share' => (bool)$r['allow_public_share'],
        'created_at' => $r['created_at'],
        'updated_at' => $r['updated_at'],
    ];
}

function notesPolicyActorIsAdmin(array $actor): bool
{
    return ($actor['role'] ?? '') === 'admin' && ($actor['account_type'] ?? '') === 'human';
}

function notesPolicyRequireAdmin(array $actor): void
{
    if (!notesPolicyActorIsAdmin($actor)) {
        throw new NotesDomainException('auth.forbidden', 'Administrator access required.', 403);
    }
}

/**
 * Effective policy for (agent, notebook): notebook override > global row > safe fallback (inbox_capture).
 * `source` is 'notebook' | 'global' | 'default'.
 *
 * @return array<string,mixed>
 */
function notesResolveAgentPolicy(PDO $pdo, int $agentUserId, ?int $notebookId = null): array
{
    $row = false;
    if ($notebookId !== null) {
        $stmt = $pdo->prepare('SELECT * FROM agent_policies WHERE agent_user_id = :a AND notebook_id = :n');
        $stmt->execute([':a' => $agentUserId, ':n' => $notebookId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            return notesFormatAgentPolicy($row) + ['source' => 'notebook'];
        }
    }
    $stmt = $pdo->prepare('SELECT * FROM agent_policies WHERE agent_user_id = :a AND notebook_id IS NULL');
    $stmt->execute([':a' => $agentUserId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row !== false) {
        return notesFormatAgentPolicy($row) + ['source' => 'global'];
    }
    $meta = notesAgentPolicyLevels()[NOTES_POLICY_DEFAULT_LEVEL];
    return [
        'id' => null, 'agent_user_id' => $agentUserId, 'notebook_id' => null,
        'level' => $meta['level'], 'rank' => $meta['rank'], 'label' => $meta['label'], 'sentence' => $meta['sentence'],
        'max_captures_per_hour' => NOTES_POLICY_DEFAULT_MAX_CAPTURES, 'allow_public_share' => false,
        'created_at' => null, 'updated_at' => null, 'source' => 'default',
    ];
}

function notesPolicyGetRow(PDO $pdo, int $agentUserId, ?int $notebookId): ?array
{
    // Mirrors the unique index on (agent_user_id, COALESCE(notebook_id, 0)); NULL needs IS NULL, not a bound 0.
    $stmt = $pdo->prepare(
        'SELECT * FROM agent_policies WHERE agent_user_id = :a AND ' . ($notebookId === null ? 'notebook_id IS NULL' : 'notebook_id = :n')
    );
    $stmt->execute($notebookId === null ? [':a' => $agentUserId] : [':a' => $agentUserId, ':n' => $notebookId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function notesPolicyCaptureLimit(mixed $v): int
{
    if (is_bool($v) || !is_numeric($v) || (int)$v != $v || (int)$v < 0 || (int)$v > 100000) {
        throw new NotesValidationException('max_captures_per_hour must be an integer between 0 and 100000.', 'validation.invalid_max_captures');
    }
    return (int)$v;
}

/** Idempotent upsert; human admin only. $opts: max_captures_per_hour, allow_public_share. */
function notesSetAgentPolicy(PDO $pdo, array $actor, int $agentUserId, string $level, ?int $notebookId = null, array $opts = []): array
{
    notesPolicyRequireAdmin($actor);
    if (!isset(notesAgentPolicyLevels()[$level])) {
        throw new NotesValidationException('level must be one of: ' . implode(', ', array_keys(notesAgentPolicyLevels())) . '.', 'validation.invalid_level');
    }
    $agent = notesGetUserById($agentUserId, $pdo);
    if ($agent === null || ($agent['account_type'] ?? '') !== 'agent') {
        throw new NotesNotFoundException('agent.not_found', 'Agent account not found.');
    }
    if ($notebookId !== null && notesGetNotebook($notebookId, $pdo) === null) {
        throw new NotesNotFoundException('notebook.not_found', 'Notebook not found.');
    }
    $share = null;
    if (array_key_exists('allow_public_share', $opts) && $opts['allow_public_share'] !== null) {
        $share = filter_var($opts['allow_public_share'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($share === null) {
            throw new NotesValidationException('allow_public_share must be a boolean.', 'validation.invalid_allow_public_share');
        }
    }
    $max = array_key_exists('max_captures_per_hour', $opts) && $opts['max_captures_per_hour'] !== null
        ? notesPolicyCaptureLimit($opts['max_captures_per_hour']) : null;

    return notesTransaction($pdo, function () use ($pdo, $actor, $agentUserId, $level, $notebookId, $share, $max): array {
        $now = notesUtcNow();
        $existing = notesPolicyGetRow($pdo, $agentUserId, $notebookId);
        if ($existing === null) {
            $pdo->prepare(
                'INSERT INTO agent_policies (agent_user_id, notebook_id, level, max_captures_per_hour, allow_public_share, created_at, updated_at)
                 VALUES (:a, :n, :l, :m, :s, :t, :t)'
            )->execute([
                ':a' => $agentUserId, ':n' => $notebookId, ':l' => $level,
                ':m' => $max ?? NOTES_POLICY_DEFAULT_MAX_CAPTURES, ':s' => $share ? 1 : 0, ':t' => $now,
            ]);
            $id = (int)$pdo->lastInsertId();
            $previous = null;
        } else {
            $id = (int)$existing['id'];
            $previous = $existing['level'];
            $pdo->prepare('UPDATE agent_policies SET level = :l, max_captures_per_hour = :m, allow_public_share = :s, updated_at = :t WHERE id = :id')
                ->execute([
                    ':l' => $level, ':m' => $max ?? (int)$existing['max_captures_per_hour'],
                    ':s' => $share === null ? (int)$existing['allow_public_share'] : ($share ? 1 : 0),
                    ':t' => $now, ':id' => $id,
                ]);
        }
        $row = $pdo->query('SELECT * FROM agent_policies WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
        $policy = notesFormatAgentPolicy($row);
        notesAuditLog((int)$actor['id'], 'agent_policy.set', 'agent_policy', $id, [
            'agent_user_id' => $agentUserId, 'notebook_id' => $notebookId, 'level' => $level, 'previous_level' => $previous,
            'max_captures_per_hour' => $policy['max_captures_per_hour'], 'allow_public_share' => $policy['allow_public_share'],
        ], null, $pdo);
        return $policy;
    });
}

/**
 * Admins see everything (optionally for one agent); an agent sees only its own rows.
 *
 * @return list<array<string,mixed>>
 */
function notesListAgentPolicies(PDO $pdo, array $actor, ?int $agentUserId = null): array
{
    if (!notesPolicyActorIsAdmin($actor)) {
        if (($actor['account_type'] ?? '') !== 'agent' || ($agentUserId !== null && $agentUserId !== (int)$actor['id'])) {
            throw new NotesDomainException('auth.forbidden', 'Administrator access required.', 403);
        }
        $agentUserId = (int)$actor['id'];
    }
    $stmt = $pdo->prepare(
        'SELECT * FROM agent_policies' . ($agentUserId !== null ? ' WHERE agent_user_id = :a' : '')
        . ' ORDER BY agent_user_id ASC, notebook_id IS NOT NULL ASC, notebook_id ASC, id ASC'
    );
    $stmt->execute($agentUserId !== null ? [':a' => $agentUserId] : []);
    return array_map('notesFormatAgentPolicy', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/** Human admin only. Notebook overrides are removed; the global row is reset to inbox_capture defaults instead. */
function notesDeleteAgentPolicy(PDO $pdo, array $actor, int $policyId): void
{
    notesPolicyRequireAdmin($actor);
    notesTransaction($pdo, function () use ($pdo, $actor, $policyId): void {
        $stmt = $pdo->prepare('SELECT * FROM agent_policies WHERE id = :id');
        $stmt->execute([':id' => $policyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new NotesNotFoundException('agent_policy.not_found', 'Agent policy not found.');
        }
        $details = ['agent_user_id' => (int)$row['agent_user_id'], 'notebook_id' => $row['notebook_id'] === null ? null : (int)$row['notebook_id'], 'level' => $row['level']];
        if ($row['notebook_id'] === null) {
            $pdo->prepare('UPDATE agent_policies SET level = :l, max_captures_per_hour = :m, allow_public_share = 0, updated_at = :t WHERE id = :id')
                ->execute([':l' => NOTES_POLICY_DEFAULT_LEVEL, ':m' => NOTES_POLICY_DEFAULT_MAX_CAPTURES, ':t' => notesUtcNow(), ':id' => $policyId]);
            $details['reset_to'] = NOTES_POLICY_DEFAULT_LEVEL;
        } else {
            $pdo->prepare('DELETE FROM agent_policies WHERE id = :id')->execute([':id' => $policyId]);
        }
        notesAuditLog((int)$actor['id'], 'agent_policy.delete', 'agent_policy', $policyId, $details, null, $pdo);
    });
}

function notesCountRecentCaptures(PDO $pdo, int $agentUserId): int
{
    $since = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-60 minutes')->format('Y-m-d\TH:i:s\Z');
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM proposals WHERE created_by_user_id = :u AND created_at >= :since');
    $stmt->execute([':u' => $agentUserId, ':since' => $since]);
    return (int)$stmt->fetchColumn();
}

/**
 * Decide whether $user may perform $action. Never throws for a denial.
 *
 * @return array{allowed:bool,reason:string,action:string,level:?string,required_level:?string,error_code:?string,notebook_id:?int,source:?string}
 */
function notesCheckAgentAction(PDO $pdo, array $user, string $action, ?int $notebookId = null): array
{
    if (!in_array($action, NOTES_POLICY_ACTIONS, true)) {
        throw new NotesValidationException('Unknown action. Use one of: ' . implode(', ', NOTES_POLICY_ACTIONS) . '.', 'validation.invalid_action');
    }
    $base = ['action' => $action, 'notebook_id' => $notebookId];
    if (($user['account_type'] ?? '') !== 'agent') {
        return $base + ['allowed' => true, 'reason' => 'human', 'level' => null, 'required_level' => null, 'error_code' => null, 'source' => null];
    }
    $policy = notesResolveAgentPolicy($pdo, (int)$user['id'], $notebookId);
    $levels = array_keys(notesAgentPolicyLevels());
    $needRank = NOTES_POLICY_ACTION_RANK[$action];
    $out = $base + ['level' => $policy['level'], 'required_level' => $levels[$needRank - 1], 'source' => $policy['source']];
    $deny = fn(string $code, string $reason): array => $out + ['allowed' => false, 'reason' => $reason, 'error_code' => $code];

    if ($policy['rank'] < $needRank) {
        if ($action === 'share_note') {
            return $deny('policy.share_forbidden', 'This agent may not create public share links.');
        }
        if ($policy['rank'] === 1) {
            return $deny('policy.snippets_only', 'This agent may only search titles, tags and snippets.');
        }
        if ($policy['rank'] === 2) {
            return $deny('policy.read_only', 'This agent is read-only.');
        }
        return $deny('policy.requires_proposal', 'This agent must submit a proposal to the Inbox instead.');
    }
    if ($action === 'share_note' && !$policy['allow_public_share']) {
        return $deny('policy.share_forbidden', 'This agent may not create public share links.');
    }
    if ($action === 'capture_rate_limit') {
        $used = notesCountRecentCaptures($pdo, (int)$user['id']);
        if ($used >= $policy['max_captures_per_hour']) {
            return $deny('policy.rate_limited', 'Capture limit of ' . $policy['max_captures_per_hour'] . ' per hour reached.') + ['captures_last_hour' => $used];
        }
    }
    return $out + ['allowed' => true, 'reason' => 'policy', 'error_code' => null];
}

/** @return array<string,mixed> the allowed decision; throws NotesPolicyDeniedException (HTTP 403) otherwise. */
function notesRequireAgentAction(PDO $pdo, array $user, string $action, ?int $notebookId = null): array
{
    $d = notesCheckAgentAction($pdo, $user, $action, $notebookId);
    if (!$d['allowed']) {
        throw new NotesPolicyDeniedException((string)$d['error_code'], (string)$d['reason'], $d);
    }
    return $d;
}

/** Enforcement entry point for endpoints (alias of notesRequireAgentAction). */
function notesEnforceAgentAccess(PDO $pdo, array $user, string $action, ?int $notebookId = null): array
{
    return notesRequireAgentAction($pdo, $user, $action, $notebookId);
}

/**
 * For search_snippets_only, reduce a note to id/title/notebook_id/tags/updated_at + a snippet (<= 160 chars)
 * and drop every other field (notably body_md). Other levels pass the note through unchanged.
 *
 * @param array<string,mixed> $note @return array<string,mixed>
 */
function notesRedactNoteForPolicy(array $note, string $level): array
{
    if ($level !== 'search_snippets_only') {
        return $note;
    }
    $snippet = (string)($note['snippet'] ?? $note['body_md'] ?? '');
    $snippet = preg_replace('/\s+/u', ' ', trim(strip_tags($snippet))) ?? '';
    if (mb_strlen($snippet) > 160) {
        $snippet = rtrim(mb_substr($snippet, 0, 159)) . '…';
    }
    return [
        'id' => isset($note['id']) ? (int)$note['id'] : null,
        'title' => $note['title'] ?? '',
        'notebook_id' => isset($note['notebook_id']) ? (int)$note['notebook_id'] : null,
        'tags' => array_values((array)($note['tags'] ?? [])),
        'updated_at' => $note['updated_at'] ?? null,
        'snippet' => $snippet,
    ];
}
