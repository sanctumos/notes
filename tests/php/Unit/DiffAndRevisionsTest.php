<?php
declare(strict_types=1);

namespace SanctumNotes\Tests\Unit;

use PDO;
use SanctumNotes\Tests\TestCase;

final class DiffAndRevisionsTest extends TestCase
{
    private PDO $db;
    private int $uid;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/auth.php';
        require_once __DIR__ . '/../../../public/includes/notes.php';
        $this->db = $this->memDb();
        $this->uid = (int)notesCreateUser(['username' => 'alice', 'email' => 'a@example.com', 'password' => 'password-123'], $this->db)['id'];
    }

    private function apply(array $ops): array
    {
        $old = [];
        $new = [];
        foreach ($ops as $op) {
            if ($op['op'] !== 'add') {
                $old[] = $op['text'];
            }
            if ($op['op'] !== 'del') {
                $new[] = $op['text'];
            }
        }
        return [$old, $new];
    }

    public function testIdenticalAndEmptyInputs(): void
    {
        $this->assertSame([], notesComputeLineDiff('', ''));
        $this->assertSame('', notesFormatUnifiedDiff('a', 'a'));
        $ops = notesComputeLineDiff("a\nb\n", "a\nb\n");
        $this->assertSame(['added' => 0, 'removed' => 0, 'unchanged' => 2], notesDiffStats($ops));
        $this->assertSame(['op' => 'ctx', 'old_line' => 2, 'new_line' => 2, 'text' => 'b'], $ops[1]);
    }

    public function testPureAddAndPureDelete(): void
    {
        $ops = notesComputeLineDiff('', "x\ny\n");
        $this->assertSame(['added' => 2, 'removed' => 0, 'unchanged' => 0], notesDiffStats($ops));
        $this->assertSame(['op' => 'add', 'old_line' => null, 'new_line' => 1, 'text' => 'x'], $ops[0]);
        $ops = notesComputeLineDiff("x\ny\n", '');
        $this->assertSame(['added' => 0, 'removed' => 2, 'unchanged' => 0], notesDiffStats($ops));
        $this->assertSame(['op' => 'del', 'old_line' => 1, 'new_line' => null, 'text' => 'x'], $ops[0]);
        $this->assertSame("--- a\n+++ b\n@@ -0,0 +1,2 @@\n+x\n+y\n", notesFormatUnifiedDiff('', "x\ny\n"));
        $this->assertSame("--- a\n+++ b\n@@ -1,2 +0,0 @@\n-x\n-y\n", notesFormatUnifiedDiff("x\ny\n", ''));
    }

    public function testMiddleChangeReconstructsBothSides(): void
    {
        $old = "one\ntwo\nthree\nfour\nfive\n";
        $new = "one\n2\nthree\nfour\nfive\nsix\n";
        $ops = notesComputeLineDiff($old, $new);
        [$o, $n] = $this->apply($ops);
        $this->assertSame(['one', 'two', 'three', 'four', 'five'], $o);
        $this->assertSame(['one', '2', 'three', 'four', 'five', 'six'], $n);
        $this->assertSame(['added' => 2, 'removed' => 1, 'unchanged' => 4], notesDiffStats($ops));
        $del = array_values(array_filter($ops, fn($x) => $x['op'] === 'del'))[0];
        $this->assertSame(2, $del['old_line']);
    }

    public function testLcsInterleavedChanges(): void
    {
        $old = "a\nb\nc\nd\ne\nf\ng\n";
        $new = "a\nX\nc\nd\nY\nf\ng\nZ\n";
        [$o, $n] = $this->apply(notesComputeLineDiff($old, $new));
        $this->assertSame(['a', 'b', 'c', 'd', 'e', 'f', 'g'], $o);
        $this->assertSame(['a', 'X', 'c', 'd', 'Y', 'f', 'g', 'Z'], $n);
    }

    public function testCrlfNormalisedAndTrailingNewlineIsAChange(): void
    {
        $this->assertSame('', notesFormatUnifiedDiff("a\r\nb\r\n", "a\nb\n"));
        $ops = notesComputeLineDiff("a\nb", "a\nb\n");
        $this->assertSame(['added' => 1, 'removed' => 1, 'unchanged' => 1], notesDiffStats($ops));
        $u = notesFormatUnifiedDiff("a\nb", "a\nb\n");
        $this->assertStringContainsString("-b\n\\ No newline at end of file\n+b\n", $u);
        $u = notesFormatUnifiedDiff("a\nb\n", "a\nb");
        $this->assertStringContainsString("-b\n+b\n\\ No newline at end of file\n", $u);
        // Both lack the final newline and the last line is shared context.
        $u = notesFormatUnifiedDiff("x\nsame", "y\nsame");
        $this->assertStringContainsString(" same\n\\ No newline at end of file\n", $u);
    }

    public function testMultibyteUtf8(): void
    {
        $old = "héllo\n世界\n🙂 emoji\n";
        $new = "héllo\n世界!\n🙂 emoji\n";
        $ops = notesComputeLineDiff($old, $new);
        $this->assertSame(['added' => 1, 'removed' => 1, 'unchanged' => 2], notesDiffStats($ops));
        $u = notesFormatUnifiedDiff($old, $new);
        $this->assertStringContainsString("-世界\n+世界!\n", $u);
        $this->assertTrue(mb_check_encoding($u, 'UTF-8'));
    }

    public function testUnifiedHunksSplitWithContextAndLabels(): void
    {
        $lines = range(1, 30);
        $old = implode("\n", $lines) . "\n";
        $changed = $lines;
        $changed[1] = 'two';
        $changed[27] = 'twenty-eight';
        $new = implode("\n", $changed) . "\n";
        $u = notesFormatUnifiedDiff($old, $new, 'v1', 'v2', 2);
        $this->assertStringStartsWith("--- v1\n+++ v2\n", $u);
        $this->assertSame(2, substr_count($u, '@@ -'));
        $this->assertStringContainsString("@@ -1,4 +1,4 @@\n 1\n-2\n+two\n 3\n 4\n", $u);
        $this->assertStringContainsString("@@ -26,5 +26,5 @@", $u);
        // Zero context still works.
        $this->assertStringContainsString("@@ -2 +2 @@\n-2\n+two\n", notesFormatUnifiedDiff($old, $new, 'a', 'b', 0));
        $d = notesDiffTexts($old, $new);
        $this->assertSame(['added' => 2, 'removed' => 2, 'unchanged' => 28], $d['stats']);
    }

    public function testHugeInputFallsBackToReplace(): void
    {
        $a = [];
        $b = [];
        for ($i = 0; $i < 2200; $i++) {
            $a[] = "old $i";
            $b[] = "new $i";
        }
        $ops = notesComputeLineDiff(implode("\n", $a), implode("\n", $b));
        $this->assertSame(2200, notesDiffStats($ops)['removed']);
        $this->assertSame(2200, notesDiffStats($ops)['added']);
    }

    public function testRevisionsAreCreatedForEveryWriteAndNeverMutated(): void
    {
        $note = notesCreateNote(['title' => 'T', 'body_md' => "a\n"], $this->uid, $this->db);
        $n2 = notesUpdateNote($note['id'], ['body_md' => "a\nb\n"], $this->uid, 1, $this->db);
        $n3 = notesAppendToNote($note['id'], 'c', $this->uid, 2, [], $this->db);
        $this->assertSame(3, $n3['version']);
        $this->assertSame("a\nb\n\nc", $n3['body_md']);

        $revs = notesListRevisions($note['id'], 50, 0, false, $this->db);
        $this->assertSame([3, 2, 1], array_column($revs, 'version'));
        $this->assertArrayNotHasKey('body_md', $revs[0]);
        $this->assertSame('Created', $revs[2]['change_summary']);
        $this->assertSame('Appended text', $revs[0]['change_summary']);
        $withBody = notesListRevisions($note['id'], 1, 1, true, $this->db);
        $this->assertSame("a\nb\n", $withBody[0]['body_md']);

        $before = $this->db->query('SELECT * FROM note_revisions ORDER BY id')->fetchAll();
        $restored = notesRestoreRevision($note['id'], 1, $this->uid, 3, $this->db);
        $this->assertSame(4, $restored['version']);
        $this->assertSame("a\n", $restored['body_md']);
        $after = $this->db->query('SELECT * FROM note_revisions ORDER BY id')->fetchAll();
        $this->assertCount(4, $after);
        $this->assertSame($before, array_slice($after, 0, 3), 'past revisions must be untouched');
        $this->assertSame('Restored from version 1', $after[3]['change_summary']);

        // Restoring identical content still yields a new version.
        $again = notesRestoreRevision($note['id'], 4, $this->uid, null, $this->db);
        $this->assertSame(5, $again['version']);
        $this->assertSame(5, $n2['version'] + 3);
    }

    public function testRestoreRevisionErrors(): void
    {
        $note = notesCreateNote(['title' => 'T'], $this->uid, $this->db);
        try {
            notesRestoreRevision($note['id'], 9, $this->uid, null, $this->db);
            $this->fail();
        } catch (\NotesNotFoundException $e) {
            $this->assertSame('revision.not_found', $e->errorCode);
        }
        $this->expectException(\NotesNotFoundException::class);
        notesRestoreRevision(999, 1, $this->uid, null, $this->db);
    }

    public function testDiffRevisions(): void
    {
        $note = notesCreateNote(['title' => 'One', 'body_md' => "a\nb\n"], $this->uid, $this->db);
        notesUpdateNote($note['id'], ['title' => 'Two', 'body_md' => "a\nc\n"], $this->uid, null, $this->db);

        $d = notesDiffRevisions($note['id'], null, null, $this->db);
        $this->assertSame([1, 2], [$d['from_version'], $d['to_version']]);
        $this->assertTrue($d['title_changed']);
        $this->assertSame(['added' => 1, 'removed' => 1, 'unchanged' => 1], $d['stats']);
        $this->assertStringContainsString("--- v1\n+++ v2\n", $d['unified']);

        $first = notesDiffRevisions($note['id'], 0, 1, $this->db);
        $this->assertSame(['added' => 2, 'removed' => 0, 'unchanged' => 0], $first['stats']);
        $this->assertSame('', $first['from_title']);

        $this->assertFalse(notesDiffRevisions($note['id'], 2, 2, $this->db)['title_changed']);
        $this->assertNull(notesGetRevision($note['id'], 7, $this->db));
        $this->assertSame('One', notesGetRevision($note['id'], 1, $this->db)['title']);
    }

    public function testDiffRevisionsErrors(): void
    {
        $note = notesCreateNote(['title' => 'One'], $this->uid, $this->db);
        try {
            notesDiffRevisions($note['id'], 1, 5, $this->db);
            $this->fail();
        } catch (\NotesNotFoundException $e) {
            $this->assertSame('revision.not_found', $e->errorCode);
        }
        $this->expectException(\NotesValidationException::class);
        notesDiffRevisions($note['id'], -1, 1, $this->db);
    }
}
