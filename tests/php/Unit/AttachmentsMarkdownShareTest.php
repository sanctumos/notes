<?php
declare(strict_types=1);

namespace SanctumNotes\Tests\Unit;

use PDO;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use SanctumNotes\Tests\TestCase;

// Separate processes: markdown_io loads the real notesSyncNoteIndexes(), which would shadow the stub that
// NotesCrudTest::testIntegrationHooksAreCalledWhenDefined installs in the shared process.
#[RunTestsInSeparateProcesses]
final class AttachmentsMarkdownShareTest extends TestCase
{
    private const PNG_B64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private PDO $db;
    private array $admin;
    private array $alice;
    private array $bob;
    private array $bot;
    private array $nb;
    private string $uploadDir;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__notes_test_mode'] = true;
        $_SERVER = ['REQUEST_METHOD' => 'GET'];
        foreach (['api_auth', 'agent_policies', 'rate_limit', 'sharing', 'attachments', 'markdown_io'] as $inc) {
            require_once __DIR__ . '/../../../public/includes/' . $inc . '.php';
        }
        $this->db = $this->memDb();
        $GLOBALS['__notes_db'] = $this->db;
        $this->uploadDir = $this->tmpDir . '/uploads';
        $GLOBALS['__notes_upload_dir'] = $this->uploadDir;
        $this->admin = notesCreateUser(['username' => 'admin', 'email' => 'ad@example.com', 'password' => 'password-123', 'role' => 'admin'], $this->db);
        $this->alice = notesCreateUser(['username' => 'alice', 'email' => 'a@example.com', 'password' => 'password-123'], $this->db);
        $this->bob = notesCreateUser(['username' => 'bob', 'email' => 'b@example.com', 'password' => 'password-123'], $this->db);
        $this->bot = notesCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'password' => 'password-123', 'account_type' => 'agent'], $this->db);
        $this->nb = notesCreateNotebook(['name' => 'Work'], $this->alice['id'], $this->db);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__notes_test_mode'], $GLOBALS['__notes_upload_dir'], $GLOBALS['__notes_max_upload_bytes']);
        $_SERVER = [];
        $this->rrmdir($this->tmpDir);
        parent::tearDown();
    }

    private function rrmdir(string $dir): void
    {
        foreach (array_merge(glob($dir . '/*') ?: [], glob($dir . '/.[!.]*') ?: []) as $f) {
            is_dir($f) ? $this->rrmdir($f) : @unlink($f);
            @rmdir($f);
        }
    }

    private function note(array $extra = [], ?array $owner = null): array
    {
        $owner ??= $this->alice;
        return notesCreateNote($extra + ['title' => 'Note', 'body_md' => 'body', 'notebook_id' => $this->nb['id']], $owner['id'], $this->db);
    }

    private function file(string $content, string $name): array
    {
        $p = $this->tmpDir . '/' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($p, $content);
        return ['tmp_name' => $p, 'name' => $name, 'size' => strlen($content), 'error' => UPLOAD_ERR_OK];
    }

    private function png(): string
    {
        return base64_decode(self::PNG_B64);
    }

    private function agentFullManage(bool $share): void
    {
        notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'full_manage', null, ['allow_public_share' => $share]);
        $this->nb = notesCreateNotebook(['name' => 'Bot'], $this->bot['id'], $this->db);
    }

    private function expectCode(string $code, callable $fn): void
    {
        try {
            $fn();
            $this->fail("expected $code");
        } catch (\NotesDomainException $e) {
            $this->assertSame($code, $e->errorCode);
        }
    }

    // ----------------------------------------------------------------------------- rate limiter / migration

    public function testRateLimiterSlidingWindow(): void
    {
        $t = 1000000;
        $a = notesCheckRateLimit($this->db, 'k', 2, 60, $t);
        $this->assertTrue($a['allowed']);
        $this->assertSame(1, $a['remaining']);
        $this->assertTrue(notesCheckRateLimit($this->db, 'k', 2, 60, $t + 10)['allowed']);
        $d = notesCheckRateLimit($this->db, 'k', 2, 60, $t + 20);
        $this->assertFalse($d['allowed']);
        $this->assertSame(40, $d['retry_after']);
        $this->assertSame(0, $d['remaining']);
        $this->assertFalse(notesCheckRateLimit($this->db, 'k', 2, 60, $t + 59)['allowed']);
        // first hit slides out of the window; second is still inside
        $this->assertTrue(notesCheckRateLimit($this->db, 'k', 2, 60, $t + 61)['allowed']);
        $this->assertFalse(notesCheckRateLimit($this->db, 'k', 2, 60, $t + 62)['allowed']);
        // other buckets are independent
        $this->assertTrue(notesCheckRateLimit($this->db, 'other', 2, 60, $t + 62)['allowed']);
        // very old rows are purged globally
        notesCheckRateLimit($this->db, 'fresh', 2, 60, $t + 200000);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM rate_limits WHERE bucket_key = 'other'")->fetchColumn());
    }

    public function testRateLimiterRequireThrows429(): void
    {
        notesRequireRateLimit($this->db, 'r', 1, 60, 5000);
        try {
            notesRequireRateLimit($this->db, 'r', 1, 60, 5001);
            $this->fail('expected 429');
        } catch (\NotesRateLimitException $e) {
            $this->assertSame(429, $e->httpStatus);
            $this->assertSame(59, $e->retryAfter);
        }
        // real clock + nested transaction path
        $this->db->beginTransaction();
        $this->assertTrue(notesCheckRateLimit($this->db, 'tx', 1, 60)['allowed']);
        $this->db->rollBack();
        $this->expectException(\InvalidArgumentException::class);
        notesCheckRateLimit($this->db, '', 1, 60);
    }

    public function testRateLimitRollbackOnFailure(): void
    {
        $this->db->exec('DROP TABLE rate_limits');
        $this->db->exec('CREATE TABLE rate_limits (id INTEGER PRIMARY KEY, bucket_key TEXT NOT NULL, hit_at INTEGER NOT NULL, extra TEXT NOT NULL)');
        $this->expectException(\PDOException::class);
        try {
            notesCheckRateLimit($this->db, 'x', 5, 60);
        } finally {
            $this->assertFalse($this->db->inTransaction());
        }
    }

    public function testApiHandlerMaps429WithRetryAfter(): void
    {
        try {
            notesApiHandleExceptionRl(new \NotesRateLimitException(7, 99));
            $this->fail('expected response');
        } catch (\NotesApiResponse $r) {
            $this->assertSame(429, $r->status);
            $this->assertSame('7', $r->extraHeaders['Retry-After']);
            $this->assertSame('rate_limit.exceeded', $r->body['error_object']['code']);
        }
        try {
            notesApiHandleExceptionRl(new \NotesNotFoundException('x.nf', 'nope'));
        } catch (\NotesApiResponse $r) {
            $this->assertSame(404, $r->status);
        }
    }

    public function testMigrationsAndShareColumnsAreIdempotent(): void
    {
        notesRunMigrations($this->db);
        notesRunMigrations($this->db);
        notesEnsureShareColumns($this->db);
        notesEnsureShareColumns($this->db);
        notesRunMigrations($this->db);
        $cols = array_column($this->db->query('PRAGMA table_info(notes)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        $this->assertSame(1, count(array_keys($cols, 'share_allow_md')));
        $this->assertContains('share_created_at', $cols);
        // a brand-new file DB through notesOpenDb also works repeatedly
        $p = $this->tmpDir . '/again.db';
        notesOpenDb($p);
        $db2 = notesOpenDb($p);
        notesEnsureShareColumns($db2);
        $this->assertSame(0, (int)$db2->query('SELECT COUNT(*) FROM rate_limits')->fetchColumn());
    }

    // ----------------------------------------------------------------------------- attachments

    public function testUploadPngAndPdfAndText(): void
    {
        $n = $this->note();
        $a = notesUploadAttachment($this->db, $this->alice, $n['id'], $this->file($this->png(), 'Cat Photo.png'));
        $this->assertSame('image/png', $a['mime_type']);
        $this->assertSame('/api/get-asset.php?id=' . $a['id'], $a['asset_url']);
        $this->assertSame('![Cat Photo.png](/api/get-asset.php?id=' . $a['id'] . ')', $a['markdown']);
        $this->assertSame(hash('sha256', $this->png()), $a['sha256']);
        $stored = $this->db->query('SELECT stored_name FROM note_attachments')->fetchColumn();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}\.png$/', $stored);
        $this->assertFileExists($this->uploadDir . '/' . $stored);
        $this->assertFileExists($this->uploadDir . '/.htaccess');

        $pdf = notesUploadAttachment($this->db, $this->alice, $n['id'], $this->file("%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n", 'doc'));
        $this->assertSame('application/pdf', $pdf['mime_type']);
        $this->assertSame('doc.pdf', $pdf['file_name']);
        $this->assertStringStartsWith('[doc.pdf](', $pdf['markdown']);

        $txt = notesUploadAttachment($this->db, $this->alice, $n['id'], $this->file("hello world\n", 'notes.txt'));
        $this->assertSame('text/plain', $txt['mime_type']);
        $md = notesUploadAttachment($this->db, $this->alice, $n['id'], $this->file("# Title\n\nSome *text*\n", 'readme.md'));
        $this->assertSame('text/markdown', $md['mime_type']);
        $jpgName = notesUploadAttachment($this->db, $this->alice, $n['id'], $this->file($this->png(), 'x.jpeg'));
        $this->assertSame('x.jpeg.png', $jpgName['file_name']);

        $list = notesListAttachments($this->db, $this->alice, $n['id']);
        $this->assertCount(5, $list);
        $this->assertSame(5, (int)$this->db->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'attachment.upload'")->fetchColumn());
        $this->expectException(\NotesNotFoundException::class);
        notesListAttachments($this->db, $this->bob, $n['id']);
    }

    public function testUploadRejectsDisallowedContent(): void
    {
        $n = $this->note();
        $cases = [
            'html as png' => ['<html><script>alert(1)</script></html>', 'evil.png'],
            'svg' => ['<svg xmlns="http://www.w3.org/2000/svg"><script>1</script></svg>', 'x.svg'],
            'elf' => ["\x7fELF\x02\x01\x01\x00" . str_repeat("\0", 64), 'run.txt'],
            'binary text' => ["abc\0def\0" . str_repeat('x', 20), 'a.txt'],
            'bad utf8 text' => ["caf\xE9 \xFF\xFE broken", 'b.txt'],
            'php' => ['<?php system($_GET["c"]);', 'shell.php'],
            'zip' => [notesZipBuild(['a.txt' => 'x']), 'a.zip'],
        ];
        foreach ($cases as $label => [$content, $name]) {
            try {
                notesUploadAttachment($this->db, $this->alice, $n['id'], $this->file($content, $name));
                $this->fail("$label should be rejected");
            } catch (\NotesValidationException $e) {
                $this->assertSame('attachment.invalid_type', $e->errorCode, $label);
            }
        }
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM note_attachments')->fetchColumn());
        $this->assertSame([], array_values(array_filter(glob($this->uploadDir . '/*') ?: [])));
    }

    public function testUploadValidation(): void
    {
        $n = $this->note();
        $GLOBALS['__notes_max_upload_bytes'] = 100;
        $this->expectCode('attachment.too_large', fn() => notesUploadAttachment($this->db, $this->alice, $n['id'], $this->file($this->png() . str_repeat('x', 200), 'a.png')));
        unset($GLOBALS['__notes_max_upload_bytes']);
        $this->assertSame(10 * 1024 * 1024, notesMaxUploadBytes());
        $this->expectCode('attachment.too_large', fn() => notesUploadAttachment($this->db, $this->alice, $n['id'], ['error' => UPLOAD_ERR_INI_SIZE]));
        $this->expectCode('attachment.too_large', fn() => notesUploadAttachment($this->db, $this->alice, $n['id'], ['error' => UPLOAD_ERR_FORM_SIZE]));
        $this->expectCode('attachment.missing_file', fn() => notesUploadAttachment($this->db, $this->alice, $n['id'], []));
        $this->expectCode('attachment.missing_file', fn() => notesUploadAttachment($this->db, $this->alice, $n['id'], ['error' => 0, 'tmp_name' => $this->tmpDir . '/nope']));
        $this->expectCode('attachment.empty', fn() => notesUploadAttachment($this->db, $this->alice, $n['id'], $this->file('', 'e.txt')));
        $this->expectCode('note.not_found', fn() => notesUploadAttachment($this->db, $this->bob, $n['id'], $this->file($this->png(), 'a.png')));
        $this->expectCode('note.not_found', fn() => notesUploadAttachment($this->db, $this->alice, 9999, $this->file($this->png(), 'a.png')));
        notesTrashNote($n['id'], $this->alice['id'], $this->db);
        $this->expectCode('note.trashed', fn() => notesUploadAttachment($this->db, $this->alice, $n['id'], $this->file($this->png(), 'a.png')));
    }

    public function testUploadPathTraversalNames(): void
    {
        $n = $this->note();
        foreach (['../../../etc/passwd.png', '..\\..\\win.png', "a\0b.png", '/abs/evil.png', '....png', '"><img src=x>.png', ''] as $name) {
            $a = notesUploadAttachment($this->db, $this->alice, $n['id'], $this->file($this->png(), $name));
            $this->assertStringNotContainsString('/', $a['file_name']);
            $this->assertStringNotContainsString('\\', $a['file_name']);
            $this->assertStringNotContainsString("\0", $a['file_name']);
            $this->assertStringNotContainsString('<', $a['file_name']);
        }
        $files = array_filter(glob($this->uploadDir . '/*') ?: [], 'is_file');
        $this->assertCount(7, $files);
        foreach ($files as $f) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}\.png$/', basename($f));
        }
        $this->assertFileDoesNotExist($this->tmpDir . '/etc/passwd.png');
        $long = notesSanitizeFileName(str_repeat('é', 300));
        $this->assertSame(150, mb_strlen($long));
    }

    public function testDownloadAuthorization(): void
    {
        $n = $this->note();
        $a = notesUploadAttachment($this->db, $this->alice, $n['id'], $this->file($this->png(), 'p.png'));
        $d = notesGetAttachmentForDownload($this->db, $this->alice, $a['id']);
        $this->assertFileExists($d['path']);
        $this->assertSame('image/png', $d['mime_type']);
        $this->assertSame($a['id'], notesGetAttachmentForDownload($this->db, $this->admin, $a['id'])['id']);

        $deny = fn(?array $actor, ?string $tok = null) => $this->expectCode('attachment.not_found', fn() => notesGetAttachmentForDownload($this->db, $actor, $a['id'], $tok));
        $deny($this->bob);
        $deny(null);
        $deny(null, 'deadbeefdeadbeefdeadbeefdeadbeef');
        $deny(null, '');
        $this->expectCode('attachment.not_found', fn() => notesGetAttachmentForDownload($this->db, $this->alice, 424242));

        // agents need read_note
        notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'full_manage');
        $deny($this->bot);

        // share token
        $share = notesEnableNoteShare($this->db, $this->alice, $n['id']);
        $tok = $share['share_token'];
        $this->assertSame($a['id'], notesGetAttachmentForDownload($this->db, null, $a['id'], $tok)['id']);
        // a token of another note does not unlock this attachment
        $other = $this->note(['title' => 'Other']);
        $otherTok = notesEnableNoteShare($this->db, $this->alice, $other['id'])['share_token'];
        $deny(null, $otherTok);
        // an invalid token with a valid actor falls back to the actor
        $this->assertSame($a['id'], notesGetAttachmentForDownload($this->db, $this->alice, $a['id'], 'bogus')['id']);
        // expired
        $this->db->prepare('UPDATE notes SET share_expires_at = :e WHERE id = :id')->execute([':e' => '2000-01-01T00:00:00Z', ':id' => $n['id']]);
        $deny(null, $tok);
        // revoked
        $tok2 = notesEnableNoteShare($this->db, $this->alice, $n['id'])['share_token'];
        $this->assertSame($a['id'], notesGetAttachmentForDownload($this->db, null, $a['id'], $tok2)['id']);
        notesRevokeNoteShare($this->db, $this->alice, $n['id']);
        $deny(null, $tok2);
        // file missing on disk
        unlink($d['path']);
        $this->expectCode('attachment.not_found', fn() => notesGetAttachmentForDownload($this->db, $this->alice, $a['id']));
        // tampered stored name
        $this->db->exec("UPDATE note_attachments SET stored_name = '../x.png'");
        $this->expectCode('attachment.not_found', fn() => notesGetAttachmentForDownload($this->db, $this->alice, $a['id']));
    }

    public function testDeleteAttachment(): void
    {
        $n = $this->note();
        $a = notesUploadAttachment($this->db, $this->alice, $n['id'], $this->file($this->png(), 'p.png'));
        $path = notesGetAttachmentForDownload($this->db, $this->alice, $a['id'])['path'];
        $this->expectCode('attachment.not_found', fn() => notesDeleteAttachment($this->db, $this->bob, $a['id']));
        $this->assertFileExists($path);
        $this->expectCode('attachment.not_found', fn() => notesDeleteAttachment($this->db, $this->alice, 999));
        notesDeleteAttachment($this->db, $this->alice, $a['id']);
        $this->assertFileDoesNotExist($path);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM note_attachments')->fetchColumn());
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'attachment.delete'")->fetchColumn());
    }

    public function testAgentPolicyGatesAttachments(): void
    {
        notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'read_full');
        $botNb = notesCreateNotebook(['name' => 'Bot'], $this->bot['id'], $this->db);
        $n = notesCreateNote(['title' => 'b', 'notebook_id' => $botNb['id']], $this->bot['id'], $this->db);
        $this->expectException(\NotesPolicyDeniedException::class);
        try {
            $this->assertSame([], notesListAttachments($this->db, $this->bot, $n['id']));
            notesUploadAttachment($this->db, $this->bot, $n['id'], $this->file($this->png(), 'a.png'));
        } finally {
            notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'full_manage');
            $a = notesUploadAttachment($this->db, $this->bot, $n['id'], $this->file($this->png(), 'a.png'));
            $this->assertSame(1, $a['id']);
        }
    }

    // ----------------------------------------------------------------------------- frontmatter

    public function testFrontmatterRoundtrip(): void
    {
        $note = ['title' => 'Plan: "Q4" – café #1', 'body_md' => "# Heading\n\nLink [[Other Note]] and #idea\n", 'created_at' => '2026-01-02T03:04:05Z', 'updated_at' => '2026-02-03T04:05:06Z', 'is_pinned' => true];
        $md = notesFormatMarkdownWithFrontmatter($note, ['idea', 'parent/child', '#lead', 'true']);
        $this->assertStringStartsWith("---\ntitle: \"Plan: \\\"Q4\\\" – café #1\"\ntags:\n  - idea\n  - parent/child\n  - lead\n  - \"true\"\ncreated: ", $md);
        $this->assertStringContainsString("pinned: true\n---\n\n# Heading", $md);
        $p = notesParseMarkdownFrontmatter($md);
        $this->assertSame($note['title'], $p['meta']['title']);
        $this->assertSame(['idea', 'parent/child', 'lead', 'true'], $p['meta']['tags']);
        $this->assertTrue($p['meta']['pinned']);
        $this->assertSame('2026-01-02T03:04:05Z', $p['meta']['created']);
        $this->assertSame(rtrim($note['body_md']) . "\n", $p['body']);

        $min = notesFormatMarkdownWithFrontmatter(['title' => '', 'body_md' => '']);
        $this->assertSame("---\ntitle: \"\"\npinned: false\n---\n\n\n", $min);
        $this->assertSame('', notesParseMarkdownFrontmatter($min)['meta']['title']);
        $this->assertSame('"-5"', notesYamlEmitScalar('-5'));
        $this->assertSame('"trail "', notesYamlEmitScalar('trail '));
    }

    public function testFrontmatterParserVariants(): void
    {
        $this->assertSame(['meta' => [], 'body' => "just text\n"], notesParseMarkdownFrontmatter("just text\n"));
        $this->assertSame(['meta' => [], 'body' => "---\nnever closed\n"], notesParseMarkdownFrontmatter("---\nnever closed\n"));
        $this->assertSame(['meta' => [], 'body' => "body\n"], notesParseMarkdownFrontmatter("---\n---\nbody\n"));
        $raw = "\xEF\xBB\xBF---\r\ntitle: 'It''s'\r\n# comment\r\n\r\ntags: [a, \"b, c\", 'd']\r\naliases:\r\n  - One\r\n  - 2\r\nflag: yes\r\noff: false\r\nempty:\r\nnothing: ~\r\ncount: 42\r\nbig: 12345678901234567890\r\nbad line without colon\r\nlist: []\r\ndate: 2026-01-01\r\nurl: http://x.y/z\r\nbadq: \"unterminated\r\n...\r\nBody here\r\n";
        $p = notesParseMarkdownFrontmatter($raw);
        $m = $p['meta'];
        $this->assertSame("It's", $m['title']);
        $this->assertSame(['a', 'b, c', 'd'], $m['tags']);
        $this->assertSame(['One', 2], $m['aliases']);
        $this->assertTrue($m['flag']);
        $this->assertFalse($m['off']);
        $this->assertNull($m['empty']);
        $this->assertNull($m['nothing']);
        $this->assertSame(42, $m['count']);
        $this->assertSame('12345678901234567890', $m['big']);
        $this->assertSame([], $m['list']);
        $this->assertSame('2026-01-01', $m['date']);
        $this->assertSame('http://x.y/z', $m['url']);
        $this->assertSame('"unterminated', $m['badq']);
        $this->assertSame("Body here\n", $p['body']);
        // a '---' horizontal rule later in the body is not frontmatter
        $this->assertSame([], notesParseMarkdownFrontmatter("Intro\n\n---\n\nrest")['meta']);
        $this->assertSame('x"', notesYamlParseScalar('"x\\""'));
        $this->assertSame('"', notesYamlParseScalar('"'));
        $this->assertSame(['a b', 'c'], notesYamlParseScalar("['a b', c]"));
    }

    // ----------------------------------------------------------------------------- zip

    public function testZipBuildAndReadRoundtrip(): void
    {
        $zip = notesZipBuild(['a/one.md' => str_repeat('hello ', 100), 'two.md' => "x", 'dir/' => '']);
        $p = $this->tmpDir . '/t.zip';
        file_put_contents($p, $zip);
        $list = notesZipList($p);
        $this->assertCount(3, $list);
        $this->assertSame(str_repeat('hello ', 100), notesZipReadEntry($p, $list[0]));
        $this->assertSame('x', notesZipReadEntry($p, $list[1]));
        $this->assertTrue($list[2]['is_dir']);
        $this->assertSame(0, $list[1]['method']);
        $this->assertSame(8, $list[0]['method']);
    }

    public function testZipSlipAndUnsafeArchivesRejected(): void
    {
        $import = fn(string $zip) => notesImportMarkdownFiles($this->db, $this->alice, [['name' => 'x.zip', 'content' => $zip]]);
        foreach (['../evil.md', 'a/../../evil.md', '/etc/evil.md', 'C:/evil.md', 'a\\..\\evil.md', "a\0.md"] as $name) {
            $this->expectCode('import.zip_unsafe', fn() => $import(notesZipBuild([$name => 'x'])));
        }
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM notes')->fetchColumn());

        // symlink entry (unix mode 0120777)
        $sym = notesZipBuild(['link.md' => 'target']);
        $sym = substr_replace($sym, pack('V', 0120777 << 16), strpos($sym, "PK\x01\x02") + 38, 4);
        $this->expectCode('import.zip_unsafe', fn() => $import($sym));
        // encrypted flag
        $enc = notesZipBuild(['a.md' => 'target']);
        $enc = substr_replace($enc, pack('v', 0x0801), strpos($enc, "PK\x01\x02") + 8, 2);
        $this->expectCode('import.zip_unsafe', fn() => $import($enc));
        // zip bomb: declared uncompressed size > 50 MB
        $bomb = notesZipBuild(['a.md' => 'x']);
        $bomb = substr_replace($bomb, pack('V', 60 * 1024 * 1024), strpos($bomb, "PK\x01\x02") + 24, 4);
        $this->expectCode('import.zip_too_large', fn() => $import($bomb));
        // zip64 marker, bad method
        $z64 = substr_replace(notesZipBuild(['a.md' => 'x']), pack('V', 0xFFFFFFFF), strpos(notesZipBuild(['a.md' => 'x']), "PK\x01\x02") + 24, 4);
        $this->expectCode('import.zip_invalid', fn() => $import($z64));
        $meth = notesZipBuild(['a.md' => 'x']);
        $meth = substr_replace($meth, pack('v', 99), strpos($meth, "PK\x01\x02") + 10, 2);
        $this->expectCode('import.zip_invalid', fn() => $import($meth));
        // > 500 files
        $many = [];
        for ($i = 0; $i < 501; $i++) {
            $many["n$i.md"] = 'x';
        }
        $this->expectCode('import.zip_too_many_files', fn() => $import(notesZipBuild($many)));
        // not a zip / truncated / corrupt
        $this->expectCode('import.zip_invalid', fn() => $import('definitely not a zip file at all, really'));
        $this->expectCode('import.zip_invalid', fn() => $import('tiny'));
        $good = notesZipBuild(['a.md' => str_repeat('abc', 100)]);
        $this->assertCorruptEntrySkipped(substr_replace($good, "\xff\xff\xff\xff\xff", 34, 5));
        $bad = substr_replace($good, 'ZZZZ', strpos($good, "PK\x01\x02"), 4);
        $this->expectCode('import.zip_invalid', fn() => $import($bad));
        $crc = substr_replace($good, pack('V', 12345), strpos($good, "PK\x01\x02") + 16, 4);
        $this->assertCorruptEntrySkipped($crc);
        $lied = substr_replace($good, pack('V', 10), strpos($good, "PK\x01\x02") + 24, 4); // declared size smaller than real
        $this->assertCorruptEntrySkipped($lied);
        $badOff = substr_replace($good, pack('V', 3), strpos($good, "PK\x01\x02") + 42, 4);
        $this->assertCorruptEntrySkipped($badOff);
        $this->expectCode('import.zip_invalid', fn() => notesZipList($this->tmpDir . '/missing.zip'));
        // multi-disk / directory beyond file
        $disk = substr_replace($good, pack('v', 1), strrpos($good, "PK\x05\x06") + 4, 2);
        $this->expectCode('import.zip_invalid', fn() => $import($disk));
        // truncated central directory entry name
        $cdOff = strpos($good, "PK\x01\x02");
        $trunc = substr_replace($good, pack('v', 5000), $cdOff + 28, 2);
        $this->expectCode('import.zip_invalid', fn() => $import($trunc));
        // archive file over the size cap
        $big = $this->tmpDir . '/big.zip';
        $fh = fopen($big, 'wb');
        ftruncate($fh, NOTES_IMPORT_MAX_ARCHIVE_BYTES + 1);
        fclose($fh);
        $this->expectCode('import.zip_too_large', fn() => notesZipList($big));
        unlink($big);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM notes')->fetchColumn());
        $this->assertSame([], glob(sys_get_temp_dir() . '/notes-imp-*') ?: []);
    }

    private function assertCorruptEntrySkipped(string $zip): void
    {
        $r = notesImportMarkdownFiles($this->db, $this->alice, [['name' => 'x.zip', 'content' => $zip]]);
        $this->assertSame(0, $r['imported_count']);
        $this->assertSame(1, $r['skipped_count']);
        $this->assertStringContainsString('Corrupt zip entry', $r['warnings'][0]);
    }

    // ----------------------------------------------------------------------------- import

    public function testImportSingleMarkdownWithFrontmatter(): void
    {
        $raw = "---\ntitle: Imported Idea\ntags: [alpha, Beta Gamma]\ncreated: 2020-05-06T07:08:09Z\npinned: true\n---\nSee [[Target Note]] and #inline\n";
        $r = notesImportMarkdownFiles($this->db, $this->alice, [['name' => 'ignored-name.md', 'content' => $raw]], $this->nb['id']);
        $this->assertSame(1, $r['imported_count']);
        $this->assertSame(0, $r['skipped_count']);
        $note = notesGetNote($r['note_ids'][0], $this->db);
        $this->assertSame('Imported Idea', $note['title']);
        $this->assertTrue($note['is_pinned']);
        $this->assertSame('import', $note['source_type']);
        $this->assertSame($this->nb['id'], $note['notebook_id']);
        $this->assertSame('2020-05-06T07:08:09Z', $note['created_at']);
        $this->assertStringContainsString('[[Target Note]]', $note['body_md']);
        $tags = $this->db->query('SELECT normalized_tag FROM note_tags WHERE note_id = ' . $note['id'] . ' ORDER BY 1')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['alpha', 'beta-gamma', 'inline'], $tags);
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM note_links WHERE source_note_id = ' . $note['id'])->fetchColumn());
        // tags already present inline are not duplicated
        $r2 = notesImportMarkdownFiles($this->db, $this->alice, [['name' => 'b.md', 'content' => "---\ntags: dup, #dup2\n---\n# Heading Title\n#dup text\n"]]);
        $n2 = notesGetNote($r2['note_ids'][0], $this->db);
        $this->assertSame('Heading Title', $n2['title']);
        $this->assertSame(1, substr_count($n2['body_md'], '#dup '));
        $this->assertStringContainsString('#dup2', $n2['body_md']);
        $this->assertSame('Inbox', notesGetNotebook($n2['notebook_id'], $this->db)['name']);
        // file-name title, explicit title override, latin1 content, bad created date, non-bool pinned
        $r3 = notesImportMarkdownFiles($this->db, $this->alice, [
            ['name' => 'dir/My File.markdown', 'content' => "plain body\n"],
            ['name' => 'T.md', 'content' => "caf\xE9\n", 'title' => 'Override'],
            ['name' => 'u.md', 'content' => "---\ncreated: nonsense\npinned: no\n---\nx"],
            ['name' => 'v.md', 'content' => "---\ncreated: 17\n---\nx"],
        ]);
        $this->assertSame(['My File', 'Override', 'u', 'v'], array_map(fn($id) => notesGetNote($id, $this->db)['title'], $r3['note_ids']));
        $this->assertStringContainsString('café', notesGetNote($r3['note_ids'][1], $this->db)['body_md']);
        $this->assertFalse(notesGetNote($r3['note_ids'][2], $this->db)['is_pinned']);
        $this->assertGreaterThanOrEqual(1, (int)$this->db->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'note.import'")->fetchColumn());
    }

    public function testImportZipMapsFoldersAndResolvesLinks(): void
    {
        $zip = notesZipBuild([
            'Projects/Alpha.md' => "---\ntags: [proj]\n---\nLinks to [[Beta]]\n",
            'Projects/Beta.md' => "Beta note with #shared\n",
            'Projects/sub/Deep.md' => "deep\n",
            'Ideas/Spark.md' => "[[Alpha]]\n",
            'Root.md' => "root note\n",
            'Projects/attachments/pic.png' => 'x',
            'Projects/.hidden.md' => 'hidden',
            '__MACOSX/Projects/._Alpha.md' => 'junk',
            'Projects/' => '',
        ]);
        $r = notesImportMarkdownFiles($this->db, $this->alice, [['name' => 'vault.zip', 'content' => $zip]]);
        $this->assertSame(5, $r['imported_count']);
        $this->assertSame(1, $r['skipped_count']);
        $this->assertSame(2, $r['notebooks_created']);
        $this->assertStringContainsString('Skipped non-markdown file: Projects/attachments/pic.png', $r['warnings'][0]);
        $names = [];
        foreach ($r['note_ids'] as $id) {
            $n = notesGetNote($id, $this->db);
            $names[$n['title']] = notesGetNotebook($n['notebook_id'], $this->db)['name'];
        }
        $this->assertSame(['Alpha' => 'Projects', 'Beta' => 'Projects', 'Deep' => 'Projects', 'Spark' => 'Ideas', 'Root' => 'Inbox'], $names);
        // wiki links resolve across the batch (forward reference Alpha -> Beta)
        $unresolved = (int)$this->db->query('SELECT COUNT(*) FROM note_links WHERE target_note_id IS NULL')->fetchColumn();
        $this->assertSame(0, $unresolved);

        // Re-import: notebooks are reused, not duplicated
        $again = notesImportMarkdownFiles($this->db, $this->alice, [['name' => 'vault.zip', 'content' => $zip]]);
        $this->assertSame(0, $again['notebooks_created']);
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM notebooks WHERE name = 'Projects'")->fetchColumn());

        // map_folders_to_notebooks=false puts everything in the target
        $flat = notesImportMarkdownFiles($this->db, $this->alice, [['name' => 'vault.zip', 'content' => $zip]], $this->nb['id'], ['map_folders_to_notebooks' => false]);
        $this->assertSame(0, $flat['notebooks_created']);
        foreach ($flat['note_ids'] as $id) {
            $this->assertSame($this->nb['id'], notesGetNote($id, $this->db)['notebook_id']);
        }
        // uploaded-file path (tmp_name) zip + plain md together
        $zp = $this->file($zip, 'v.zip');
        $mp = $this->file("# From Disk\n", 'disk.md');
        $both = notesImportMarkdownFiles($this->db, $this->alice, [$zp, $mp]);
        $this->assertSame(6, $both['imported_count']);
        $this->assertFileExists($zp['tmp_name']); // caller-owned files are left alone
        $this->assertSame([], glob(sys_get_temp_dir() . '/notes-imp-*') ?: []);
    }

    public function testImportLimitsAndSkips(): void
    {
        $big = str_repeat('x', 1048577);
        $r = notesImportMarkdownFiles($this->db, $this->alice, [
            ['name' => 'huge.md', 'content' => $big],
            ['name' => 'readme.txt', 'content' => 'x'],
            ['name' => 'ok.md', 'content' => 'fine'],
            ['name' => 'gone.md', 'tmp_name' => $this->tmpDir . '/missing.md'],
        ]);
        $this->assertSame(2, $r['imported_count']);
        $this->assertSame(2, $r['skipped_count']);
        $this->assertCount(2, $r['warnings']);
        $this->assertStringContainsString('Skipped huge.md', $r['warnings'][0] . $r['warnings'][1]);

        $this->expectCode('import.no_files', fn() => notesImportMarkdownFiles($this->db, $this->alice, []));
        $this->expectCode('notebook.not_found', fn() => notesImportMarkdownFiles($this->db, $this->bob, [['name' => 'a.md', 'content' => 'x']], $this->nb['id']));
        $many = array_fill(0, 501, ['name' => 'a.md', 'content' => 'x']);
        $this->expectCode('import.zip_too_many_files', fn() => notesImportMarkdownFiles($this->db, $this->alice, $many));
        $zips = [['name' => 'a.zip', 'content' => notesZipBuild(array_fill_keys(array_map(fn($i) => "n$i.md", range(1, 300)), 'x'))]];
        $zips[] = $zips[0];
        $this->expectCode('import.zip_too_many_files', fn() => notesImportMarkdownFiles($this->db, $this->alice, $zips));
        $this->expectCode('import.zip_invalid', fn() => notesImportMarkdownFiles($this->db, $this->alice, [['name' => 'nope.zip']]));
        $this->assertSame([], glob(sys_get_temp_dir() . '/notes-imp-*') ?: []);

        $this->agentFullManage(false);
        notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'read_full');
        $this->expectException(\NotesPolicyDeniedException::class);
        notesImportMarkdownFiles($this->db, $this->bot, [['name' => 'a.md', 'content' => 'x']]);
    }

    public function testImportFolderNameEdgeCases(): void
    {
        $long = str_repeat('N', 150);
        $zip = notesZipBuild([$long . '/a.md' => 'a', '/x' => 'ignored'] );
        $this->expectCode('import.zip_unsafe', fn() => notesImportMarkdownFiles($this->db, $this->alice, [['name' => 'z.zip', 'content' => $zip]]));
        $zip = notesZipBuild([$long . '/a.md' => 'a', ' /b.md' => 'b']);
        $r = notesImportMarkdownFiles($this->db, $this->alice, [['name' => 'z.zip', 'content' => $zip]]);
        $this->assertSame(2, $r['imported_count']);
        $this->assertSame(2, $r['notebooks_created']);
        $names = array_column(notesListNotebooks(['owner_user_id' => $this->alice['id']], $this->db), 'name');
        $this->assertContains(substr($long, 0, 100), $names);
        $this->assertContains('Imported', $names);
    }

    // ----------------------------------------------------------------------------- export

    public function testExportSingleNoteMarkdown(): void
    {
        $n = $this->note(['title' => 'Hello / World?', 'body_md' => 'text #tagged', 'is_pinned' => true]);
        $x = notesExportMarkdownZip($this->db, $this->alice, ['note_id' => $n['id'], 'format' => 'md']);
        $this->assertSame('Hello - World.md', $x['filename']);
        $this->assertSame(1, $x['count']);
        $this->assertStringStartsWith('text/markdown', $x['content_type']);
        $content = file_get_contents($x['path']);
        $this->assertStringContainsString('title: "Hello / World?"', $content);
        $this->assertStringContainsString("tags:\n  - tagged", $content);
        $this->assertStringContainsString('pinned: true', $content);
        unlink($x['path']);
        // default for a single note is md; format=zip gives a zip
        $z = notesExportMarkdownZip($this->db, $this->alice, ['note_id' => $n['id'], 'format' => 'zip']);
        $this->assertSame('application/zip', $z['content_type']);
        unlink($z['path']);
        $d = notesExportMarkdownZip($this->db, $this->alice, ['note_id' => $n['id']]);
        $this->assertStringEndsWith('.md', $d['filename']);
        unlink($d['path']);
    }

    public function testExportNotebookAndAllWithAttachmentsAndRoundtrip(): void
    {
        $a = $this->note(['title' => 'Dup', 'body_md' => 'one [[Dup]] #t1']);
        $b = $this->note(['title' => 'Dup', 'body_md' => 'two']);
        $pic = notesUploadAttachment($this->db, $this->alice, $a['id'], $this->file($this->png(), 'my pic.png'));
        notesUpdateNote($a['id'], ['body_md' => "one [[Dup]] #t1\n\n" . $pic['markdown'] . "\n[x](/api/get-asset.php?id=999)"], $this->alice['id'], null, $this->db);
        $trashed = $this->note(['title' => 'Gone']);
        notesTrashNote($trashed['id'], $this->alice['id'], $this->db);
        $inbox = notesGetDefaultNotebook($this->alice['id'], $this->db);
        notesCreateNote(['title' => 'In Inbox', 'body_md' => 'z', 'notebook_id' => $inbox['id']], $this->alice['id'], $this->db);
        // another user's data must never leak
        $bobNb = notesCreateNotebook(['name' => 'Bobs'], $this->bob['id'], $this->db);
        notesCreateNote(['title' => 'Secret', 'notebook_id' => $bobNb['id']], $this->bob['id'], $this->db);

        $x = notesExportMarkdownZip($this->db, $this->alice, ['notebook_id' => $this->nb['id'], 'include_attachments' => true]);
        $this->assertSame('Work.zip', $x['filename']);
        $this->assertSame(2, $x['count']);
        $this->assertSame(1, $x['attachments_count']);
        $entries = $this->readZip($x['path']);
        unlink($x['path']);
        $this->assertEqualsCanonicalizing(['Work/Dup.md', 'Work/Dup (2).md', 'attachments/' . $pic['id'] . '-my pic.png'], array_keys($entries));
        $this->assertSame($this->png(), $entries['attachments/' . $pic['id'] . '-my pic.png']);
        $this->assertStringContainsString('![my pic.png](../attachments/' . $pic['id'] . '-my%20pic.png)', $entries['Work/Dup.md']);
        $this->assertStringContainsString('/api/get-asset.php?id=999', $entries['Work/Dup.md']);

        // without attachments
        $x2 = notesExportMarkdownZip($this->db, $this->alice, ['notebook_id' => $this->nb['id']]);
        $this->assertCount(2, $this->readZip($x2['path']));
        $this->assertSame(0, $x2['attachments_count']);
        unlink($x2['path']);

        $all = notesExportMarkdownZip($this->db, $this->alice, ['all' => '1']);
        $this->assertSame('sanctum-notes-export.zip', $all['filename']);
        $this->assertSame(3, $all['count']);
        $entries = $this->readZip($all['path']);
        $this->assertArrayHasKey('Inbox/In Inbox.md', $entries);
        $this->assertArrayNotHasKey('Bobs/Secret.md', $entries);
        $this->assertStringContainsString('title: In Inbox', $entries['Inbox/In Inbox.md']);

        // roundtrip: re-import into bob's account
        $r = notesImportMarkdownFiles($this->db, $this->bob, [['name' => 'e.zip', 'tmp_name' => $all['path']]]);
        unlink($all['path']);
        $this->assertSame(3, $r['imported_count']);
        $this->assertSame(0, $r['skipped_count']);
        $dups = array_filter($r['note_ids'], fn($id) => notesGetNote($id, $this->db)['title'] === 'Dup');
        $this->assertCount(2, $dups);
        $tagged = array_values(array_filter($dups, fn($id) => str_contains(notesGetNote($id, $this->db)['body_md'], '#t1')));
        $this->assertCount(1, $tagged);
        $this->assertSame(['t1'], $this->db->query('SELECT normalized_tag FROM note_tags WHERE note_id = ' . $tagged[0])->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testExportValidationAndAccess(): void
    {
        $n = $this->note();
        $this->expectCode('validation.invalid_export', fn() => notesExportMarkdownZip($this->db, $this->alice, []));
        $this->expectCode('validation.invalid_export', fn() => notesExportMarkdownZip($this->db, $this->alice, ['note_id' => $n['id'], 'all' => true]));
        $this->expectCode('validation.invalid_format', fn() => notesExportMarkdownZip($this->db, $this->alice, ['note_id' => $n['id'], 'format' => 'pdf']));
        $this->expectCode('validation.invalid_format', fn() => notesExportMarkdownZip($this->db, $this->alice, ['all' => true, 'format' => 'md']));
        $this->expectCode('note.not_found', fn() => notesExportMarkdownZip($this->db, $this->bob, ['note_id' => $n['id']]));
        $this->expectCode('notebook.not_found', fn() => notesExportMarkdownZip($this->db, $this->bob, ['notebook_id' => $this->nb['id']]));
        $this->assertSame([], glob(sys_get_temp_dir() . '/notes-export-*') ?: []);
        notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'search_snippets_only');
        $this->expectException(\NotesPolicyDeniedException::class);
        notesExportMarkdownZip($this->db, $this->bot, ['all' => true]);
    }

    /** @return array<string,string> */
    private function readZip(string $path): array
    {
        $out = [];
        foreach (notesZipList($path) as $e) {
            $out[$e['name']] = notesZipReadEntry($path, $e);
        }
        return $out;
    }

    // ----------------------------------------------------------------------------- sharing

    public function testEnableResolveRotateRevoke(): void
    {
        $n = $this->note(['body_md' => 'public body #pub']);
        $a = notesUploadAttachment($this->db, $this->alice, $n['id'], $this->file($this->png(), 'p.png'));
        $s = notesEnableNoteShare($this->db, $this->alice, $n['id']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $s['share_token']);
        $this->assertSame('/share.php?token=' . $s['share_token'], $s['share_url']);
        $this->assertTrue($s['share_allow_md']);
        $this->assertNull($s['share_expires_at']);
        $this->assertNotNull($s['share_created_at']);
        $pub = notesResolveShareToken($this->db, $s['share_token']);
        $this->assertSame('Note', $pub['title']);
        $this->assertSame(['pub'], $pub['tags']);
        $this->assertSame('/api/get-asset.php?id=' . $a['id'] . '&token=' . $s['share_token'], $pub['attachments'][0]['asset_url']);
        $this->assertArrayNotHasKey('created_by_user_id', $pub);
        $this->assertArrayNotHasKey('share_token', $pub);
        $this->assertTrue($pub['allow_md']);

        // rotate: old token dies
        $s2 = notesEnableNoteShare($this->db, $this->alice, $n['id'], ['allow_md' => false, 'expires_in_hours' => 2]);
        $this->assertNotSame($s['share_token'], $s2['share_token']);
        $this->assertNull(notesResolveShareToken($this->db, $s['share_token']));
        $this->assertFalse($s2['share_allow_md']);
        $this->assertGreaterThan(notesUtcNow(), $s2['share_expires_at']);
        $this->assertFalse(notesResolveShareToken($this->db, $s2['share_token'])['allow_md']);
        $this->assertSame(2, (int)$this->db->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'note.share_enable'")->fetchColumn());
        $this->assertStringNotContainsString($s2['share_token'], (string)$this->db->query('SELECT group_concat(details_json) FROM audit_logs')->fetchColumn());

        // explicit expires_at with an offset is normalised to UTC
        $future = (new \DateTimeImmutable('+3 days', new \DateTimeZone('+02:00')))->format('c');
        $s3 = notesEnableNoteShare($this->db, $this->alice, $n['id'], ['expires_at' => $future]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $s3['share_expires_at']);

        $this->assertSame(['note_id' => $n['id'], 'revoked' => true], notesRevokeNoteShare($this->db, $this->alice, $n['id']));
        $this->assertNull(notesResolveShareToken($this->db, $s3['share_token']));
        $this->assertSame(['note_id' => $n['id'], 'revoked' => false], notesRevokeNoteShare($this->db, $this->alice, $n['id']));
        $row = $this->db->query('SELECT share_token, share_expires_at, share_created_at FROM notes WHERE id = ' . $n['id'])->fetch();
        $this->assertSame([null, null, null], array_values($row));
    }

    public function testResolveRejectsExpiredTrashedAndMalformed(): void
    {
        $n = $this->note();
        $tok = notesEnableNoteShare($this->db, $this->alice, $n['id'])['share_token'];
        foreach (['', 'short', str_repeat('!', 32), $tok . 'x?', str_repeat('a', 200), strtoupper($tok)] as $bad) {
            $this->assertNull(notesResolveShareToken($this->db, $bad), $bad);
        }
        $this->assertNotNull(notesResolveShareToken($this->db, $tok));
        $this->db->exec("UPDATE notes SET share_expires_at = '2001-01-01T00:00:00Z'");
        $this->assertNull(notesResolveShareToken($this->db, $tok));
        $this->db->exec("UPDATE notes SET share_expires_at = '2999-01-01T00:00:00Z'");
        $this->assertNotNull(notesResolveShareToken($this->db, $tok));
        notesTrashNote($n['id'], $this->alice['id'], $this->db);
        $this->assertNull(notesResolveShareToken($this->db, $tok));
        $this->expectCode('note.trashed', fn() => notesEnableNoteShare($this->db, $this->alice, $n['id']));
    }

    public function testShareValidationAndAccess(): void
    {
        $n = $this->note();
        $this->expectCode('note.not_found', fn() => notesEnableNoteShare($this->db, $this->bob, $n['id']));
        $this->expectCode('note.not_found', fn() => notesRevokeNoteShare($this->db, $this->bob, $n['id']));
        $this->expectCode('validation.invalid_expires_at', fn() => notesEnableNoteShare($this->db, $this->alice, $n['id'], ['expires_at' => '2001-01-01T00:00:00Z']));
        $this->expectCode('validation.invalid_expires_at', fn() => notesEnableNoteShare($this->db, $this->alice, $n['id'], ['expires_at' => 'not a date']));
        $this->expectCode('validation.invalid_expires_at', fn() => notesEnableNoteShare($this->db, $this->alice, $n['id'], ['expires_at' => ['x']]));
        foreach ([0, 9000, 'abc', 1.5] as $h) {
            $this->expectCode('validation.invalid_expires_in_hours', fn() => notesEnableNoteShare($this->db, $this->alice, $n['id'], ['expires_in_hours' => $h]));
        }
        $this->expectCode('validation.invalid_allow_md', fn() => notesEnableNoteShare($this->db, $this->alice, $n['id'], ['allow_md' => 'maybe']));
        $this->assertNull($this->db->query('SELECT share_token FROM notes WHERE id = ' . $n['id'])->fetchColumn() ?: null, 'nothing was shared');
    }

    public function testListSharedNotes(): void
    {
        $a = $this->note(['title' => 'A']);
        $b = $this->note(['title' => 'B']);
        $c = $this->note(['title' => 'C']);
        $bobNb = notesCreateNotebook(['name' => 'Bobs'], $this->bob['id'], $this->db);
        $d = notesCreateNote(['title' => 'D', 'notebook_id' => $bobNb['id']], $this->bob['id'], $this->db);
        notesEnableNoteShare($this->db, $this->alice, $a['id']);
        notesEnableNoteShare($this->db, $this->alice, $b['id']);
        notesEnableNoteShare($this->db, $this->alice, $c['id']);
        notesEnableNoteShare($this->db, $this->bob, $d['id']);
        $this->db->prepare("UPDATE notes SET share_expires_at = '2001-01-01T00:00:00Z' WHERE id = :id")->execute([':id' => $b['id']]);
        $this->db->exec('UPDATE notes SET trashed_at = ' . $this->db->quote(notesUtcNow()) . ' WHERE id = ' . $c['id']);
        $mine = notesListSharedNotes($this->db, $this->alice);
        $this->assertSame(['A'], array_column($mine, 'title'));
        $this->assertSame('/share.php?token=' . $mine[0]['share_token'], $mine[0]['share_url']);
        $this->assertSame($this->nb['id'], $mine[0]['notebook_id']);
        $this->assertEqualsCanonicalizing(['A', 'D'], array_column(notesListSharedNotes($this->db, $this->admin), 'title'));
        $this->assertSame([], notesListSharedNotes($this->db, notesCreateUser(['username' => 'carol', 'email' => 'c@example.com', 'password' => 'password-123'], $this->db)));
    }

    public function testAgentShareRequiresPolicy(): void
    {
        $this->agentFullManage(false);
        $n = notesCreateNote(['title' => 'bot note', 'notebook_id' => $this->nb['id']], $this->bot['id'], $this->db);
        try {
            notesEnableNoteShare($this->db, $this->bot, $n['id']);
            $this->fail('expected denial');
        } catch (\NotesPolicyDeniedException $e) {
            $this->assertSame('policy.share_forbidden', $e->errorCode);
        }
        $this->expectCode('policy.share_forbidden', fn() => notesRevokeNoteShare($this->db, $this->bot, $n['id']));
        notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'full_manage', null, ['allow_public_share' => true]);
        $s = notesEnableNoteShare($this->db, $this->bot, $n['id']);
        $this->assertNotEmpty($s['share_token']);
        $this->assertCount(1, notesListSharedNotes($this->db, $this->bot));
        $this->assertTrue(notesRevokeNoteShare($this->db, $this->bot, $n['id'])['revoked']);
        notesSetAgentPolicy($this->db, $this->admin, $this->bot['id'], 'search_snippets_only', null, ['allow_public_share' => true]);
        $this->expectException(\NotesPolicyDeniedException::class);
        notesListSharedNotes($this->db, $this->bot);
    }
}
