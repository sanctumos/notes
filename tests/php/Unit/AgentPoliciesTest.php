<?php
declare(strict_types=1);

namespace SanctumNotes\Tests\Unit;

use PDO;
use SanctumNotes\Tests\TestCase;

final class AgentPoliciesTest extends TestCase
{
    private PDO $db;
    private array $admin;
    private array $human;
    private array $bot;
    private array $nb;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__notes_test_mode'] = true;
        $_SERVER = ['REQUEST_METHOD' => 'GET'];
        require_once __DIR__ . '/../../../public/includes/api_auth.php';
        require_once __DIR__ . '/../../../public/includes/agent_policies.php';
        $this->db = $this->memDb();
        $GLOBALS['__notes_db'] = $this->db;
        $this->admin = notesCreateUser(['username' => 'admin', 'email' => 'ad@example.com', 'password' => 'password-123', 'role' => 'admin'], $this->db);
        $this->human = notesCreateUser(['username' => 'alice', 'email' => 'a@example.com', 'password' => 'password-123'], $this->db);
        $this->bot = notesCreateUser(['username' => 'bot', 'email' => 'b@example.com', 'password' => 'password-123', 'account_type' => 'agent'], $this->db);
        $this->nb = notesCreateNotebook(['name' => 'Work'], $this->admin['id'], $this->db);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__notes_test_mode']);
        $_SERVER = [];
        parent::tearDown();
    }

    private function allow(string $action, ?int $nb = null): bool
    {
        return notesCheckAgentAction($this->db, $this->bot, $action, $nb)['allowed'];
    }

    public function testLevelsMetadata(): void
    {
        $l = notesAgentPolicyLevels();
        $this->assertSame(['search_snippets_only', 'read_full', 'inbox_capture', 'append_and_create', 'full_manage'], array_keys($l));
        $this->assertSame(3, $l['inbox_capture']['rank']);
        $this->assertTrue($l['inbox_capture']['is_default']);
        $this->assertSame('Snippets Only', $l['search_snippets_only']['label']);
        $this->assertStringContainsString('never sees full note bodies', $l['search_snippets_only']['sentence']);
        $this->assertSame(0, notesPolicyRank('nope'));
    }

    public function testDefaultFallbackIsInboxCapture(): void
    {
        $this->assertSame('global', notesResolveAgentPolicy($this->db, $this->bot['id'])['source']); // seeded on user creation
        $this->db->exec('DELETE FROM agent_policies');
        $p = notesResolveAgentPolicy($this->db, $this->bot['id']);
        $this->assertSame('inbox_capture', $p['level']);
        $this->assertSame('default', $p['source']);
        $this->assertTrue($this->allow('submit_proposal'));
        $this->assertFalse($this->allow('create_note'));
    }

    public function testMatrixAllLevelsAllActions(): void
    {
        // [level => allowed actions]; share_note is additionally gated by allow_public_share.
        $matrix = [
            'search_snippets_only' => ['search'],
            'read_full' => ['search', 'read_note', 'read_revisions'],
            'inbox_capture' => ['search', 'read_note', 'read_revisions', 'submit_proposal', 'capture_rate_limit'],
            'append_and_create' => ['search', 'read_note', 'read_revisions', 'submit_proposal', 'capture_rate_limit', 'create_note', 'append_note'],
            'full_manage' => ['search', 'read_note', 'read_revisions', 'submit_proposal', 'capture_rate_limit', 'create_note', 'append_note', 'update_note', 'delete_note'],
        ];
        $codes = [
            'search_snippets_only' => 'policy.snippets_only', 'read_full' => 'policy.read_only',
            'inbox_capture' => 'policy.requires_proposal', 'append_and_create' => 'policy.requires_proposal',
        ];
        foreach ($matrix as $level => $allowed) {
            notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], $level);
            foreach (NOTES_POLICY_ACTIONS as $action) {
                $d = notesCheckAgentAction($this->db, $this->bot, $action);
                if ($action === 'share_note') {
                    $this->assertFalse($d['allowed'], "$level share");
                    $this->assertSame('policy.share_forbidden', $d['error_code']);
                    continue;
                }
                $this->assertSame(in_array($action, $allowed, true), $d['allowed'], "$level/$action");
                if (!$d['allowed']) {
                    $this->assertSame($codes[$level], $d['error_code'], "$level/$action");
                }
            }
        }
    }

    public function testShareGate(): void
    {
        notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'full_manage');
        $this->assertFalse($this->allow('share_note'));
        notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'full_manage', null, ['allow_public_share' => true]);
        $this->assertTrue($this->allow('share_note'));
        // Flag alone is not enough below full_manage.
        notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'append_and_create');
        $d = notesCheckAgentAction($this->db, $this->bot, 'share_note');
        $this->assertSame('policy.share_forbidden', $d['error_code']);
    }

    public function testNotebookOverridePrecedence(): void
    {
        notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'full_manage');
        notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'search_snippets_only', $this->nb['id']);
        $this->assertTrue($this->allow('delete_note'));
        $this->assertTrue($this->allow('delete_note', 999));
        $this->assertFalse($this->allow('read_note', $this->nb['id']));
        $this->assertSame('notebook', notesResolveAgentPolicy($this->db, $this->bot['id'], $this->nb['id'])['source']);
        $this->assertSame('global', notesResolveAgentPolicy($this->db, $this->bot['id'], 999)['source']);
    }

    public function testHumanBypass(): void
    {
        foreach (NOTES_POLICY_ACTIONS as $a) {
            $d = notesCheckAgentAction($this->db, $this->human, $a);
            $this->assertTrue($d['allowed']);
            $this->assertSame('human', $d['reason']);
        }
        $this->assertSame('human', notesRequireAgentAction($this->db, $this->admin, 'delete_note')['reason']);
    }

    public function testRequireThrows(): void
    {
        notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'search_snippets_only');
        try {
            notesEnforceAgentAccess($this->db, $this->bot, 'read_note');
            $this->fail('expected denial');
        } catch (\NotesPolicyDeniedException $e) {
            $this->assertSame('policy.snippets_only', $e->errorCode);
            $this->assertSame(403, $e->httpStatus);
            $this->assertFalse($e->decision['allowed']);
        }
        $this->assertTrue(notesRequireAgentAction($this->db, $this->bot, 'search')['allowed']);
        $this->expectException(\NotesValidationException::class);
        notesCheckAgentAction($this->db, $this->bot, 'fly');
    }

    public function testRateLimit(): void
    {
        notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'inbox_capture', null, ['max_captures_per_hour' => 2]);
        $ins = fn(string $at) => $this->db->prepare(
            "INSERT INTO proposals (proposal_type, created_by_user_id, created_at, updated_at) VALUES ('capture', :u, :t, :t)"
        )->execute([':u' => $this->bot['id'], ':t' => $at]);
        $ins(gmdate('Y-m-d\TH:i:s\Z', time() - 7200)); // too old: ignored
        $ins(gmdate('Y-m-d\TH:i:s\Z', time() - 60));
        $this->assertTrue($this->allow('capture_rate_limit'));
        $ins(gmdate('Y-m-d\TH:i:s\Z'));
        $d = notesCheckAgentAction($this->db, $this->bot, 'capture_rate_limit');
        $this->assertFalse($d['allowed']);
        $this->assertSame('policy.rate_limited', $d['error_code']);
        $this->assertSame(2, $d['captures_last_hour']);
    }

    public function testRedactionNeverLeaksBody(): void
    {
        $secret = str_repeat('TOPSECRET ', 60);
        $note = [
            'id' => 5, 'title' => 'T', 'notebook_id' => 2, 'tags' => ['a', 'b'], 'updated_at' => 'x',
            'body_md' => "# Head\n\n<b>$secret</b>", 'source_url' => 'u', 'version' => 3,
        ];
        $r = notesRedactNoteForPolicy($note, 'search_snippets_only');
        $this->assertSame(['id', 'title', 'notebook_id', 'tags', 'updated_at', 'snippet'], array_keys($r));
        $this->assertLessThanOrEqual(160, mb_strlen($r['snippet']));
        $this->assertStringNotContainsString('<b>', $r['snippet']);
        $this->assertStringNotContainsString('body_md', json_encode($r));
        $this->assertGreaterThan(160, mb_strlen($note['body_md']));
        $this->assertStringNotContainsString(substr($secret, 0, 200), json_encode($r));
        // A short FTS snippet is used as-is; nothing else survives.
        $r2 = notesRedactNoteForPolicy(['id' => '7', 'snippet' => "a  b\nc", 'body_md' => 'full'], 'search_snippets_only');
        $this->assertSame('a b c', $r2['snippet']);
        $this->assertSame([], $r2['tags']);
        $this->assertSame($note, notesRedactNoteForPolicy($note, 'read_full'));
    }

    public function testSetPolicyUpsertAndValidation(): void
    {
        $a = notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'read_full', null, ['max_captures_per_hour' => 5, 'allow_public_share' => 'true']);
        $b = notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'full_manage');
        $this->assertSame($a['id'], $b['id']);
        $this->assertSame(5, $b['max_captures_per_hour']);
        $this->assertTrue($b['allow_public_share']);
        $this->assertSame('full_manage', $b['level']);
        $this->assertCount(1, notesListAgentPolicies($this->db, $this->admin));
        $this->assertSame(2, (int)$this->db->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'agent_policy.set'")->fetchColumn());

        $bad = [
            fn() => notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'god'),
            fn() => notesSetAgentPolicy($this->db, $this->admin, $this->human['id'], 'read_full'),
            fn() => notesSetAgentPolicy($this->db, $this->admin, 9999, 'read_full'),
            fn() => notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'read_full', 9999),
            fn() => notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'read_full', null, ['max_captures_per_hour' => -1]),
            fn() => notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'read_full', null, ['max_captures_per_hour' => 'x']),
            fn() => notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'read_full', null, ['allow_public_share' => 'maybe']),
        ];
        foreach ($bad as $i => $fn) {
            try {
                $fn();
                $this->fail("case $i should throw");
            } catch (\NotesDomainException) {
                $this->assertTrue(true);
            }
        }
    }

    public function testAdminOnlyMutationAndListScoping(): void
    {
        foreach ([$this->human, $this->bot] as $who) {
            try {
                notesSetAgentPolicy($this->db, $who, $this->bot['id'], 'full_manage');
                $this->fail('non-admin set');
            } catch (\NotesDomainException $e) {
                $this->assertSame(403, $e->httpStatus);
            }
            try {
                notesDeleteAgentPolicy($this->db, $who, 1);
                $this->fail('non-admin delete');
            } catch (\NotesDomainException $e) {
                $this->assertSame(403, $e->httpStatus);
            }
        }
        $other = notesCreateUser(['username' => 'bot2', 'email' => 'b2@example.com', 'password' => 'password-123', 'account_type' => 'agent'], $this->db);
        notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'read_full');
        notesSetAgentPolicy($this->db, $this->admin, $other['id'], 'full_manage');
        notesSetAgentPolicy($this->db, $this->admin, $other['id'], 'read_full', $this->nb['id']);
        $this->assertCount(3, notesListAgentPolicies($this->db, $this->admin));
        $this->assertCount(2, notesListAgentPolicies($this->db, $this->admin, $other['id']));
        $this->assertCount(1, notesListAgentPolicies($this->db, $this->bot));
        $this->assertCount(1, notesListAgentPolicies($this->db, $this->bot, $this->bot['id']));
        foreach ([[$this->bot, $other['id']], [$this->human, null]] as [$who, $aid]) {
            try {
                notesListAgentPolicies($this->db, $who, $aid);
                $this->fail('should be forbidden');
            } catch (\NotesDomainException $e) {
                $this->assertSame(403, $e->httpStatus);
            }
        }
    }

    public function testDelete(): void
    {
        $global = notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'full_manage', null, ['max_captures_per_hour' => 9, 'allow_public_share' => true]);
        $over = notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'read_full', $this->nb['id']);
        notesDeleteAgentPolicy($this->db, $this->admin, $over['id']);
        $this->assertSame('global', notesResolveAgentPolicy($this->db, $this->bot['id'], $this->nb['id'])['source']);
        notesDeleteAgentPolicy($this->db, $this->admin, $global['id']);
        $p = notesResolveAgentPolicy($this->db, $this->bot['id']);
        $this->assertSame('inbox_capture', $p['level']);
        $this->assertSame(60, $p['max_captures_per_hour']);
        $this->assertFalse($p['allow_public_share']);
        $this->assertSame(2, (int)$this->db->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'agent_policy.delete'")->fetchColumn());
        $this->expectException(\NotesNotFoundException::class);
        notesDeleteAgentPolicy($this->db, $this->admin, 9999);
    }
}
