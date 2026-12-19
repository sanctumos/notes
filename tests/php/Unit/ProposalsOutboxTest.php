<?php
declare(strict_types=1);

namespace SanctumNotes\Tests\Unit;

use PDO;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use SanctumNotes\Tests\TestCase;

// Separate processes: NotesCrudTest defines its own stub notesEmitOutboxEvent() which would collide with outbox.php.
#[RunTestsInSeparateProcesses]
final class ProposalsOutboxTest extends TestCase
{
    private PDO $db;
    private array $admin;
    private array $alice;
    private array $bot;
    private array $nb;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__notes_test_mode'] = true;
        $_SERVER = ['REQUEST_METHOD' => 'GET'];
        require_once __DIR__ . '/../../../public/includes/api_auth.php';
        require_once __DIR__ . '/../../../public/includes/proposals.php';
        $this->db = $this->memDb();
        $GLOBALS['__notes_db'] = $this->db;
        $this->admin = notesCreateUser(['username' => 'admin', 'email' => 'ad@example.com', 'password' => 'password-123', 'role' => 'admin'], $this->db);
        $this->alice = notesCreateUser(['username' => 'alice', 'email' => 'a@example.com', 'password' => 'password-123'], $this->db);
        $this->bot = notesCreateUser(['username' => 'bot', 'email' => 'b@example.com', 'password' => 'password-123', 'account_type' => 'agent'], $this->db);
        $this->nb = notesCreateNotebook(['name' => 'Work'], $this->alice['id'], $this->db);
    }

    protected function tearDown(): void
    {
        putenv('NOTES_ALLOW_LOCAL_WEBHOOKS');
        unset($GLOBALS['__notes_test_mode']);
        $_SERVER = [];
        parent::tearDown();
    }

    private function note(string $body = "line one\nline two\n"): array
    {
        return notesCreateNote(['title' => 'Target', 'body_md' => $body, 'notebook_id' => $this->nb['id']], $this->alice['id'], $this->db);
    }

    private function submit(string $kind, array $extra = [], ?array $actor = null): array
    {
        return notesSubmitProposal($this->db, $actor ?? $this->bot, $extra + ['kind' => $kind, 'title' => 'T', 'body_md' => 'Body text']);
    }

    private function events(string $type): array
    {
        return array_values(array_filter(notesListOutboxEvents($this->db, $this->admin), fn($e) => $e['event_type'] === $type));
    }

    // ---- proposals ----------------------------------------------------------------------

    public function testCaptureSubmitAcceptCreatesNote(): void
    {
        $p = $this->submit('capture', ['tags' => '#Research, ideas', 'source_url' => 'https://example.com/a', 'source_label' => 'Web', 'rationale' => 'why', 'target_notebook_id' => $this->nb['id']]);
        $this->assertSame('pending', $p['status']);
        $this->assertSame(['research', 'ideas'], $p['proposed_tags']);
        $this->assertSame('bot', $p['agent_username']);
        $this->assertSame(1, notesGetPendingInboxCount($this->db, $this->alice));
        $this->assertSame(['pending' => 1, 'captures' => 1, 'edits' => 0], notesGetPendingInboxBreakdown($this->db, $this->alice));
        $this->assertCount(1, $this->events('proposal.submitted'));

        $r = notesAcceptProposal($this->db, $this->alice, $p['id'], ['title' => 'Edited', 'review_note' => 'ok']);
        $this->assertSame('accepted', $r['status']);
        $this->assertSame($this->alice['id'], $r['resolved_by_user_id']);
        $this->assertSame('Edited', $r['result_note']['title']);
        $this->assertSame('agent', $r['result_note']['source_type']);
        $this->assertSame($this->nb['id'], $r['result_note']['notebook_id']);
        $this->assertStringContainsString('#research #ideas', $r['result_note']['body_md']);
        $this->assertSame($r['result_note']['id'], $r['result_note_id']);
        $this->assertCount(1, $this->events('proposal.accepted'));
        $this->assertSame(0, notesGetPendingInboxCount($this->db, $this->alice));

        $this->expectException(\NotesStateException::class);
        notesAcceptProposal($this->db, $this->alice, $p['id']);
    }

    public function testCaptureAcceptDefaultNotebookAndBodyOverride(): void
    {
        $p = $this->submit('capture');
        $r = notesAcceptProposal($this->db, $this->alice, $p['id'], ['body_md' => 'Rewritten', 'notebook_id' => $this->nb['id']]);
        $this->assertSame('Rewritten', $r['result_note']['body_md']);
        $p2 = $this->submit('capture');
        $r2 = notesAcceptProposal($this->db, $this->alice, $p2['id']);
        $this->assertNotSame($this->nb['id'], $r2['result_note']['notebook_id']);
    }

    public function testAppendProposalCreatesRevision(): void
    {
        $n = $this->note();
        $p = $this->submit('append', ['target_note_id' => $n['id'], 'body_md' => 'Added line']);
        $this->assertSame(1, $p['base_version']);
        $this->assertSame('Target', $p['target_note_title']);
        $this->assertNotEmpty($p['diff_hunks']);
        $r = notesAcceptProposal($this->db, $this->alice, $p['id']);
        $this->assertSame(2, $r['result_note']['version']);
        $this->assertStringEndsWith("Added line", $r['result_note']['body_md']);
        $this->assertCount(2, notesListRevisions($n['id'], 10, 0, false, $this->db));
        // append tolerates a stale base: bump version then accept a second append.
        $p2 = $this->submit('append', ['target_note_id' => $n['id'], 'body_md' => 'More']);
        notesUpdateNote($n['id'], ['title' => 'Renamed'], $this->alice['id'], null, $this->db);
        $this->assertTrue(notesGetProposal($this->db, $this->alice, $p2['id'])['is_stale']);
        $this->assertSame('accepted', notesAcceptProposal($this->db, $this->alice, $p2['id'])['status']);
    }

    public function testPatchStaleConflictForceAndExpectedVersion(): void
    {
        $n = $this->note();
        $p = $this->submit('patch', ['target_note_id' => $n['id'], 'title' => 'Patched', 'body_md' => "line one\nline 2 patched\n"]);
        $this->assertSame([], array_filter([$p['is_stale']]));
        $hunk = $p['diff_hunks'][0]['lines'];
        $this->assertContains('add', array_column($hunk, 'op'));
        $this->assertContains('del', array_column($hunk, 'op'));

        notesUpdateNote($n['id'], ['body_md' => "line one\nline two\nline three\n"], $this->bob(), null, $this->db);
        $live = notesGetProposal($this->db, $this->alice, $p['id']);
        $this->assertTrue($live['is_stale']);
        $this->assertSame(2, $live['current_target_version']);
        $this->assertNotEmpty($live['diff_hunks']); // diffed against the base revision

        try {
            notesAcceptProposal($this->db, $this->alice, $p['id']);
            $this->fail('expected 409');
        } catch (\NotesVersionConflictException $e) {
            $this->assertSame(409, $e->httpStatus);
            $this->assertSame(2, $e->currentNote['version']);
            $this->assertSame(1, $e->expectedVersion);
        }
        $this->assertSame('pending', notesGetProposal($this->db, $this->alice, $p['id'])['status']);
        // wrong expected_version still conflicts
        try {
            notesAcceptProposal($this->db, $this->alice, $p['id'], ['expected_version' => 1]);
            $this->fail('expected 409');
        } catch (\NotesVersionConflictException) {
            $this->addToAssertionCount(1);
        }
        $r = notesAcceptProposal($this->db, $this->alice, $p['id'], ['expected_version' => 2]);
        $this->assertSame(3, $r['result_note']['version']);
        $this->assertSame('Patched', $r['result_note']['title']);

        // force path
        $p2 = $this->submit('summarize', ['target_note_id' => $n['id'], 'title' => '', 'body_md' => 'Short summary']);
        notesUpdateNote($n['id'], ['body_md' => 'changed'], $this->bob(), null, $this->db);
        $r2 = notesAcceptProposal($this->db, $this->alice, $p2['id'], ['force' => true]);
        $this->assertSame('Short summary', $r2['result_note']['body_md']);
        $this->assertSame('Patched', $r2['result_note']['title']);
    }

    private function bob(): int
    {
        return $this->alice['id'];
    }

    public function testSummarizeFreshAcceptAndTargetMissing(): void
    {
        $n = $this->note();
        $p = $this->submit('summarize', ['target_note_id' => $n['id'], 'body_md' => 'TL;DR']);
        $this->assertSame('TL;DR', notesAcceptProposal($this->db, $this->alice, $p['id'])['result_note']['body_md']);

        $n2 = $this->note();
        $p2 = $this->submit('patch', ['target_note_id' => $n2['id'], 'body_md' => 'x']);
        $this->db->exec('PRAGMA foreign_keys = OFF');
        $this->db->exec('UPDATE proposals SET target_note_id = NULL WHERE id = ' . $p2['id']);
        $this->expectException(\NotesStateException::class);
        notesAcceptProposal($this->db, $this->admin, $p2['id']);
    }

    public function testValidation(): void
    {
        $bad = [
            ['kind' => 'nope', 'title' => 'T', 'body_md' => 'b'],
            ['kind' => 'capture', 'title' => '', 'body_md' => 'b'],
            ['kind' => 'capture', 'title' => 'T', 'body_md' => '  '],
            ['kind' => 'capture', 'title' => 'T', 'body_md' => ['x']],
            ['kind' => 'capture', 'title' => 'T', 'body_md' => 'b', 'source_url' => 'ftp://x'],
            ['kind' => 'capture', 'title' => 'T', 'body_md' => 'b', 'tags' => 'bad tag!'],
            ['kind' => 'capture', 'title' => 'T', 'body_md' => 'b', 'tags' => 'a/'],
            ['kind' => 'capture', 'title' => 'T', 'body_md' => 'b', 'tags' => 5],
            ['kind' => 'capture', 'title' => 'T', 'body_md' => 'b', 'target_notebook_id' => 'x'],
            ['kind' => 'patch', 'title' => 'T', 'body_md' => 'b'],
        ];
        foreach ($bad as $i => $in) {
            try {
                notesSubmitProposal($this->db, $this->alice, $in);
                $this->fail("case $i accepted");
            } catch (\NotesValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach ([['target_notebook_id' => 9999], ['kind' => 'append', 'target_note_id' => 9999]] as $in) {
            foreach ([$this->alice, $this->bot] as $actor) {
                try {
                    notesSubmitProposal($this->db, $actor, $in + ['kind' => 'capture', 'title' => 'T', 'body_md' => 'b']);
                    $this->fail('accepted');
                } catch (\NotesNotFoundException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
        $n = $this->note();
        notesTrashNote($n['id'], $this->alice['id'], $this->db);
        $this->expectException(\NotesStateException::class);
        $this->submit('append', ['target_note_id' => $n['id']]);
    }

    public function testHumanSubmitsAndAccessRules(): void
    {
        $p = $this->submit('capture', ['target_notebook_id' => $this->nb['id']], $this->alice);
        $this->assertSame('human', $p['source_type']);
        // another human cannot target alice's notebook / see her proposal
        $carol = notesCreateUser(['username' => 'carol', 'email' => 'c@example.com', 'password' => 'password-123'], $this->db);
        try {
            $this->submit('capture', ['target_notebook_id' => $this->nb['id']], $carol);
            $this->fail('accepted');
        } catch (\NotesNotFoundException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame([], notesListProposals($this->db, $carol));
        $this->assertSame(0, notesGetPendingInboxCount($this->db, $carol));
        $this->assertCount(1, notesListProposals($this->db, $this->admin));
        $this->expectException(\NotesNotFoundException::class);
        notesGetProposal($this->db, $carol, $p['id']);
    }

    public function testAgentCannotReviewAndSeesOnlyOwn(): void
    {
        $p = $this->submit('capture');
        foreach (['notesAcceptProposal', 'notesDismissProposal'] as $fn) {
            try {
                $fn($this->db, $this->bot, $p['id']);
                $this->fail('agent reviewed');
            } catch (\NotesDomainException $e) {
                $this->assertSame('auth.human_required', $e->errorCode);
            }
        }
        try {
            notesBulkDismissCaptures($this->db, $this->bot, [$p['id']]);
            $this->fail('agent bulk');
        } catch (\NotesDomainException $e) {
            $this->assertSame(403, $e->httpStatus);
        }
        $bot2 = notesCreateUser(['username' => 'bot2', 'email' => 'b2@example.com', 'password' => 'password-123', 'account_type' => 'agent'], $this->db);
        $this->assertCount(1, notesListProposals($this->db, $this->bot));
        $this->assertCount(0, notesListProposals($this->db, $bot2));
    }

    public function testAgentPolicyAndRateLimit(): void
    {
        notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'read_full');
        try {
            $this->submit('capture');
            $this->fail('policy not enforced');
        } catch (\NotesPolicyDeniedException $e) {
            $this->assertSame('policy.read_only', $e->errorCode);
        }
        notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'inbox_capture', null, ['max_captures_per_hour' => 2]);
        $this->submit('capture');
        $this->submit('capture');
        try {
            $this->submit('capture');
            $this->fail('rate limit not enforced');
        } catch (\NotesPolicyDeniedException $e) {
            $this->assertSame('policy.rate_limited', $e->errorCode);
        }
        $this->assertCount(2, notesListProposals($this->db, $this->admin));
    }

    public function testDismissAndListFilters(): void
    {
        $n = $this->note();
        $a = $this->submit('capture');
        $b = $this->submit('patch', ['target_note_id' => $n['id']]);
        $d = notesDismissProposal($this->db, $this->alice, $a['id'], 'not useful');
        $this->assertSame('dismissed', $d['status']);
        $this->assertSame('not useful', $d['review_note']);
        $this->assertCount(1, $this->events('proposal.dismissed'));
        $this->assertCount(1, notesListProposals($this->db, $this->admin, ['status' => 'pending']));
        $this->assertCount(1, notesListProposals($this->db, $this->admin, ['kind' => 'patch']));
        $this->assertCount(1, notesListProposals($this->db, $this->admin, ['proposal_type' => 'capture']));
        $this->assertCount(1, notesListProposals($this->db, $this->admin, ['target_note_id' => $n['id']]));
        $this->assertCount(2, notesListProposals($this->db, $this->admin, ['agent_user_id' => $this->bot['id'], 'limit' => 1000]));
        $this->assertCount(1, notesListProposals($this->db, $this->admin, ['limit' => 1, 'offset' => 1]));
        foreach ([['status' => 'zzz'], ['kind' => 'zzz']] as $o) {
            try {
                notesListProposals($this->db, $this->admin, $o);
                $this->fail('accepted');
            } catch (\NotesValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\NotesStateException::class);
        notesDismissProposal($this->db, $this->alice, $a['id']);
    }

    public function testBulkDismissCapturesOnlyAndAtomic(): void
    {
        $n = $this->note();
        $c1 = $this->submit('capture');
        $c2 = $this->submit('capture');
        $patch = $this->submit('patch', ['target_note_id' => $n['id']]);
        $append = $this->submit('append', ['target_note_id' => $n['id']]);
        $done = $this->submit('capture');
        notesDismissProposal($this->db, $this->alice, $done['id']);

        foreach ([[$c1['id'], $c2['id'], $patch['id'], $append['id']], [$c1['id'], 99999], [$c1['id'], $done['id']]] as $ids) {
            try {
                notesBulkDismissCaptures($this->db, $this->alice, $ids);
                $this->fail('mixed request accepted');
            } catch (\NotesBulkCaptureOnlyException $e) {
                $this->assertSame(422, $e->httpStatus);
                $this->assertSame('bulk_capture_only', $e->errorCode);
                $this->assertNotEmpty($e->offendingIds);
            }
        }
        try {
            notesBulkDismissCaptures($this->db, $this->alice, [$c1['id'], $patch['id'], $append['id']]);
        } catch (\NotesBulkCaptureOnlyException $e) {
            $this->assertSame([$patch['id'], $append['id']], $e->offendingIds);
        }
        // atomic: nothing was dismissed
        $this->assertSame(4, notesGetPendingInboxCount($this->db, $this->alice));
        $this->assertSame('pending', notesGetProposal($this->db, $this->alice, $c1['id'])['status']);

        $r = notesBulkDismissCaptures($this->db, $this->alice, [$c1['id'], (string)$c2['id'], $c1['id']]);
        $this->assertSame(2, $r['dismissed_count']);
        $this->assertSame([$c1['id'], $c2['id']], $r['ids']);
        $this->assertSame(2, notesGetPendingInboxCount($this->db, $this->alice));
        $this->assertCount(3, $this->events('proposal.dismissed'));

        foreach ([[], ['x'], range(1, 101), [1.5]] as $bad) {
            try {
                notesBulkDismissCaptures($this->db, $this->alice, $bad);
                $this->fail('accepted');
            } catch (\NotesValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ---- outbox -------------------------------------------------------------------------

    public function testOutboxEmitListAck(): void
    {
        $id = notesEmitOutboxEvent($this->db, 'note.created', 'note', 5, ['a' => 1], $this->alice['id']);
        $id2 = notesEmitOutboxEvent($this->db, 'note.updated', 'note', 5, [], null);
        $this->assertGreaterThan(0, $id);
        $all = notesListOutboxEvents($this->db, $this->admin);
        $this->assertSame([$id, $id2], array_column($all, 'id'));
        $this->assertSame(['a' => 1], $all[0]['payload']);
        $this->assertSame('pending', $all[0]['status']);
        $this->assertCount(1, notesListOutboxEvents($this->db, $this->admin, ['since_id' => $id]));
        $this->assertCount(1, notesListOutboxEvents($this->db, $this->admin, ['event_type' => 'note.created']));
        $this->assertCount(1, notesListOutboxEvents($this->db, $this->alice)); // only own events
        $this->assertCount(2, notesListOutboxEvents($this->db, $this->admin, ['limit' => 9999]));

        $acked = notesAckOutboxEvent($this->db, $this->admin, $id);
        $this->assertSame('acked', $acked['status']);
        $again = notesAckOutboxEvent($this->db, $this->alice, $id); // idempotent, owner may ack
        $this->assertSame($acked['acked_at'], $again['acked_at']);
        $this->assertSame($this->admin['id'], $again['acked_by_user_id']);
        $this->assertCount(1, notesListOutboxEvents($this->db, $this->admin, ['status' => 'acked']));
        $this->assertCount(1, notesListOutboxEvents($this->db, $this->admin, ['status' => 'pending']));
        $this->assertCount(0, notesListOutboxEvents($this->db, $this->admin, ['status' => 'failed']));
        try {
            notesListOutboxEvents($this->db, $this->admin, ['status' => 'zzz']);
            $this->fail('accepted');
        } catch (\NotesValidationException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(\NotesNotFoundException::class);
        notesAckOutboxEvent($this->db, $this->alice, $id2); // not hers
    }

    public function testNoteWritesEmitOutboxViaHook(): void
    {
        $n = $this->note();
        notesUpdateNote($n['id'], ['title' => 'x'], $this->alice['id'], null, $this->db);
        $types = array_column(notesListOutboxEvents($this->db, $this->admin), 'event_type');
        $this->assertSame(['note.created', 'note.updated'], $types);
    }

    // ---- webhooks -----------------------------------------------------------------------

    private function hook(array $extra = []): array
    {
        return notesCreateWebhook($this->db, $this->admin, $extra + ['url' => 'https://93.184.216.34/hook']);
    }

    public function testWebhookCrudAndSecretRedaction(): void
    {
        $h = $this->hook(['events' => ['note.created', 'proposal.*']]);
        $this->assertStringStartsWith('whsec_', $h['secret']);
        $this->assertSame(['note.created', 'proposal.*'], $h['events']);
        $this->assertSame('93.184.216.34', $h['name']);
        $list = notesListWebhooks($this->db, $this->admin);
        $this->assertCount(1, $list);
        $this->assertArrayNotHasKey('secret', $list[0]);
        $this->assertSame(substr($h['secret'], 0, 10), $list[0]['secret_prefix']);

        $custom = $this->hook(['secret' => 'my-very-long-secret-1', 'name' => 'Mine', 'is_active' => false, 'events' => 'a.b, c.d']);
        $this->assertSame('my-very-long-secret-1', $custom['secret']);
        $this->assertFalse($custom['is_active']);
        $this->assertSame(['a.b', 'c.d'], $custom['events']);
        $this->assertSame(['*'], $this->hook(['events' => []])['events']);

        $u = notesUpdateWebhook($this->db, $this->admin, $h['id'], ['is_active' => false, 'url' => 'http://93.184.216.34:8080/x', 'events' => ['*'], 'name' => 'Renamed']);
        $this->assertFalse($u['is_active']);
        $this->assertSame('Renamed', $u['name']);
        $this->assertSame(['*'], $u['events']);
        $this->assertSame($u, notesUpdateWebhook($this->db, $this->admin, $h['id'], []));
        $this->assertTrue(notesUpdateWebhook($this->db, $this->admin, $h['id'], ['is_active' => 'true'])['is_active']);

        notesDeleteWebhook($this->db, $this->admin, $h['id']);
        $this->assertCount(2, notesListWebhooks($this->db, $this->admin));
        $this->expectException(\NotesNotFoundException::class);
        notesDeleteWebhook($this->db, $this->admin, $h['id']);
    }

    public function testWebhookAdminOnlyAndValidation(): void
    {
        foreach ([$this->alice, $this->bot] as $who) {
            foreach ([
                fn() => notesCreateWebhook($this->db, $who, ['url' => 'https://93.184.216.34/']),
                fn() => notesListWebhooks($this->db, $who),
                fn() => notesUpdateWebhook($this->db, $who, 1, []),
                fn() => notesDeleteWebhook($this->db, $who, 1),
            ] as $call) {
                try {
                    $call();
                    $this->fail('non-admin allowed');
                } catch (\NotesDomainException $e) {
                    $this->assertSame(403, $e->httpStatus);
                }
            }
        }
        $invalid = [
            ['url' => 'ftp://93.184.216.34/'], ['url' => ''], ['url' => 'https://u:p@93.184.216.34/'], ['url' => 'not a url'],
            ['url' => 'https://93.184.216.34/', 'secret' => 'short'], ['url' => 'https://93.184.216.34/', 'events' => 'BAD EVENT'],
            ['url' => 'https://93.184.216.34/', 'events' => [5]], ['url' => 'https://93.184.216.34/', 'events' => 5],
        ];
        foreach ($invalid as $in) {
            try {
                notesCreateWebhook($this->db, $this->admin, $in);
                $this->fail('accepted ' . json_encode($in));
            } catch (\NotesValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $h = $this->hook();
        $this->expectException(\NotesValidationException::class);
        notesUpdateWebhook($this->db, $this->admin, $h['id'], ['url' => 'javascript:alert(1)']);
    }

    public function testSsrfBlockedUnlessAllowed(): void
    {
        foreach (['http://127.0.0.1/x', 'http://localhost/x', 'http://10.0.0.5/x', 'http://192.168.1.1/', 'http://169.254.169.254/latest', 'http://[::1]/x', 'http://0.0.0.0/', 'http://svc.internal/', 'http://box.local/', 'http://[::ffff:127.0.0.1]/'] as $url) {
            try {
                notesCreateWebhook($this->db, $this->admin, ['url' => $url]);
                $this->fail("$url accepted");
            } catch (\NotesValidationException $e) {
                $this->assertSame('webhook.forbidden_target', $e->errorCode, $url);
            }
        }
        putenv('NOTES_ALLOW_LOCAL_WEBHOOKS=1');
        $this->assertSame('http://127.0.0.1:9/x', notesCreateWebhook($this->db, $this->admin, ['url' => 'http://127.0.0.1:9/x'])['url']);
    }

    public function testSignature(): void
    {
        $sig = notesSignWebhookPayload('s3cret', '1700000000', '{"a":1}');
        $this->assertSame('sha256=' . hash_hmac('sha256', '1700000000.{"a":1}', 's3cret'), $sig);
        $this->assertNotSame($sig, notesSignWebhookPayload('other', '1700000000', '{"a":1}'));
        $this->assertNotSame($sig, notesSignWebhookPayload('s3cret', '1700000001', '{"a":1}'));
    }

    public function testDispatchSignsDeliversAndMatchesEvents(): void
    {
        $all = $this->hook();
        $only = $this->hook(['events' => ['note.created']]);
        $alias = $this->hook(['events' => ['inbox.proposal.created']]);
        $off = $this->hook(['events' => ['*']]);
        notesUpdateWebhook($this->db, $this->admin, $off['id'], ['is_active' => false]);
        notesEmitOutboxEvent($this->db, 'note.created', 'note', 1, ['x' => 1], $this->alice['id']);
        notesEmitOutboxEvent($this->db, 'proposal.submitted', 'proposal', 2, [], null);

        $calls = [];
        $sender = function (string $url, array $headers, string $body, int $timeout) use (&$calls): array {
            $calls[] = compact('url', 'headers', 'body');
            return ['status' => 204, 'error' => null];
        };
        $r = notesDispatchOutbox($this->db, $sender);
        $this->assertSame(['processed' => 2, 'delivered' => 2, 'failed' => 0, 'retried' => 0, 'skipped' => 0], $r);
        $this->assertCount(4, $calls); // all-hook x2 events + note.created-only + inbox alias
        $h = [];
        foreach ($calls[0]['headers'] as $line) {
            [$k, $v] = explode(': ', $line, 2);
            $h[$k] = $v;
        }
        $this->assertSame('note.created', $h['X-Notes-Event']);
        $this->assertSame(notesSignWebhookPayload($all['secret'], $h['X-Notes-Timestamp'], $calls[0]['body']), $h['X-Notes-Signature']);
        $body = json_decode($calls[0]['body'], true);
        $this->assertSame(['id' => 1, 'event' => 'note.created'], ['id' => $body['id'], 'event' => $body['event']]);
        $this->assertSame(['x' => 1], $body['data']);
        $this->assertSame(204, notesListWebhooks($this->db, $this->admin)[0]['last_status_code']);
        $this->assertNotNull(notesListWebhooks($this->db, $this->admin)[0]['last_delivered_at']);
        $this->assertCount(2, notesListOutboxEvents($this->db, $this->admin, ['status' => 'delivered']));

        // nothing left to do
        $this->assertSame(0, notesDispatchOutbox($this->db, $sender)['processed']);
    }

    public function testDispatchSkipsEventsWithoutSubscribers(): void
    {
        notesEmitOutboxEvent($this->db, 'note.created', 'note', 1, [], null);
        $r = notesDispatchOutbox($this->db, fn() => $this->fail('no webhooks'));
        $this->assertSame(1, $r['skipped']);
        $this->assertCount(1, notesListOutboxEvents($this->db, $this->admin, ['status' => 'skipped']));
    }

    public function testRetryBackoffAndFinalFailure(): void
    {
        $h = $this->hook();
        notesEmitOutboxEvent($this->db, 'note.created', 'note', 1, [], null);
        $fail = fn() => ['status' => 500, 'error' => null];

        $this->assertSame(30, notesOutboxBackoffSeconds(1));
        $this->assertSame(60, notesOutboxBackoffSeconds(2));
        $this->assertSame(21600, notesOutboxBackoffSeconds(50));

        $r = notesDispatchOutbox($this->db, $fail);
        $this->assertSame(1, $r['retried']);
        $row = $this->db->query('SELECT * FROM outbox_dispatch')->fetch();
        $this->assertSame('pending', $row['status']);
        $this->assertSame(1, (int)$row['attempts']);
        $delta = strtotime($row['next_attempt_at']) - time();
        $this->assertGreaterThan(20, $delta);
        $this->assertLessThanOrEqual(31, $delta);
        $this->assertSame('HTTP 500', notesListWebhooks($this->db, $this->admin)[0]['last_error']);

        // not due yet -> not retried
        $this->assertSame(0, notesDispatchOutbox($this->db, $fail)['processed']);

        $max = NOTES_OUTBOX_MAX_ATTEMPTS;
        for ($i = 2; $i <= $max; $i++) {
            $this->db->exec("UPDATE outbox_dispatch SET next_attempt_at = '2000-01-01T00:00:00Z'");
            $r = notesDispatchOutbox($this->db, $i === 3 ? function () { throw new \RuntimeException('boom'); } : $fail);
        }
        $this->assertSame(1, $r['failed']);
        $row = $this->db->query('SELECT * FROM outbox_dispatch')->fetch();
        $this->assertSame('failed', $row['status']);
        $this->assertSame($max, (int)$row['attempts']);
        $this->assertCount(1, notesListOutboxEvents($this->db, $this->admin, ['status' => 'failed']));
        $this->assertSame(0, notesDispatchOutbox($this->db, $fail)['processed']);
    }

    public function testPartialDeliveryNotResentOnRetry(): void
    {
        $good = $this->hook(['url' => 'https://93.184.216.34/good']);
        $bad = $this->hook(['url' => 'https://93.184.216.34/bad']);
        notesEmitOutboxEvent($this->db, 'note.created', 'note', 1, [], null);
        $seen = [];
        $sender = function (string $url) use (&$seen): array {
            $seen[] = $url;
            return ['status' => str_ends_with($url, '/bad') && count($seen) < 3 ? 503 : 200, 'error' => null];
        };
        notesDispatchOutbox($this->db, $sender);
        $this->db->exec("UPDATE outbox_dispatch SET next_attempt_at = '2000-01-01T00:00:00Z'");
        $r = notesDispatchOutbox($this->db, $sender);
        $this->assertSame(1, $r['delivered']);
        $this->assertSame(['https://93.184.216.34/good', 'https://93.184.216.34/bad', 'https://93.184.216.34/bad'], $seen);
    }

    public function testDispatchBlocksPrivateTargetsAtSendTime(): void
    {
        putenv('NOTES_ALLOW_LOCAL_WEBHOOKS=1');
        $this->hook(['url' => 'http://127.0.0.1:9/x']);
        putenv('NOTES_ALLOW_LOCAL_WEBHOOKS');
        notesEmitOutboxEvent($this->db, 'note.created', 'note', 1, [], null);
        $r = notesDispatchOutbox($this->db, fn() => $this->fail('must not send'));
        $this->assertSame(1, $r['retried']);
        $this->assertStringContainsString('Blocked', notesListWebhooks($this->db, $this->admin)[0]['last_error']);
    }

    public function testWebhookSendTest(): void
    {
        $h = $this->hook();
        $seen = null;
        $r = notesWebhookSendTest($this->db, $h['id'], function (string $u, array $headers, string $body) use (&$seen): array {
            $seen = [$headers, $body];
            return ['status' => 200, 'error' => null];
        });
        $this->assertTrue($r['ok']);
        $this->assertStringContainsString('delivered', $r['message']);
        $this->assertSame('webhook.test', json_decode($seen[1], true)['event']);
        $this->assertContains('X-Notes-Event: webhook.test', $seen[0]);

        $r = notesWebhookSendTest($this->db, $h['id'], fn() => ['status' => 0, 'error' => 'Connection refused']);
        $this->assertFalse($r['ok']);
        $this->assertSame('Test failed: Connection refused', $r['message']);

        // settings.php calling convention: notesWebhookSendTest($id) uses notesGetDb(); sender may come second.
        $this->assertTrue(notesWebhookSendTest($h['id'], fn() => ['status' => 202])['ok']);

        $this->expectException(\NotesNotFoundException::class);
        notesWebhookSendTest($this->db, 9999, fn() => ['status' => 200]);
    }

    public function testDefaultSenderReportsConnectionFailureAndSuccess(): void
    {
        $r = notesDefaultHttpSender('http://127.0.0.1:1/x', ['Content-Type: application/json'], '{}', 2);
        $this->assertSame(0, $r['status']);
        $this->assertSame('Connection failed', $r['error']);

        $port = random_int(40001, 60000);
        // router script must be a file
        $router = $this->tmpDir . '/router.php';
        file_put_contents($router, '<?php http_response_code(202); echo "ok";');
        $srv = new \Symfony\Component\Process\Process([PHP_BINARY, '-S', "127.0.0.1:$port", $router], $this->tmpDir);
        $srv->start();
        usleep(500000);
        try {
            $r = notesDefaultHttpSender("http://127.0.0.1:$port/", ['X-A: b'], '{}', 5);
            $this->assertSame(['status' => 202, 'error' => null], $r);
        } finally {
            $srv->stop();
        }
    }

    public function testCliDispatchRunner(): void
    {
        $db = $this->tmpDir . '/cli.db';
        $pdo = notesOpenDb($db);
        notesEmitOutboxEvent($pdo, 'note.created', 'note', 1, [], null);
        [$code, $out] = $this->runPhp(__DIR__ . '/../../../tools/dispatch-outbox.php', ['--limit=5'], ['NOTES_DB_PATH' => $db]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Processed 1 events: 0 delivered, 0 retrying, 0 failed, 1 skipped.', $out);
        [, $out2] = $this->runPhp(__DIR__ . '/../../../tools/dispatch-outbox.php', [], ['NOTES_DB_PATH' => $db]);
        $this->assertStringContainsString('Processed 0 events', $out2);
    }
}
