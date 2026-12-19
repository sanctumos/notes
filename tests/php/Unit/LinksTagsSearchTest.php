<?php
declare(strict_types=1);

namespace SanctumNotes\Tests\Unit;

use PDO;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use SanctumNotes\Tests\TestCase;

// Separate processes: this suite loads the real notesSyncNoteIndexes(), which would otherwise shadow the
// stub that NotesCrudTest::testIntegrationHooksAreCalledWhenDefined installs in the shared process.
#[RunTestsInSeparateProcesses]
final class LinksTagsSearchTest extends TestCase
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
        require_once __DIR__ . '/../../../public/includes/notes.php';
        require_once __DIR__ . '/../../../public/includes/search.php';
        $this->db = $this->memDb();
        $GLOBALS['__notes_db'] = $this->db;
        $this->alice = notesCreateUser(['username' => 'alice', 'email' => 'a@example.com', 'password' => 'password-123'], $this->db);
        $this->bob = notesCreateUser(['username' => 'bob', 'email' => 'b@example.com', 'password' => 'password-123'], $this->db);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__notes_test_mode']);
        $_SERVER = [];
        parent::tearDown();
    }

    private function mk(string $title, string $body = '', ?array $user = null, array $extra = []): array
    {
        return notesCreateNote(['title' => $title, 'body_md' => $body] + $extra, (int)($user ?? $this->alice)['id'], $this->db);
    }

    private function ids(array $res): array
    {
        return array_map(static fn(array $i): int => $i['id'], $res['items']);
    }

    private function search(string $q, array $opts = [], ?array $user = null): array
    {
        return notesSearchNotes($this->db, $user ?? $this->alice, $q, $opts);
    }

    // ------------------------------------------------------------ extraction

    public function testStripCodeBlocksKeepsOffsets(): void
    {
        $md = "a [[Real]]\n```php\n[[Fake]] #define\n```\nb `[[Inline]] #x` c\n~~~\n#tilde [[T]]\n~~~\n";
        $out = notesStripCodeBlocks($md);
        $this->assertSame(strlen($md), strlen($out));
        foreach (['Fake', '#define', 'Inline', '#x', '#tilde', '[[T]]'] as $needle) {
            $this->assertStringNotContainsString($needle, $out);
        }
        $this->assertStringContainsString('[[Real]]', $out);
        $this->assertSame("x\n   \n    ", notesStripCodeBlocks("x\n```\ncode"), 'unclosed fence runs to end of document');
        $this->assertSame('``a', notesStripCodeBlocks('``a'), 'unbalanced backticks are left alone');
    }

    public function testExtractWikiLinks(): void
    {
        $md = "See [[Project Alpha]], [[ project alpha |the alpha]], [[Beta|Display Alias]], [[ ]], [[]], `[[Code]]`\n```\n[[Fenced]]\n```\n[[Ünïcode Page]]";
        $links = notesExtractWikiLinks($md);
        $this->assertSame(['project alpha', 'beta', 'ünïcode page'], array_column($links, 'normalized'));
        $this->assertSame('Project Alpha', $links[0]['target']);
        $this->assertSame('Project Alpha', $links[0]['text']);
        $this->assertSame('Display Alias', $links[1]['text']);
        $this->assertSame('Beta', $links[1]['target']);
        $this->assertSame([], notesExtractWikiLinks('no links [x] here'));
        $this->assertSame([], notesExtractWikiLinks('[[' . str_repeat('a', 201) . ']]'));
    }

    public function testExtractTags(): void
    {
        $md = <<<'MD'
# Heading
## Another heading
Tags: #Work #parent/child #multi-word #work again, (#paren) and #snake_case.
Not tags: https://example.com/page#anchor, www.foo.com/#frag, [link](http://x.y/#z), a#b, #fff #0047ff #ABCDEF #deadbeef #123 &#39; ##double
`#define X` and [[Page #hash]]
```
#fenced
```
Trailing #dash- and #ünï #a/b/c
MD;
        $this->assertSame(
            ['work', 'parent/child', 'multi-word', 'paren', 'snake_case', 'dash', 'ünï', 'a/b/c'],
            notesExtractTags($md)
        );
        $this->assertSame([], notesExtractTags('nothing'));
        $this->assertSame([], notesExtractTags('#' . str_repeat('a', 101)));
    }

    // ------------------------------------------------------------ sync / links

    public function testSyncIndexesLinksTagsAndFtsTagsText(): void
    {
        $target = $this->mk('Target Note');
        $n = $this->mk('Source', "Links [[target note]] and [[Missing|alias]] #alpha #beta/gamma `#nope [[no]]`");
        $links = $this->db->query("SELECT * FROM note_links WHERE source_note_id = {$n['id']} ORDER BY id")->fetchAll();
        $this->assertCount(2, $links);
        $this->assertSame((int)$target['id'], (int)$links[0]['target_note_id']);
        $this->assertSame('target note', $links[0]['normalized_target']);
        $this->assertNull($links[1]['target_note_id']);
        $this->assertSame('alias', $links[1]['link_text']);
        $this->assertSame(['alpha', 'beta/gamma'], $this->db->query("SELECT tag FROM note_tags WHERE note_id = {$n['id']} ORDER BY tag")->fetchAll(PDO::FETCH_COLUMN));
        $fts = $this->db->query("SELECT tags_text FROM notes_fts WHERE CAST(note_id AS INTEGER) = {$n['id']}")->fetchColumn();
        $this->assertSame('alpha beta/gamma', $fts);

        // Update removes stale links/tags.
        notesUpdateNote((int)$n['id'], ['body_md' => 'only #omega'], (int)$this->alice['id'], null, $this->db);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM note_links WHERE source_note_id = {$n['id']}")->fetchColumn());
        $this->assertSame('omega', $this->db->query("SELECT tags_text FROM notes_fts WHERE CAST(note_id AS INTEGER) = {$n['id']}")->fetchColumn());
    }

    public function testResolvesBySlugAndTitleAndPrefersTitle(): void
    {
        $a = $this->mk('Meeting Notes');          // slug meeting-notes
        $b = $this->mk('Other', 'x');
        $this->db->prepare('UPDATE notes SET slug = :s WHERE id = :id')->execute([':s' => 'quarterly', ':id' => $b['id']]);
        $c = $this->mk('Quarterly');               // title match beats slug match of $b
        $src = $this->mk('Src', '[[meeting-notes]] [[QUARTERLY]]');
        $targets = $this->db->query("SELECT normalized_target, target_note_id FROM note_links WHERE source_note_id = {$src['id']} ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertSame((int)$a['id'], (int)$targets['meeting-notes']);
        $this->assertSame((int)$c['id'], (int)$targets['quarterly']);
    }

    public function testLinksDoNotCrossOwnersAndSkipTrashed(): void
    {
        $this->mk('Shared Title', '', $this->bob);
        $src = $this->mk('Src', '[[Shared Title]]');
        $this->assertNull($this->db->query("SELECT target_note_id FROM note_links WHERE source_note_id = {$src['id']}")->fetchColumn());

        $mine = $this->mk('Shared Title');
        $this->assertSame((int)$mine['id'], (int)$this->db->query("SELECT target_note_id FROM note_links WHERE source_note_id = {$src['id']}")->fetchColumn(), 'creating the target resolves dangling links');

        notesTrashNote((int)$mine['id'], (int)$this->alice['id'], $this->db);
        $this->assertNull($this->db->query("SELECT target_note_id FROM note_links WHERE source_note_id = {$src['id']}")->fetchColumn(), 'trashing detaches');
        notesRestoreNote((int)$mine['id'], (int)$this->alice['id'], $this->db);
        $this->assertSame((int)$mine['id'], (int)$this->db->query("SELECT target_note_id FROM note_links WHERE source_note_id = {$src['id']}")->fetchColumn(), 'restoring reattaches');
    }

    public function testRenameRelinks(): void
    {
        $target = $this->mk('Old Name');
        $src = $this->mk('Src', '[[Old Name]] and [[New Name]]');
        $q = "SELECT normalized_target, target_note_id FROM note_links WHERE source_note_id = {$src['id']} ORDER BY id";
        $this->assertSame([(int)$target['id'], 0], array_map('intval', array_column($this->db->query($q)->fetchAll(), 'target_note_id')));

        notesUpdateNote((int)$target['id'], ['title' => 'New Name'], (int)$this->alice['id'], null, $this->db);
        $rows = $this->db->query($q)->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertNull($rows['old name'], 'old link now dangling');
        $this->assertSame((int)$target['id'], (int)$rows['new name'], 'new link resolved');
    }

    public function testSelfLinkAndDeleteForever(): void
    {
        $n = $this->mk('Loop', 'see [[Loop]]');
        $this->assertSame((int)$n['id'], (int)$this->db->query("SELECT target_note_id FROM note_links WHERE source_note_id = {$n['id']}")->fetchColumn());
        $t = $this->mk('Gone');
        $s = $this->mk('S', '[[Gone]]');
        notesDeleteNoteForever((int)$t['id'], (int)$this->alice['id'], true, $this->db);
        $this->assertNull($this->db->query("SELECT target_note_id FROM note_links WHERE source_note_id = {$s['id']}")->fetchColumn());
        notesSyncNoteIndexes($this->db, 99999); // missing note: no-op
        $this->assertTrue(true);
    }

    public function testTrashedNotesLoseOutgoingIndexes(): void
    {
        $n = $this->mk('T', '[[x]] #tagged');
        notesTrashNote((int)$n['id'], (int)$this->alice['id'], $this->db);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM note_links')->fetchColumn());
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM note_tags')->fetchColumn());
        $this->assertSame([], notesListTags($this->db, $this->alice));
    }

    // ------------------------------------------------------------ backlinks / tags / graph

    public function testBacklinks(): void
    {
        $t = $this->mk('Hub');
        $long = str_repeat('word ', 40) . 'refer to [[Hub|the hub]] here' . str_repeat(' tail', 40);
        $s1 = $this->mk('S1', $long . ' [[Hub]]');
        $s2 = $this->mk('S2', '`[[Hub]]` is code only');
        $s3 = $this->mk('S3', 'short [[Hub]] ünï');
        $this->mk('Out', "[[Hub]] [[Nowhere]] [[hub]]");
        $trashed = $this->mk('Trash', '[[Hub]]');
        notesTrashNote((int)$trashed['id'], (int)$this->alice['id'], $this->db);

        $bl = notesGetBacklinks($this->db, $this->alice, (int)$t['id']);
        $titles = array_column($bl['incoming'], 'title');
        sort($titles);
        $this->assertSame(['Out', 'S1', 'S3'], $titles);
        $byTitle = array_column($bl['incoming'], null, 'title');
        $this->assertStringContainsString('[[Hub|the hub]]', $byTitle['S1']['snippet']);
        $this->assertStringStartsWith('…', $byTitle['S1']['snippet']);
        $this->assertStringEndsWith('…', $byTitle['S1']['snippet']);
        $this->assertSame('short [[Hub]] ünï', $byTitle['S3']['snippet']);

        $out = notesGetBacklinks($this->db, $this->alice, (int)array_search('Out', array_column($bl['incoming'], 'title', 'note_id'), true));
        $this->assertSame([], $out['incoming']);
        $this->assertSame('Hub', $out['outgoing'][0]['title']);
        $this->assertSame(['Nowhere'], array_column($out['unresolved'], 'target'));

        $this->assertSame('', notesLinkSnippet('no links', 'x'));
        $this->assertSame('', notesLinkSnippet('[[a]]', 'b'));
        try {
            notesGetBacklinks($this->db, $this->bob, (int)$t['id']);
            $this->fail('bob must not see alice note');
        } catch (\NotesNotFoundException $e) {
            $this->assertSame('note.not_found', $e->errorCode);
        }
    }

    public function testListTagsAndGraphSummary(): void
    {
        $a = $this->mk('A', '#x #y [[B]] [[Ghost]]');
        $b = $this->mk('B', '#x [[A]] [[Ghost]]');
        $this->mk('Orphan', '#y #z');
        $this->mk('Bob', '#x #bobonly [[A]]', $this->bob);
        $this->assertSame(
            [['tag' => 'x', 'count' => 2], ['tag' => 'y', 'count' => 2], ['tag' => 'z', 'count' => 1]],
            notesListTags($this->db, $this->alice)
        );
        $g = notesGraphSummary($this->db, $this->alice);
        $this->assertSame(3, $g['total_notes']);
        $this->assertSame(2, $g['linked_notes']);
        $this->assertSame(1, $g['orphan_notes']);
        $this->assertSame(2, $g['resolved_links']);
        $this->assertSame(2, $g['unresolved_links']);
        $this->assertSame([['target' => 'Ghost', 'normalized' => 'ghost', 'mentions' => 2, 'source_notes' => 2]], $g['unresolved_targets']);
        $this->assertSame(0, notesGraphSummary($this->db, ['id' => 9999])['total_notes']);
        unset($a, $b);
    }

    // ------------------------------------------------------------ query parsing / sanitizing

    public function testParseSearchQuery(): void
    {
        $p = notesParseSearchQuery('hello notebook:Work tag:#Foo tag:foo tag:bar type:daily source:Agent pinned:true world');
        $this->assertSame('hello world', $p['text']);
        $this->assertSame(['notebook' => 'work', 'tags' => ['foo', 'bar'], 'type' => 'daily', 'source' => 'agent', 'pinned' => true], $p['filters']);
        $p = notesParseSearchQuery('pinned:0 notebook:"my book" tag: type: x');
        $this->assertSame('x', $p['text']);
        $this->assertSame('my book', $p['filters']['notebook']);
        $this->assertFalse($p['filters']['pinned']);
        $p = notesParseSearchQuery('pinned:maybe urgent:yes mytype:note');
        $this->assertNull($p['filters']['pinned']);
        $this->assertSame('urgent:yes mytype:note', $p['text']);
        $this->assertSame('', notesParseSearchQuery('')['text']);
    }

    public function testSanitizeFtsQuery(): void
    {
        $this->assertSame('"foo" "bar"', notesSanitizeFtsQuery('foo   bar'));
        $this->assertSame('"foo bar" "baz"', notesSanitizeFtsQuery('"foo bar" baz'));
        $this->assertSame('"fo"*', notesSanitizeFtsQuery('fo*'));
        $this->assertSame('"OR" "NOT" "a b"', notesSanitizeFtsQuery('OR NOT a:b'));
        $this->assertSame('"x"', notesSanitizeFtsQuery('"x'));
        $this->assertSame('', notesSanitizeFtsQuery('  - ^ ( ) " * : '));
        $this->assertSame('', notesSanitizeFtsQuery(''));
        $this->assertCount(32, explode('" "', trim(notesSanitizeFtsQuery(implode(' ', range(1, 100))), '"')));

        // Hostile input must never throw an FTS5 syntax error.
        $this->mk('Hostile', 'quote " star * caret ^ colon : paren ( ) minus - OR AND NOT NEAR');
        foreach (['"', '*', '^', ':', '(', ')', '-', 'OR', 'AND', 'NOT', 'a OR', 'NOT a', '"unbalanced', 'title:foo', 'foo AND (bar', '-foo', 'NEAR(a b)', '{x}', '\\', "a'b", '😀', 'col:*', '^caret'] as $q) {
            $res = $this->search($q);
            $this->assertIsArray($res['items'], $q);
        }
        $this->assertCount(1, $this->search('caret')['items']);
        $this->assertCount(1, $this->search('NOT')['items'], 'operator words are plain terms');
    }

    // ------------------------------------------------------------ search

    public function testBm25RankingAndHighlight(): void
    {
        $weak = $this->mk('Gamma', 'filler ' . str_repeat('lorem ipsum ', 30) . 'rustacean once');
        $strong = $this->mk('Rustacean rustacean', 'rustacean rustacean');
        $none = $this->mk('Else', 'nothing');
        $res = $this->search('rustacean');
        $this->assertSame([(int)$strong['id'], (int)$weak['id']], $this->ids($res));
        $this->assertSame(2, $res['total']);
        $this->assertSame('rustacean', $res['query']);
        $this->assertGreaterThan($res['items'][1]['score'], $res['items'][0]['score']);
        $this->assertSame('html', $res['items'][0]['snippet_format']);
        $this->assertStringContainsString('<mark>rustacean</mark>', $res['items'][0]['snippet']);
        $this->assertArrayNotHasKey('body_md', $res['items'][0]);
        $this->assertNotContains((int)$none['id'], $this->ids($res));
    }

    public function testSnippetsAreHtmlEscapedAndPlainModeHasNoMarkup(): void
    {
        $this->mk('XSS', 'before <script>alert(1)</script> needle & after');
        $html = $this->search('needle')['items'][0]['snippet'];
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('<mark>needle</mark>', $html);

        $plain = $this->search('needle', ['snippets_only' => true])['items'][0];
        $this->assertSame('text', $plain['snippet_format']);
        $this->assertStringNotContainsString('<mark>', $plain['snippet']);
        $this->assertStringContainsString('<script>', $plain['snippet'], 'plain text is not escaped, clients must treat as text');
        $this->assertStringContainsString('needle', $plain['snippet']);
        $this->assertStringNotContainsString("\u{E000}", $plain['snippet']);

        $this->mk('Long', 'needle ' . str_repeat('x', 5000), null);
        foreach ($this->search('needle', ['snippets_only' => true])['items'] as $i) {
            $this->assertLessThanOrEqual(260, mb_strlen($i['snippet']));
        }
        $this->assertSame('plain', notesPlainExcerpt("  plain \n "));
        $this->assertStringEndsWith('…', notesPlainExcerpt(str_repeat('a', 500)));
    }

    public function testFiltersAndCombinations(): void
    {
        $work = notesCreateNotebook(['name' => 'Work'], (int)$this->alice['id'], $this->db);
        $a = $this->mk('Alpha plan', 'launch #work/project #urgent', null, ['notebook_id' => $work['id'], 'is_pinned' => true]);
        $b = $this->mk('Beta plan', 'launch #work', null, ['source_type' => 'agent', 'note_type' => 'clipping']);
        $c = $this->mk('Gamma', 'unrelated #other');
        $this->mk('Bob plan', 'launch #work', $this->bob);
        $trashed = $this->mk('Trashed plan', 'launch #work');
        notesTrashNote((int)$trashed['id'], (int)$this->alice['id'], $this->db);

        $this->assertEqualsCanonicalizing([$a['id'], $b['id']], $this->ids($this->search('tag:work')), 'filter only; parent tag matches children');
        $this->assertSame([$a['id']], $this->ids($this->search('tag:work/project')));
        $this->assertSame([$a['id']], $this->ids($this->search('tag:work tag:urgent')));
        $this->assertSame([$a['id']], $this->ids($this->search('plan notebook:work')));
        $this->assertSame([$a['id']], $this->ids($this->search('', ['notebook' => 'work'])));
        $this->assertSame([$a['id']], $this->ids($this->search('launch pinned:1')));
        $this->assertSame([$a['id']], $this->ids($this->search('launch', ['pinned' => 'true'])));
        $this->assertSame([$b['id']], $this->ids($this->search('plan source:agent')));
        $this->assertSame([$b['id']], $this->ids($this->search('plan', ['type' => 'clipping'])));
        $this->assertSame([$b['id']], $this->ids($this->search('plan', ['source' => 'agent', 'tag' => ['#Work']])));
        $this->assertSame([$c['id']], $this->ids($this->search('tag:other')));
        $this->assertSame([], $this->ids($this->search('tag:wor')));
        $this->assertSame([], $this->ids($this->search('tag:w%')), 'LIKE wildcards are escaped');
        $this->assertCount(3, $this->search('')['items'], 'empty query lists live notes');
        $this->assertSame($a['id'], $this->search('')['items'][0]['id'], 'pinned first');
        $r = $this->search('tag:work');
        $byId = array_column($r['items'], null, 'id');
        $this->assertSame(['urgent', 'work/project'], $byId[$a['id']]['tags']);
        $this->assertSame(['work'], $byId[$b['id']]['tags']);
        $this->assertEquals(['tags' => ['work'], 'notebook' => null, 'type' => null, 'source' => null, 'pinned' => null], $r['filters']);
        $this->assertNotEmpty($r['items'][0]['snippet']);

        foreach ([['type:bogus'], ['source:bogus']] as [$q]) {
            try {
                $this->search($q);
                $this->fail($q);
            } catch (\NotesValidationException $e) {
                $this->assertStringStartsWith('validation.invalid_', $e->errorCode);
            }
        }
    }

    public function testPaginationAndTagsChangeReindexesFts(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->mk("Paged $i", 'paged body');
        }
        $p1 = $this->search('paged', ['limit' => 2, 'offset' => 0]);
        $p2 = $this->search('paged', ['limit' => '2', 'offset' => '2']);
        $this->assertSame(5, $p1['total']);
        $this->assertCount(2, $p1['items']);
        $this->assertSame([], array_intersect($this->ids($p1), $this->ids($p2)));
        $this->assertCount(5, $this->search('paged', ['limit' => 9999])['items']);
        $this->assertCount(1, $this->search('paged', ['limit' => 0])['items'], 'limit floor is 1');
        $this->assertCount(5, $this->search('paged', ['limit' => 'abc', 'offset' => -4])['items']);

        $n = $this->mk('Tagged', 'text #uniquetagword');
        $this->assertSame([(int)$n['id']], $this->ids($this->search('uniquetagword')), 'tags_text is searchable');
    }

    // ------------------------------------------------------------ reindex

    public function testReindexAll(): void
    {
        $t = $this->mk('Target');
        $this->mk('Src', '[[Target]] [[Gone]] #tag1');
        $dead = $this->mk('Dead', '[[Target]] #dead');
        notesTrashNote((int)$dead['id'], (int)$this->alice['id'], $this->db);
        $this->mk('Bobs', '#bob', $this->bob);

        // Corrupt all derived data.
        $this->db->exec("DELETE FROM notes_fts; DELETE FROM note_tags; UPDATE note_links SET target_note_id = NULL;");
        $this->db->exec("INSERT INTO note_links (source_note_id, target_title, normalized_target, link_text, created_at) VALUES ({$t['id']}, 'junk', 'junk', 'junk', 'now')");

        $r = notesReindexAllFts($this->db);
        $this->assertSame(['notes' => 4, 'links' => 2, 'tags' => 2, 'fts_rows' => 3], $r);
        $this->assertSame($r, notesReindexAllFts($this->db), 'idempotent');
        $this->assertCount(1, $this->search('tag:tag1')['items']);
        $this->assertSame([(int)$t['id']], array_map('intval', $this->db->query('SELECT target_note_id FROM note_links WHERE target_note_id IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN)));
        $this->assertSame('tag1', $this->db->query("SELECT tags_text FROM notes_fts WHERE title = 'Src'")->fetchColumn());
    }

    public function testReindexCli(): void
    {
        $script = __DIR__ . '/../../../tools/reindex-fts.php';
        $db = notesOpenDb($this->tmpDir . '/cli.db');
        $uid = (int)notesCreateUser(['username' => 'cliuser', 'email' => 'c@example.com', 'password' => 'password-123'], $db)['id'];
        $n = notesCreateNote(['title' => 'CLI note', 'body_md' => 'hello #clitag [[Nope]]'], $uid, $db);
        $db->exec('DELETE FROM notes_fts; DELETE FROM note_tags; DELETE FROM note_links;');
        unset($db);

        [$code, $out] = $this->runPhp($script);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Reindexed 1 notes: 1 FTS rows, 1 links, 1 tags.', $out);
        [$code2, $out2] = $this->runPhp($script);
        $this->assertSame(0, $code2);
        $this->assertSame($out, $out2);

        $db = notesOpenDb($this->tmpDir . '/cli.db');
        $this->assertSame('clitag', $db->query("SELECT tags_text FROM notes_fts WHERE CAST(note_id AS INTEGER) = {$n['id']}")->fetchColumn());

        [$code3, , $err] = $this->runPhp($script, [], ['NOTES_DB_PATH' => '/proc/nonexistent/x.db']);
        $this->assertNotSame(0, $code3);
        $this->assertNotSame('', $err . $out);
    }
}
