<?php
declare(strict_types=1);

namespace SanctumNotes\Tests\Unit;

use PDO;
use SanctumNotes\Tests\TestCase;

final class DailyAndTemplatesTest extends TestCase
{
    private PDO $db;
    private array $alice;
    private array $bob;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__notes_test_mode'] = true;
        $_SERVER = ['REQUEST_METHOD' => 'GET'];
        require_once __DIR__ . '/../../../public/includes/api_auth.php';
        require_once __DIR__ . '/../../../public/includes/daily.php';
        $this->db = $this->memDb();
        $GLOBALS['__notes_db'] = $this->db;
        $this->alice = notesCreateUser(['username' => 'alice', 'email' => 'a@example.com', 'password' => 'password-123', 'timezone' => 'Pacific/Auckland'], $this->db);
        $this->bob = notesCreateUser(['username' => 'bob', 'email' => 'b@example.com', 'password' => 'password-123'], $this->db);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__notes_test_mode'], $GLOBALS['__test_hook_calls']);
        $_SERVER = [];
        parent::tearDown();
    }

    private function expectDomain(string $class, string $code, callable $fn): void
    {
        try {
            $fn();
            $this->fail("Expected $class");
        } catch (\Throwable $e) {
            $this->assertInstanceOf($class, $e);
            $this->assertSame($code, $e->errorCode);
        }
    }

    // ---- templates -------------------------------------------------------------------------

    public function testRenderTemplate(): void
    {
        $out = notesRenderTemplate('{{date}}|{{ weekday }}|{{year}}|{{month}}|{{day}}|{{title}}|{{time}}|{{nope}}', ['date' => '2026-03-07', 'title' => 'T', 'time' => '09:30']);
        $this->assertSame('2026-03-07|Saturday|2026|03|07|T|09:30|{{nope}}', $out);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d$/', notesRenderTemplate('{{date}} {{time}}', ['date' => 'garbage']));
        $this->assertSame('X', notesRenderTemplate('{{title}}', ['title' => 'X', 'weekday' => ['bad']]));
    }

    public function testTemplateCrudAndDailyDefaultSwitching(): void
    {
        $a = notesCreateTemplate(['name' => 'Meeting', 'body_md' => '# {{title}}', 'is_daily_default' => true], $this->alice['id'], $this->db);
        $b = notesCreateTemplate(['name' => 'Meeting', 'description' => 'd'], $this->alice['id'], $this->db);
        $this->assertSame('meeting', $a['slug']);
        $this->assertSame('meeting-2', $b['slug']);
        $this->assertTrue($a['is_daily_default']);
        $this->assertSame($a['id'], notesGetDailyDefaultTemplate($this->db)['id']);

        $b2 = notesUpdateTemplate($b['id'], ['is_daily_default' => '1', 'body_md' => 'x', 'default_notebook_id' => null], $this->alice['id'], $this->db);
        $this->assertTrue($b2['is_daily_default']);
        $this->assertFalse(notesGetTemplate($a['id'], $this->db)['is_daily_default']);
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM note_templates WHERE is_daily_default = 1')->fetchColumn());
        $this->assertSame($b['id'], notesListTemplates($this->db)[0]['id']);

        $this->assertSame($b2, notesUpdateTemplate($b['id'], [], $this->alice['id'], $this->db));
        $nb = notesCreateNotebook(['name' => 'Work'], $this->alice['id'], $this->db);
        $this->assertSame($nb['id'], notesUpdateTemplate($a['id'], ['default_notebook_id' => (string)$nb['id'], 'description' => 'z'], 1, $this->db)['default_notebook_id']);

        notesDeleteTemplate($b['id'], $this->alice['id'], $this->db);
        $this->assertNull(notesGetTemplate($b['id'], $this->db));
        $this->assertNull(notesGetDailyDefaultTemplate($this->db));
    }

    public function testTemplateValidationAndAccess(): void
    {
        $uid = $this->alice['id'];
        $this->expectDomain(\NotesValidationException::class, 'validation.invalid_name', fn() => notesCreateTemplate(['name' => ' '], $uid, $this->db));
        $this->expectDomain(\NotesValidationException::class, 'validation.invalid_body_md', fn() => notesCreateTemplate(['name' => 'x', 'body_md' => ['a']], $uid, $this->db));
        $this->expectDomain(\NotesValidationException::class, 'validation.invalid_notebook_id', fn() => notesCreateTemplate(['name' => 'x', 'default_notebook_id' => 9999], $uid, $this->db));
        $this->expectDomain(\NotesValidationException::class, 'validation.invalid_notebook_id', fn() => notesCreateTemplate(['name' => 'x', 'default_notebook_id' => 'abc'], $uid, $this->db));
        $this->expectDomain(\NotesValidationException::class, 'validation.invalid_is_daily_default', fn() => notesCreateTemplate(['name' => 'x', 'is_daily_default' => 'maybe'], $uid, $this->db));
        $this->expectDomain(\NotesNotFoundException::class, 'template.not_found', fn() => notesUpdateTemplate(99, ['name' => 'x'], $uid, $this->db));
        $this->expectDomain(\NotesNotFoundException::class, 'template.not_found', fn() => notesDeleteTemplate(99, $uid, $this->db));
        $t = notesCreateTemplate(['name' => 'Mine', 'default_notebook_id' => ''], $uid, $this->db);
        $this->assertNull($t['default_notebook_id']);

        notesRequireTemplateWriteAccess($this->alice, $t);
        notesRequireTemplateWriteAccess(['id' => 77, 'role' => 'admin', 'account_type' => 'human'], $t);
        $this->expectDomain(\NotesNotFoundException::class, 'template.not_found', fn() => notesRequireTemplateWriteAccess($this->bob, $t));
    }

    // ---- daily engine ----------------------------------------------------------------------

    public function testTodayDateTimezones(): void
    {
        $this->assertSame((new \DateTimeImmutable('now', new \DateTimeZone('Pacific/Auckland')))->format('Y-m-d'), notesTodayDateForUser($this->alice));
        $this->assertSame((new \DateTimeImmutable('now', new \DateTimeZone('Pacific/Pago_Pago')))->format('Y-m-d'), notesTodayDateForUser($this->alice, 'Pacific/Pago_Pago'));
        $this->assertSame(gmdate('Y-m-d'), notesTodayDateForUser(['timezone' => 'Not/AZone']));
        $this->assertSame(gmdate('Y-m-d'), notesTodayDateForUser([]));
        $this->assertSame(gmdate('Y-m-d'), notesTodayDateForUser(['timezone' => 'UTC'], ''));
        $this->expectDomain(\NotesValidationException::class, 'validation.invalid_timezone', fn() => notesTodayDateForUser($this->alice, 'Mars/Base'));
    }

    public function testGetOrCreateDailyNoteDefaultHeadingAndIdempotence(): void
    {
        $n = notesGetOrCreateDailyNote($this->db, $this->alice, '2026-03-07');
        $this->assertSame('daily', $n['note_type']);
        $this->assertSame('2026-03-07', $n['daily_date']);
        $this->assertSame("# 2026-03-07 (Saturday)\n", $n['body_md']);
        $this->assertSame(notesGetDailyNotebook($this->alice['id'], $this->db)['id'], $n['notebook_id']);
        $this->assertSame($n['id'], notesGetOrCreateDailyNote($this->db, $this->alice, '2026-03-07')['id']);
        $this->assertSame(notesTodayDateForUser($this->alice), notesGetOrCreateDailyNote($this->db, $this->alice)['daily_date']);
        $this->expectDomain(\NotesValidationException::class, 'validation.invalid_daily_date', fn() => notesGetOrCreateDailyNote($this->db, $this->alice, '2026-02-30'));
    }

    public function testGetOrCreateUsesTemplates(): void
    {
        $def = notesCreateTemplate(['name' => 'Default', 'body_md' => "## {{weekday}} {{date}}\n", 'is_daily_default' => true], $this->alice['id'], $this->db);
        $this->assertSame("## Sunday 2026-03-08\n", notesGetOrCreateDailyNote($this->db, $this->alice, '2026-03-08')['body_md']);
        $t = notesCreateTemplate(['name' => 'Explicit', 'body_md' => 'Day {{day}} of {{month}}'], $this->alice['id'], $this->db);
        $this->assertSame('Day 09 of 03', notesGetOrCreateDailyNote($this->db, $this->alice, '2026-03-09', $t['id'])['body_md']);
        $this->expectDomain(\NotesNotFoundException::class, 'template.not_found', fn() => notesGetOrCreateDailyNote($this->db, $this->alice, '2026-03-10', 999));
        $this->assertNotNull($def);
    }

    public function testTrashedDailyNoteIsReplaced(): void
    {
        $n = notesGetOrCreateDailyNote($this->db, $this->alice, '2026-04-01');
        notesTrashNote($n['id'], $this->alice['id'], $this->db);
        $n2 = notesGetOrCreateDailyNote($this->db, $this->alice, '2026-04-01');
        $this->assertNotSame($n['id'], $n2['id']);
    }

    public function testDateAlreadyHeldByAnotherUserIsRethrown(): void
    {
        // The unique (daily_date) index is global; with no winner owned by the caller the conflict surfaces.
        $bobNote = notesGetOrCreateDailyNote($this->db, $this->bob, '2026-05-05');
        $this->expectDomain(\NotesStateException::class, 'note.daily_exists', fn() => notesGetOrCreateDailyNote($this->db, $this->alice, '2026-05-05'));
        $this->assertSame('2026-05-05', $bobNote['daily_date']);
    }

    public function testNeighborsAndMonth(): void
    {
        foreach (['2026-02-28', '2026-03-05', '2026-03-20', '2026-04-02'] as $d) {
            notesGetOrCreateDailyNote($this->db, $this->alice, $d);
        }
        notesGetOrCreateDailyNote($this->db, $this->bob, '2026-03-10');
        $nb = notesGetDailyNeighbors($this->db, $this->alice, '2026-03-10');
        $this->assertSame('2026-03-05', $nb['prev_date']);
        $this->assertSame('2026-03-20', $nb['next_date']);
        $this->assertIsInt($nb['prev_note_id']);
        $edge = notesGetDailyNeighbors($this->db, $this->alice, '2026-02-28');
        $this->assertNull($edge['prev_date']);
        $this->assertNull($edge['prev_note_id']);
        $this->assertSame('2026-03-05', $edge['next_date']);
        $this->assertNull(notesGetDailyNeighbors($this->db, $this->alice, '2026-12-01')['next_date']);

        $month = notesListDailyDatesInMonth($this->db, $this->alice, '2026-03');
        $this->assertSame(['2026-03-05', '2026-03-20'], array_keys($month));
        $this->assertSame([], notesListDailyDatesInMonth($this->db, $this->alice, '2025-01'));
        $this->expectDomain(\NotesValidationException::class, 'validation.invalid_month', fn() => notesListDailyDatesInMonth($this->db, $this->alice, '2026-13'));
        $this->expectDomain(\NotesValidationException::class, 'validation.invalid_daily_date', fn() => notesGetDailyNeighbors($this->db, $this->alice, 'nope'));
    }

    public function testListDailyNotes(): void
    {
        foreach (['2026-03-01', '2026-03-02', '2026-03-03'] as $d) {
            notesGetOrCreateDailyNote($this->db, $this->alice, $d);
        }
        $this->assertSame(['2026-03-03', '2026-03-02', '2026-03-01'], array_column(notesListDailyNotes($this->db, $this->alice), 'daily_date'));
        $this->assertSame(['2026-03-02'], array_column(notesListDailyNotes($this->db, $this->alice, '2026-03-02', '2026-03-02'), 'daily_date'));
        $this->assertCount(1, notesListDailyNotes($this->db, $this->alice, '', '', 0));
        $this->assertCount(0, notesListDailyNotes($this->db, $this->bob));
        $this->expectDomain(\NotesValidationException::class, 'validation.invalid_daily_date', fn() => notesListDailyNotes($this->db, $this->alice, 'x'));
        $this->expectDomain(\NotesValidationException::class, 'validation.invalid_daily_date', fn() => notesListDailyNotes($this->db, $this->alice, null, 'x'));
    }

    public function testQuickAppend(): void
    {
        $r = notesDailyQuickAppend($this->db, $this->alice, "  Called Sam\nabout lunch ", '2026-03-07');
        $this->assertTrue($r['created']);
        $this->assertMatchesRegularExpression('/^- \*\*\d\d:\d\d\*\* Called Sam\n  about lunch$/', $r['entry']);
        $this->assertStringContainsString($r['entry'], $r['note']['body_md']);
        $this->assertSame('human', $r['note']['source_type']);

        $r2 = notesDailyQuickAppend($this->db, $this->alice, "raw block\r\nline", '2026-03-07', false, 'web_clip', 'ref1', 'https://example.com/x');
        $this->assertFalse($r2['created']);
        $this->assertSame("raw block\nline", $r2['entry']);
        $this->assertSame('web_clip', $r2['note']['source_type']);
        $this->assertSame('ref1', $r2['note']['source_ref']);
        $this->assertSame('https://example.com/x', $r2['note']['source_url']);
        $this->assertGreaterThan($r['note']['version'], $r2['note']['version']);

        $today = notesDailyQuickAppend($this->db, $this->alice, 'now');
        $this->assertSame(notesTodayDateForUser($this->alice), $today['note']['daily_date']);

        $this->assertSame(2, (int)$this->db->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'daily.append' AND details_json LIKE '%2026-03-07%'")->fetchColumn());
        $this->expectDomain(\NotesValidationException::class, 'validation.invalid_content', fn() => notesDailyQuickAppend($this->db, $this->alice, "  \n "));
        $this->expectDomain(\NotesValidationException::class, 'validation.invalid_source_type', fn() => notesDailyQuickAppend($this->db, $this->alice, 'x', null, true, 'bogus'));
    }

    public function testQuickAppendAgentProvenanceAndOutboxHook(): void
    {
        $bot = notesCreateUser(['username' => 'robot', 'email' => 'r@example.com', 'password' => 'password-123', 'account_type' => 'agent'], $this->db);
        $r = notesDailyQuickAppend($this->db, $bot, 'hi', '2026-07-01', true, 'human');
        $this->assertSame('agent', $r['note']['source_type']);

        $GLOBALS['__test_hook_calls'] = [];
        if (!function_exists('notesEmitOutboxEvent')) {
            eval('function notesEmitOutboxEvent(PDO $pdo, string $t, string $et, int $id, array $p, ?int $a): void { $GLOBALS["__test_hook_calls"][] = [$t, $id, $a]; }');
        }
        notesDailyQuickAppend($this->db, $this->alice, 'hook', '2026-07-02');
        $this->assertContains('daily.appended', array_column($GLOBALS['__test_hook_calls'], 0));
    }
}
