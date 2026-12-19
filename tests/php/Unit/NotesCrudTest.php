<?php
declare(strict_types=1);

namespace SanctumNotes\Tests\Unit;

use PDO;
use SanctumNotes\Tests\TestCase;

final class NotesCrudTest extends TestCase
{
    private PDO $db;
    private int $uid;
    private int $uid2;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__notes_test_mode'] = true;
        $_SERVER = ['REQUEST_METHOD' => 'GET'];
        require_once __DIR__ . '/../../../public/includes/api_auth.php';
        require_once __DIR__ . '/../../../public/includes/notes.php';
        $this->db = $this->memDb();
        $GLOBALS['__notes_db'] = $this->db;
        $this->uid = (int)notesCreateUser(['username' => 'alice', 'email' => 'a@example.com', 'password' => 'password-123'], $this->db)['id'];
        $this->uid2 = (int)notesCreateUser(['username' => 'bob', 'email' => 'b@example.com', 'password' => 'password-123'], $this->db)['id'];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__notes_test_mode'], $GLOBALS['__test_hook_calls']);
        $_SERVER = [];
        parent::tearDown();
    }

    private function fts(): array
    {
        return $this->db->query('SELECT note_id, title, body_md, tags_text FROM notes_fts ORDER BY note_id')->fetchAll();
    }

    private function expectDomain(string $class, string $code, callable $fn): void
    {
        try {
            $fn();
        } catch (\NotesDomainException $e) {
            $this->assertInstanceOf($class, $e);
            $this->assertSame($code, $e->errorCode);
            return;
        }
        $this->fail("expected $code");
    }

    // ----------------------------------------------------------------- notebooks

    public function testSlugifyAndUniqueSlug(): void
    {
        $this->assertSame('hello-world', notesSlugify('  Hello,   World! '));
        $this->assertSame('世界-café', notesSlugify('世界 Café'));
        $this->assertSame('fallback', notesSlugify('!!!', 'fallback'));
        $this->assertLessThanOrEqual(80, mb_strlen(notesSlugify(str_repeat('ab ', 60))));
        $a = notesCreateNotebook(['name' => 'Work'], $this->uid, $this->db);
        $b = notesCreateNotebook(['name' => 'Work'], $this->uid2, $this->db);
        $this->assertSame('work', $a['slug']);
        $this->assertSame('work-2', $b['slug']);
        $this->expectException(\InvalidArgumentException::class);
        notesUniqueSlug($this->db, 'users', 'x');
    }

    public function testNotebookCrudAndColorTokens(): void
    {
        $nb = notesCreateNotebook(['name' => ' Ideas ', 'description' => 'd', 'icon' => '💡', 'color_token' => 'note-4', 'sort_order' => 7], $this->uid, $this->db);
        $this->assertSame('Ideas', $nb['name']);
        $this->assertSame('note-4', $nb['color_token']);
        $this->assertSame(7, $nb['sort_order']);
        $this->assertFalse($nb['is_default']);
        $this->assertSame(0, $nb['note_count']);

        $u = notesUpdateNotebook($nb['id'], ['name' => 'Better', 'color_token' => 'note-6'], $this->uid, $this->db);
        $this->assertSame('Better', $u['name']);
        $this->assertSame('ideas', $u['slug'], 'slug is stable');
        $this->assertSame($u, notesUpdateNotebook($nb['id'], [], $this->uid, $this->db));
        $this->assertNull(notesUpdateNotebook(999, ['name' => 'x'], null, $this->db));
        $this->assertNull(notesGetNotebook(999, $this->db));
        $this->assertNull(notesArchiveNotebook(999, true, null, $this->db));

        foreach ([['color_token' => 'note-7'], ['color_token' => 5], ['name' => ''], ['name' => str_repeat('x', 101)], ['sort_order' => 'abc'], ['sort_order' => 1.5], ['icon' => str_repeat('i', 17)], ['description' => []]] as $bad) {
            try {
                notesCreateNotebook($bad + ['name' => 'ok'], $this->uid, $this->db);
                $this->fail('expected validation error for ' . json_encode($bad));
            } catch (\NotesValidationException $e) {
                $this->assertSame(400, $e->httpStatus);
            }
        }
        $this->assertSame('note-3', notesValidateColorToken('note-3'));
    }

    public function testDefaultAndDailyNotebooksAreCreatedOnceAndProtected(): void
    {
        $inbox = notesGetDefaultNotebook($this->uid, $this->db);
        $this->assertTrue($inbox['is_default']);
        $this->assertSame($inbox['id'], notesGetDefaultNotebook($this->uid, $this->db)['id']);
        $daily = notesGetDailyNotebook($this->uid, $this->db);
        $this->assertTrue($daily['is_daily']);
        $this->assertNotSame($inbox['id'], $daily['id']);
        $this->assertNotSame($inbox['id'], notesGetDefaultNotebook($this->uid2, $this->db)['id']);

        $this->expectDomain(\NotesStateException::class, 'notebook.protected', fn() => notesArchiveNotebook($inbox['id'], true, $this->uid, $this->db));
        $this->expectDomain(\NotesStateException::class, 'notebook.protected', fn() => notesArchiveNotebook($daily['id'], true, $this->uid, $this->db));
    }

    public function testArchiveListAndUnarchive(): void
    {
        notesGetDefaultNotebook($this->uid, $this->db);
        $nb = notesCreateNotebook(['name' => 'Old'], $this->uid, $this->db);
        notesCreateNotebook(['name' => 'Bobs'], $this->uid2, $this->db);
        $a = notesArchiveNotebook($nb['id'], true, $this->uid, $this->db);
        $this->assertNotNull($a['archived_at']);
        $this->assertSame(['Inbox'], array_column(notesListNotebooks(['owner_user_id' => $this->uid], $this->db), 'name'));
        $this->assertSame(['Inbox', 'Old'], array_column(notesListNotebooks(['owner_user_id' => $this->uid, 'include_archived' => true], $this->db), 'name'));
        $this->assertCount(2, notesListNotebooks([], $this->db));
        $this->assertNull(notesArchiveNotebook($nb['id'], false, $this->uid, $this->db)['archived_at']);

        $this->expectDomain(\NotesStateException::class, 'notebook.archived', function () use ($nb) {
            notesArchiveNotebook($nb['id'], true, $this->uid, $this->db);
            notesCreateNote(['title' => 'x', 'notebook_id' => $nb['id']], $this->uid, $this->db);
        });
    }

    // ----------------------------------------------------------------- notes

    public function testCreateNoteDefaultsAndRevisionAndFts(): void
    {
        $n = notesCreateNote(['title' => 'Hello World', 'body_md' => 'first body'], $this->uid, $this->db);
        $this->assertSame(1, $n['version']);
        $this->assertSame('hello-world', $n['slug']);
        $this->assertSame('note', $n['note_type']);
        $this->assertSame('human', $n['source_type']);
        $this->assertFalse($n['is_pinned']);
        $this->assertSame($this->uid, $n['created_by_user_id']);
        $this->assertSame('Inbox', notesGetNotebook($n['notebook_id'], $this->db)['name']);
        $this->assertCount(1, notesListRevisions($n['id'], 50, 0, false, $this->db));
        $this->assertSame([['note_id' => (string)$n['id'], 'title' => 'Hello World', 'body_md' => 'first body', 'tags_text' => '']], $this->fts());
        $hit = $this->db->query("SELECT note_id FROM notes_fts WHERE notes_fts MATCH 'first'")->fetchAll();
        $this->assertCount(1, $hit);
        $this->assertSame('hello-world-2', notesCreateNote(['title' => 'Hello World'], $this->uid, $this->db)['slug']);
        $this->assertNull(notesGetNote(999, $this->db));
        $this->assertSame(1, $this->db->query("SELECT COUNT(*) FROM audit_logs WHERE action='note.create'")->fetchColumn() - 1);
    }

    public function testTitleDerivationAndProvenance(): void
    {
        $a = notesCreateNote(['body_md' => "\n\n## My Heading\nrest"], $this->uid, $this->db);
        $this->assertSame('My Heading', $a['title']);
        $this->assertSame('Untitled', notesCreateNote([], $this->uid, $this->db)['title']);
        $c = notesCreateNote([
            'title' => 'Clip', 'source_type' => 'web_clip', 'source_ref' => 'ref-1', 'source_url' => 'https://example.com/a?b=1',
            'is_pinned' => true, 'is_archived' => '0', 'note_type' => 'clipping',
        ], $this->uid, $this->db);
        $this->assertSame('web_clip', $c['source_type']);
        $this->assertSame('ref-1', $c['source_ref']);
        $this->assertSame('https://example.com/a?b=1', $c['source_url']);
        $this->assertTrue($c['is_pinned']);
        $this->assertSame('web_clip', notesListRevisions($c['id'], 1, 0, false, $this->db)[0]['source_type']);
        $cleared = notesUpdateNote($c['id'], ['source_ref' => '', 'source_url' => ''], $this->uid, null, $this->db);
        $this->assertNull($cleared['source_ref']);
        $this->assertNull($cleared['source_url']);
    }

    /** @return array<string,array{0:array}> */
    public static function badNoteInputs(): array
    {
        return [
            'title type' => [['title' => ['x']]],
            'title long' => [['title' => str_repeat('x', 301)]],
            'body type' => [['body_md' => 5]],
            'body big' => [['body_md' => str_repeat('x', 1048577)]],
            'notebook id' => [['notebook_id' => 'abc']],
            'notebook zero' => [['notebook_id' => 0]],
            'note type' => [['note_type' => 'bogus']],
            'source type' => [['source_type' => 'robot']],
            'source url' => [['source_url' => 'javascript:alert(1)']],
            'source ref' => [['source_ref' => str_repeat('r', 501)]],
            'pinned' => [['is_pinned' => 'maybe']],
            'daily date' => [['note_type' => 'daily', 'daily_date' => '2026-02-30']],
            'daily date type' => [['note_type' => 'daily', 'daily_date' => 20260101]],
            'bool float' => [['is_archived' => 1.5]],
        ];
    }

    /** @dataProvider badNoteInputs */
    #[\PHPUnit\Framework\Attributes\DataProvider('badNoteInputs')]
    public function testCreateValidation(array $data): void
    {
        $this->expectException(\NotesValidationException::class);
        notesCreateNote($data + ['title' => 'ok'], $this->uid, $this->db);
    }

    public function testCreateInMissingNotebook(): void
    {
        $this->expectDomain(\NotesNotFoundException::class, 'notebook.not_found', fn() => notesCreateNote(['title' => 'x', 'notebook_id' => 999], $this->uid, $this->db));
    }

    public function testDailyNotes(): void
    {
        $d = notesCreateNote(['title' => 'Today', 'note_type' => 'daily', 'daily_date' => '2026-03-04'], $this->uid, $this->db);
        $this->assertSame('2026-03-04', $d['daily_date']);
        $this->assertTrue(notesGetNotebook($d['notebook_id'], $this->db)['is_daily']);
        $this->expectDomain(\NotesStateException::class, 'note.daily_exists', fn() => notesCreateNote(['title' => 'Dup', 'note_type' => 'daily', 'daily_date' => '2026-03-04'], $this->uid, $this->db));
    }

    public function testDailyDefaultsToTodayAndUpdateRules(): void
    {
        $d = notesCreateNote(['title' => 'T', 'note_type' => 'daily'], $this->uid, $this->db);
        $this->assertSame(gmdate('Y-m-d'), $d['daily_date']);
        $other = notesCreateNote(['title' => 'Other', 'note_type' => 'daily', 'daily_date' => '2020-01-01'], $this->uid, $this->db);
        $this->expectDomain(\NotesStateException::class, 'note.daily_exists', fn() => notesUpdateNote($other['id'], ['daily_date' => $d['daily_date']], $this->uid, null, $this->db));
    }

    public function testUpdateMovesDailyDateAndConvertsType(): void
    {
        $d = notesCreateNote(['title' => 'D', 'note_type' => 'daily', 'daily_date' => '2020-01-01'], $this->uid, $this->db);
        $moved = notesUpdateNote($d['id'], ['daily_date' => '2020-01-02'], $this->uid, null, $this->db);
        $this->assertSame('2020-01-02', $moved['daily_date']);
        $plain = notesUpdateNote($d['id'], ['note_type' => 'note'], $this->uid, null, $this->db);
        $this->assertNull($plain['daily_date']);
        $nd = notesUpdateNote($d['id'], ['note_type' => 'daily'], $this->uid, null, $this->db);
        $this->assertSame(gmdate('Y-m-d'), $nd['daily_date']);
    }

    public function testUpdateBumpsVersionAndNoopDoesNot(): void
    {
        $n = notesCreateNote(['title' => 'A', 'body_md' => 'x'], $this->uid, $this->db);
        $same = notesUpdateNote($n['id'], ['title' => 'A', 'body_md' => 'x', 'is_pinned' => false], $this->uid2, 1, $this->db);
        $this->assertSame(1, $same['version']);
        $this->assertCount(1, notesListRevisions($n['id'], 50, 0, false, $this->db));

        $u = notesUpdateNote($n['id'], ['title' => 'B', 'is_pinned' => true, 'is_archived' => true, 'change_summary' => 'rename'], $this->uid2, 1, $this->db);
        $this->assertSame(2, $u['version']);
        $this->assertSame($this->uid2, $u['updated_by_user_id']);
        $this->assertSame($this->uid, $u['created_by_user_id']);
        $this->assertTrue($u['is_pinned']);
        $this->assertTrue($u['is_archived']);
        $rev = notesGetRevision($n['id'], 2, $this->db);
        $this->assertSame('rename', $rev['change_summary']);
        $this->assertSame('B', $rev['title']);
        $auto = notesUpdateNote($n['id'], ['body_md' => 'y'], $this->uid, null, $this->db);
        $this->assertSame('Updated: body_md', notesGetRevision($n['id'], 3, $this->db)['change_summary']);
        $this->assertSame('y', $auto['body_md']);
        $this->assertSame('y', $this->fts()[0]['body_md']);
    }

    public function testOptimisticLockConflictCarriesCurrentSnapshot(): void
    {
        $n = notesCreateNote(['title' => 'A', 'body_md' => 'x'], $this->uid, $this->db);
        notesUpdateNote($n['id'], ['body_md' => 'theirs'], $this->uid2, 1, $this->db);
        try {
            notesUpdateNote($n['id'], ['body_md' => 'mine'], $this->uid, 1, $this->db);
            $this->fail('expected conflict');
        } catch (\NotesVersionConflictException $e) {
            $this->assertSame(409, $e->httpStatus);
            $this->assertSame('note.version_conflict', $e->errorCode);
            $this->assertSame(1, $e->expectedVersion);
            $this->assertSame(2, $e->currentNote['version']);
            $this->assertSame('theirs', $e->currentNote['body_md']);
        }
        $this->assertSame('theirs', notesGetNote($n['id'], $this->db)['body_md']);
        $this->assertCount(2, notesListRevisions($n['id'], 50, 0, false, $this->db));
    }

    public function testUpdateErrors(): void
    {
        $n = notesCreateNote(['title' => 'A'], $this->uid, $this->db);
        $this->expectDomain(\NotesNotFoundException::class, 'note.not_found', fn() => notesUpdateNote(999, ['title' => 'x'], $this->uid, null, $this->db));
        $this->expectDomain(\NotesValidationException::class, 'validation.invalid_title', fn() => notesUpdateNote($n['id'], ['title' => '  '], $this->uid, null, $this->db));
        $this->expectDomain(\NotesValidationException::class, 'validation.invalid_change_summary', fn() => notesUpdateNote($n['id'], ['title' => 'x', 'change_summary' => str_repeat('c', 501)], $this->uid, null, $this->db));
        $this->expectDomain(\NotesNotFoundException::class, 'notebook.not_found', fn() => notesUpdateNote($n['id'], ['notebook_id' => 999], $this->uid, null, $this->db));
        notesTrashNote($n['id'], $this->uid, $this->db);
        $this->expectDomain(\NotesStateException::class, 'note.trashed', fn() => notesUpdateNote($n['id'], ['title' => 'x'], $this->uid, null, $this->db));
    }

    public function testMoveBetweenNotebooks(): void
    {
        $n = notesCreateNote(['title' => 'A'], $this->uid, $this->db);
        $nb = notesCreateNotebook(['name' => 'Target'], $this->uid, $this->db);
        $moved = notesUpdateNote($n['id'], ['notebook_id' => $nb['id']], $this->uid, null, $this->db);
        $this->assertSame($nb['id'], $moved['notebook_id']);
        $this->assertSame(1, notesGetNotebook($nb['id'], $this->db)['note_count']);
        // Same-notebook id is a no-op.
        $this->assertSame(2, notesUpdateNote($n['id'], ['notebook_id' => $nb['id']], $this->uid, null, $this->db)['version']);
    }

    public function testAppendValidationAndEmptyBody(): void
    {
        $n = notesCreateNote(['title' => 'A'], $this->uid, $this->db);
        $a = notesAppendToNote($n['id'], 'first', $this->uid, null, ['source_type' => 'agent', 'source_ref' => 'r', 'change_summary' => 'agent add'], $this->db);
        $this->assertSame('first', $a['body_md']);
        $this->assertSame('agent', $a['source_type']);
        $this->assertSame('agent add', notesGetRevision($n['id'], 2, $this->db)['change_summary']);
        $this->expectDomain(\NotesValidationException::class, 'validation.invalid_text', fn() => notesAppendToNote($n['id'], '   ', $this->uid, null, [], $this->db));
    }

    public function testAppendConflict(): void
    {
        $n = notesCreateNote(['title' => 'A'], $this->uid, $this->db);
        notesUpdateNote($n['id'], ['title' => 'B'], $this->uid, null, $this->db);
        $this->expectException(\NotesVersionConflictException::class);
        notesAppendToNote($n['id'], 'x', $this->uid, 1, [], $this->db);
    }

    public function testListFiltersAndPagination(): void
    {
        $nb = notesCreateNotebook(['name' => 'Second'], $this->uid, $this->db);
        notesCreateNote(['title' => 'a', 'is_pinned' => true], $this->uid, $this->db);
        notesCreateNote(['title' => 'b', 'source_type' => 'agent', 'notebook_id' => $nb['id']], $this->uid, $this->db);
        notesCreateNote(['title' => 'c', 'note_type' => 'clipping', 'is_archived' => true], $this->uid, $this->db);
        $d = notesCreateNote(['title' => 'd'], $this->uid2, $this->db);
        notesTrashNote($d['id'], $this->uid2, $this->db);

        $titles = static fn(array $f, $db) => array_column(notesListNotes($f, $db), 'title');
        $this->assertSame('a', $titles([], $this->db)[0], 'pinned first');
        $this->assertCount(2, notesListNotes([], $this->db), 'archived and trashed hidden by default');
        $this->assertSame(['b'], $titles(['notebook_id' => $nb['id']], $this->db));
        $this->assertSame(['a'], $titles(['pinned' => 'true'], $this->db));
        $this->assertSame(['c'], $titles(['archived' => '1'], $this->db));
        $this->assertSame(['d'], $titles(['trashed' => true], $this->db));
        $this->assertCount(4, notesListNotes(['archived' => 'any', 'trashed' => 'any'], $this->db));
        $this->assertSame(['c'], $titles(['note_type' => 'clipping', 'archived' => 'any'], $this->db));
        $this->assertSame(['b'], $titles(['source_type' => 'agent'], $this->db));
        $this->assertCount(2, notesListNotes(['owner_user_id' => $this->uid], $this->db));
        $this->assertCount(0, notesListNotes(['owner_user_id' => $this->uid2], $this->db));
        $this->assertCount(1, notesListNotes(['limit' => 1], $this->db));
        $this->assertCount(1, notesListNotes(['limit' => 1, 'offset' => 1], $this->db));
        $this->assertCount(2, notesListNotes(['limit' => 'x', 'offset' => 'y'], $this->db));
        $this->assertCount(1, notesListNotes(['limit' => 0], $this->db), 'limit clamps to >= 1');
        foreach ([['note_type' => 'x'], ['source_type' => 'x'], ['pinned' => 'x']] as $bad) {
            try {
                notesListNotes($bad, $this->db);
                $this->fail();
            } catch (\NotesValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTrashRestoreAndFts(): void
    {
        $n = notesCreateNote(['title' => 'Findme', 'body_md' => 'needle'], $this->uid, $this->db);
        $this->assertCount(1, $this->fts());
        $t = notesTrashNote($n['id'], $this->uid, $this->db);
        $this->assertNotNull($t['trashed_at']);
        $this->assertSame(1, $t['version']);
        $this->assertCount(0, $this->fts(), 'trashed notes leave the index');
        $this->assertSame($t, notesTrashNote($n['id'], $this->uid, $this->db), 'idempotent');
        $r = notesRestoreNote($n['id'], $this->uid, $this->db);
        $this->assertNull($r['trashed_at']);
        $this->assertCount(1, $this->fts());
        $this->assertSame($r, notesRestoreNote($n['id'], $this->uid, $this->db), 'idempotent');
        $this->expectDomain(\NotesNotFoundException::class, 'note.not_found', fn() => notesTrashNote(999, $this->uid, $this->db));
    }

    public function testRestoreDailyCollision(): void
    {
        $d = notesCreateNote(['title' => 'D', 'note_type' => 'daily', 'daily_date' => '2026-01-01'], $this->uid, $this->db);
        notesTrashNote($d['id'], $this->uid, $this->db);
        notesCreateNote(['title' => 'D2', 'note_type' => 'daily', 'daily_date' => '2026-01-01'], $this->uid, $this->db);
        $this->expectDomain(\NotesStateException::class, 'note.daily_exists', fn() => notesRestoreNote($d['id'], $this->uid, $this->db));
    }

    public function testDeleteForeverRules(): void
    {
        $n = notesCreateNote(['title' => 'Gone', 'body_md' => 'x'], $this->uid, $this->db);
        $this->expectDomain(\NotesStateException::class, 'note.not_trashed', fn() => notesDeleteNoteForever($n['id'], $this->uid, false, $this->db));
        notesTrashNote($n['id'], $this->uid, $this->db);
        notesDeleteNoteForever($n['id'], $this->uid, false, $this->db);
        $this->assertNull(notesGetNote($n['id'], $this->db));
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM note_revisions')->fetchColumn(), 'revisions cascade');
        $this->assertCount(0, $this->fts());

        $m = notesCreateNote(['title' => 'Forced'], $this->uid, $this->db);
        notesDeleteNoteForever($m['id'], $this->uid, true, $this->db);
        $this->assertNull(notesGetNote($m['id'], $this->db));
        $this->expectDomain(\NotesNotFoundException::class, 'note.not_found', fn() => notesDeleteNoteForever($m['id'], $this->uid, true, $this->db));
    }

    public function testFtsIncludesTagsText(): void
    {
        $n = notesCreateNote(['title' => 'Tagged'], $this->uid, $this->db);
        $this->db->prepare("INSERT INTO note_tags (note_id, tag, normalized_tag, created_at) VALUES (?, 'Alpha', 'alpha', 'x'), (?, 'Beta', 'beta', 'x')")->execute([$n['id'], $n['id']]);
        notesUpsertFtsRow($this->db, $n['id']);
        $this->assertSame('Alpha Beta', $this->fts()[0]['tags_text']);
        notesUpsertFtsRow($this->db, 12345);
        $this->assertCount(1, $this->fts());
    }

    public function testTransactionRollsBackOnFailureAndJoinsOuter(): void
    {
        try {
            notesTransaction($this->db, function () {
                notesCreateNote(['title' => 'rolled'], $this->uid, $this->db);
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM notes')->fetchColumn());

        $this->db->beginTransaction();
        notesCreateNote(['title' => 'kept in outer'], $this->uid, $this->db);
        $this->assertTrue($this->db->inTransaction());
        $this->db->rollBack();
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM notes')->fetchColumn());

        // Outer transaction already rolled back by the callback itself.
        try {
            notesTransaction($this->db, function () {
                $this->db->rollBack();
                throw new \RuntimeException('x');
            });
        } catch (\RuntimeException) {
        }
        $this->assertFalse($this->db->inTransaction());
    }

    public function testIntegrationHooksAreCalledWhenDefined(): void
    {
        $GLOBALS['__test_hook_calls'] = [];
        if (!function_exists('notesSyncNoteIndexes')) {
            eval('function notesSyncNoteIndexes(PDO $pdo, int $noteId): void { $GLOBALS["__test_hook_calls"][] = ["sync", $noteId]; }');
        }
        if (!function_exists('notesEmitOutboxEvent')) {
            eval('function notesEmitOutboxEvent(PDO $pdo, string $t, string $et, int $id, array $p, ?int $actor): void { $GLOBALS["__test_hook_calls"][] = [$t, $id, $actor]; }');
        }
        $n = notesCreateNote(['title' => 'H'], $this->uid, $this->db);
        notesUpdateNote($n['id'], ['title' => 'H2'], $this->uid, null, $this->db);
        notesTrashNote($n['id'], $this->uid, $this->db);
        notesRestoreNote($n['id'], $this->uid, $this->db);
        notesDeleteNoteForever($n['id'], $this->uid, true, $this->db);
        $events = array_values(array_filter(array_column($GLOBALS['__test_hook_calls'], 0), fn($x) => $x !== 'sync'));
        $this->assertSame(['note.created', 'note.updated', 'note.trashed', 'note.restored', 'note.deleted'], $events);
        $this->assertCount(4, array_filter($GLOBALS['__test_hook_calls'], fn($c) => $c[0] === 'sync'));
    }

    // ----------------------------------------------------------------- API helpers

    public function testAccessHelpersAndSourceResolution(): void
    {
        $alice = notesGetUserById($this->uid, $this->db);
        $bob = notesGetUserById($this->uid2, $this->db);
        $admin = notesCreateUser(['username' => 'root', 'email' => 'r@example.com', 'password' => 'password-123', 'role' => 'admin'], $this->db);
        $n = notesCreateNote(['title' => 'Private'], $this->uid, $this->db);

        $this->assertSame($n['id'], notesRequireNoteAccess($alice, $n['id'], $this->db)['id']);
        $this->assertSame($n['id'], notesRequireNoteAccess($admin, $n['id'], $this->db)['id']);
        $this->expectDomain(\NotesNotFoundException::class, 'note.not_found', fn() => notesRequireNoteAccess($bob, $n['id'], $this->db));
    }

    public function testAccessHelpersMissing(): void
    {
        $alice = notesGetUserById($this->uid, $this->db);
        $this->expectDomain(\NotesNotFoundException::class, 'note.not_found', fn() => notesRequireNoteAccess($alice, 999, $this->db));
    }

    public function testNotebookAccessHidesOthers(): void
    {
        $bob = notesGetUserById($this->uid2, $this->db);
        $nb = notesCreateNotebook(['name' => 'Mine'], $this->uid, $this->db);
        $this->expectDomain(\NotesNotFoundException::class, 'notebook.not_found', fn() => notesRequireNotebookAccess($bob, $nb['id'], $this->db));
    }

    public function testResolveSourceType(): void
    {
        $this->assertSame('human', notesResolveSourceType(['account_type' => 'human', 'auth_method' => 'session'], null));
        $this->assertSame('api', notesResolveSourceType(['account_type' => 'human', 'auth_method' => 'api_key'], ''));
        $this->assertSame('agent', notesResolveSourceType(['account_type' => 'agent'], null));
        $this->assertSame('agent', notesResolveSourceType(['account_type' => 'agent'], 'human'));
        $this->assertSame('omi', notesResolveSourceType(['account_type' => 'agent'], 'omi'));
        $this->assertSame('human', notesResolveSourceType(['account_type' => 'human'], 'human'));
    }

    public function testApiExceptionMapping(): void
    {
        $cap = function (\Throwable $e): \NotesApiResponse {
            try {
                notesApiHandleException($e);
            } catch (\NotesApiResponse $r) {
                return $r;
            }
            $this->fail('no response');
        };
        $r = $cap(new \NotesVersionConflictException(['version' => 4, 'title' => 't'], 2));
        $this->assertSame(409, $r->status);
        $this->assertSame(4, $r->body['current_version']);
        $this->assertSame('t', $r->body['current_note']['title']);
        $this->assertSame('note.version_conflict', $r->body['error_object']['code']);
        $this->assertSame(2, $r->body['error_object']['details']['expected_version']);
        $this->assertSame(404, $cap(new \NotesNotFoundException('x.nf', 'nope'))->status);
        $this->assertSame(400, $cap(new \NotesValidationException('bad'))->status);
        $this->assertSame(409, $cap(new \NotesStateException('s', 'bad'))->status);
        $this->assertSame(500, $cap(new \RuntimeException('secret'))->status);
        $this->assertStringNotContainsString('secret', json_encode($cap(new \RuntimeException('secret'))->body));
        $pass = new \NotesApiResponse(200, []);
        try {
            notesApiHandleException($pass);
            $this->fail();
        } catch (\NotesApiResponse $same) {
            $this->assertSame($pass, $same);
        }
    }

    public function testParseBool(): void
    {
        foreach ([true, 1, '1', 'TRUE', ' yes ', 'on'] as $t) {
            $this->assertTrue(notesParseBool($t));
        }
        foreach ([false, 0, '0', 'false', 'No', 'off'] as $f) {
            $this->assertFalse(notesParseBool($f));
        }
        foreach ([2, 'maybe', null, [], 1.0] as $bad) {
            try {
                notesParseBool($bad, 'flag');
                $this->fail('accepted ' . json_encode($bad));
            } catch (\NotesValidationException $e) {
                $this->assertSame('validation.invalid_flag', $e->errorCode);
            }
        }
    }
}
