<?php
declare(strict_types=1);

namespace SanctumNotes\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use SanctumNotes\Tests\TestCase;
use Symfony\Component\Process\Process;

// Separate processes: loading markdown_io (zip helper) pulls in the real notesSyncNoteIndexes(), which would
// shadow the stub NotesCrudTest installs in the shared process.
#[RunTestsInSeparateProcesses]
final class AttachmentsMarkdownShareApiTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $adminPw = 'admin-pass-123';
    private string $admin = '';
    private string $alice = '';
    private string $bot = '';
    private int $botId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/markdown_io.php';
        $dbPath = $this->tmpDir . '/api.db';
        [$code] = $this->runCli(
            ['--username=admin', '--email=admin@example.com', '--password=' . $this->adminPw],
            ['NOTES_DB_PATH' => $dbPath]
        );
        $this->assertSame(0, $code);
        $port = random_int(40001, 60000);
        $this->base = "http://127.0.0.1:$port";
        $this->server = new Process(
            [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', __DIR__ . '/../../../public'],
            null,
            ['NOTES_DB_PATH' => $dbPath, 'NOTES_UPLOAD_DIR' => $this->tmpDir . '/uploads']
        );
        $this->server->start();
        $probe = new Client(['base_uri' => $this->base, 'http_errors' => false, 'timeout' => 5]);
        $deadline = microtime(true) + 5;
        $up = false;
        while (!$up && microtime(true) < $deadline) {
            try {
                $probe->get('/api/health.php');
                $up = true;
            } catch (\Throwable) {
                usleep(100000);
            }
        }
        $this->assertTrue($up, 'server did not start');

        $jar = new CookieJar();
        $c = $this->client($jar);
        $login = $c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => $this->adminPw]]);
        $csrf = json_decode((string)$login->getBody(), true)['data']['csrf_token'];
        $mk = fn(array $json) => json_decode((string)$c->post('/api/create-api-key.php', ['json' => $json, 'headers' => ['X-CSRF-Token' => $csrf]])->getBody(), true);
        $this->admin = $mk(['name' => 'admin'])['data']['api_key']['api_key'];
        foreach ([['alice', 'human'], ['robot', 'agent']] as [$name, $type]) {
            $res = $this->client()->post('/api/create-user.php', ['json' => [
                'username' => $name, 'email' => "$name@example.com", 'password' => 'password-123', 'account_type' => $type,
            ], 'headers' => ['X-API-Key' => $this->admin]]);
            $this->assertSame(201, $res->getStatusCode(), (string)$res->getBody());
            $uid = json_decode((string)$res->getBody(), true)['data']['user']['id'];
            $kr = $this->client()->post('/api/create-api-key.php', ['json' => ['name' => $name, 'user_id' => $uid], 'headers' => ['X-API-Key' => $this->admin]]);
            $this->assertSame(201, $kr->getStatusCode(), (string)$kr->getBody());
            $key = json_decode((string)$kr->getBody(), true)['data']['api_key']['api_key'];
            if ($name === 'alice') {
                $this->alice = $key;
            } else {
                $this->bot = $key;
                $this->botId = (int)$uid;
            }
        }
    }


    private function client(?CookieJar $jar = null): Client
    {
        return new Client(['base_uri' => $this->base, 'http_errors' => false, 'timeout' => 10, 'cookies' => $jar ?? false]);
    }

    /** @return array{0:int,1:array} */
    private function post(string $endpoint, array $json, ?string $key = null): array
    {
        $res = $this->client()->post("/api/$endpoint.php", ['json' => $json, 'headers' => ['X-API-Key' => $key ?? $this->alice]]);
        return [$res->getStatusCode(), json_decode((string)$res->getBody(), true) ?? []];
    }

    /** @return array{0:int,1:array} */
    private function get(string $endpoint, array $query = [], ?string $key = null): array
    {
        $res = $this->client()->get("/api/$endpoint.php", ['query' => $query, 'headers' => ['X-API-Key' => $key ?? $this->alice]]);
        return [$res->getStatusCode(), json_decode((string)$res->getBody(), true) ?? []];
    }

    private function mkNote(array $data = [], ?string $key = null): array
    {
        [$s, $b] = $this->post('create-note', $data + ['title' => 'Note', 'body_md' => 'body'], $key);
        $this->assertSame(201, $s, json_encode($b));
        return $b['data']['note'];
    }

    private const PNG_B64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private function upload(int $noteId, string $content, string $name, ?string $key = null): \Psr\Http\Message\ResponseInterface
    {
        return $this->client()->post('/api/upload-attachment.php', [
            'headers' => ['X-API-Key' => $key ?? $this->alice],
            'multipart' => [
                ['name' => 'note_id', 'contents' => (string)$noteId],
                ['name' => 'file', 'contents' => $content, 'filename' => $name],
            ],
        ]);
    }

    private function raw(string $path, array $query = [], ?string $key = null): \Psr\Http\Message\ResponseInterface
    {
        return $this->client()->get($path, ['query' => $query, 'headers' => $key === null ? [] : ['X-API-Key' => $key]]);
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        foreach (glob($this->tmpDir . '/uploads/{,.}[!.]*', GLOB_BRACE) ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tmpDir . '/uploads');
        parent::tearDown();
    }

    public function testAuthAndMethodGuards(): void
    {
        foreach (['list-attachments', 'list-shares', 'export-markdown'] as $ep) {
            $this->assertSame(401, $this->client()->get("/api/$ep.php")->getStatusCode(), $ep);
            $this->assertSame(405, $this->client()->post("/api/$ep.php", ['headers' => ['X-API-Key' => $this->alice]])->getStatusCode(), $ep);
        }
        foreach (['upload-attachment', 'delete-attachment', 'import-markdown', 'share-note', 'revoke-share'] as $ep) {
            $this->assertSame(401, $this->client()->post("/api/$ep.php", ['json' => []])->getStatusCode(), $ep);
            $this->assertSame(405, $this->client()->get("/api/$ep.php", ['headers' => ['X-API-Key' => $this->alice]])->getStatusCode(), $ep);
        }
        $this->assertSame(405, $this->client()->post('/api/get-asset.php', ['headers' => ['X-API-Key' => $this->alice]])->getStatusCode());
        $this->assertSame(401, $this->raw('/api/get-asset.php', ['id' => 1], 'bad-key')->getStatusCode());
        $this->assertSame(404, $this->raw('/api/get-asset.php', ['id' => 1])->getStatusCode());
    }

    public function testAttachmentLifecycleAndAssetServing(): void
    {
        $note = $this->mkNote();
        $res = $this->upload($note['id'], base64_decode(self::PNG_B64), '../../evil name.png');
        $this->assertSame(201, $res->getStatusCode(), (string)$res->getBody());
        $att = json_decode((string)$res->getBody(), true)['data']['attachment'];
        $this->assertSame('evil name.png', $att['file_name']);
        $this->assertSame('/api/get-asset.php?id=' . $att['id'], $att['asset_url']);
        $this->assertStringStartsWith('![', $att['markdown']);
        $pdf = json_decode((string)$this->upload($note['id'], "%PDF-1.4\n%%EOF\n", 'doc.pdf')->getBody(), true)['data']['attachment'];

        // validation
        $bad = $this->upload($note['id'], '<html><script>1</script></html>', 'x.png');
        $this->assertSame(400, $bad->getStatusCode());
        $this->assertSame('attachment.invalid_type', json_decode((string)$bad->getBody(), true)['error_object']['code']);
        $this->assertSame(404, $this->upload($note['id'], 'hi', 'a.txt', $this->bot)->getStatusCode());
        $noFile = $this->client()->post('/api/upload-attachment.php', ['headers' => ['X-API-Key' => $this->alice], 'form_params' => ['note_id' => $note['id']]]);
        $this->assertSame(400, $noFile->getStatusCode());

        // list
        [$s, $b] = $this->get('list-attachments', ['note_id' => $note['id']]);
        $this->assertSame(200, $s);
        $this->assertCount(2, $b['data']['attachments']);
        $this->assertSame(404, $this->get('list-attachments', ['note_id' => $note['id']], $this->bot)[0]);

        // serve: image inline, pdf attachment, always nosniff
        $img = $this->raw('/api/get-asset.php', ['id' => $att['id']], $this->alice);
        $this->assertSame(200, $img->getStatusCode());
        $this->assertSame('image/png', $img->getHeaderLine('Content-Type'));
        $this->assertSame('nosniff', $img->getHeaderLine('X-Content-Type-Options'));
        $this->assertStringStartsWith('inline', $img->getHeaderLine('Content-Disposition'));
        $this->assertSame(base64_decode(self::PNG_B64), (string)$img->getBody());
        $doc = $this->raw('/api/get-asset.php', ['id' => $pdf['id']], $this->alice);
        $this->assertStringStartsWith('attachment', $doc->getHeaderLine('Content-Disposition'));
        $this->assertSame('application/pdf', $doc->getHeaderLine('Content-Type'));
        // not for strangers / anonymous
        $this->assertSame(404, $this->raw('/api/get-asset.php', ['id' => $att['id']], $this->bot)->getStatusCode());
        $this->assertSame(404, $this->raw('/api/get-asset.php', ['id' => $att['id']])->getStatusCode());
        $this->assertSame(404, $this->raw('/api/get-asset.php', ['id' => $att['id'], 'token' => 'ffffffffffffffffffffffffffffffff'])->getStatusCode());
        // admin may
        $this->assertSame(200, $this->raw('/api/get-asset.php', ['id' => $att['id']], $this->admin)->getStatusCode());

        // delete
        $this->assertSame(404, $this->post('delete-attachment', ['id' => $att['id']], $this->bot)[0]);
        $this->assertSame(200, $this->post('delete-attachment', ['id' => $att['id']])[0]);
        $this->assertSame(404, $this->raw('/api/get-asset.php', ['id' => $att['id']], $this->alice)->getStatusCode());
        $this->assertSame(404, $this->post('delete-attachment', ['id' => $att['id']])[0]);
    }

    public function testShareFlowPublicAssetAndRevoke(): void
    {
        $note = $this->mkNote(['title' => 'Shared']);
        $att = json_decode((string)$this->upload($note['id'], base64_decode(self::PNG_B64), 'p.png')->getBody(), true)['data']['attachment'];
        $this->assertSame(200, $this->post('share-note', ['note_id' => $note['id']], $this->admin)[0], 'a human admin may share any note');

        [$s, $b] = $this->post('share-note', ['note_id' => $note['id'], 'expires_in_hours' => 1, 'allow_md' => false]);
        $this->assertSame(200, $s, json_encode($b));
        $share = $b['data']['share'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $share['share_token']);
        $this->assertFalse($share['share_allow_md']);
        $this->assertSame(400, $this->post('share-note', ['note_id' => $note['id'], 'expires_in_hours' => 0])[0]);
        $this->assertSame(404, $this->post('share-note', ['note_id' => $note['id']], $this->bot)[0]);

        [$s, $b] = $this->get('list-shares');
        $this->assertSame(200, $s);
        $this->assertCount(1, $b['data']['shares']);
        $this->assertCount(0, $this->get('list-shares', [], $this->bot)[1]['data']['shares']);

        // anonymous asset download via the token
        $tok = $this->get('list-shares')[1]['data']['shares'][0]['share_token'];
        $anon = $this->raw('/api/get-asset.php', ['id' => $att['id'], 'token' => $tok]);
        $this->assertSame(200, $anon->getStatusCode());
        $this->assertSame('nosniff', $anon->getHeaderLine('X-Content-Type-Options'));

        $this->assertSame(404, $this->post('revoke-share', ['note_id' => $note['id']], $this->bot)[0]);
        [$s, $b] = $this->post('revoke-share', ['note_id' => $note['id']]);
        $this->assertSame(200, $s);
        $this->assertTrue($b['data']['share']['revoked']);
        $this->assertSame(404, $this->raw('/api/get-asset.php', ['id' => $att['id'], 'token' => $tok])->getStatusCode());
        $this->assertCount(0, $this->get('list-shares')[1]['data']['shares']);
    }

    public function testAgentCannotShareWithoutPolicy(): void
    {
        $this->post('set-agent-policy', [
            'agent_user_id' => $this->botId, 'level' => 'append_and_create', 'allow_public_share' => false,
        ], $this->admin);
        $note = $this->mkNote([], $this->bot);
        [$s, $b] = $this->post('share-note', ['note_id' => $note['id']], $this->bot);
        $this->assertSame(403, $s);
        $this->assertStringStartsWith('policy.', $b['error_object']['code']);
    }

    public function testImportJsonMultipartAndExport(): void
    {
        [$s, $b] = $this->post('import-markdown', ['title' => 'Via JSON', 'markdown' => "---\ntags: [x]\n---\nhello [[Other]]\n"]);
        $this->assertSame(201, $s, json_encode($b));
        $this->assertSame(1, $b['data']['result']['imported_count']);
        $id = $b['data']['result']['note_ids'][0];
        $this->assertSame('Via JSON', $this->get('get-note', ['id' => $id])[1]['data']['note']['title']);
        $this->assertSame(400, $this->post('import-markdown', ['title' => 'x'])[0]);

        $zip = \notesZipBuild(['Proj/a.md' => "A [[b]]\n", 'Proj/b.md' => "B\n", 'skip.bin' => 'x']);
        $res = $this->client()->post('/api/import-markdown.php', [
            'headers' => ['X-API-Key' => $this->alice],
            'multipart' => [['name' => 'file', 'contents' => $zip, 'filename' => 'vault.zip']],
        ]);
        $this->assertSame(201, $res->getStatusCode(), (string)$res->getBody());
        $r = json_decode((string)$res->getBody(), true)['data']['result'];
        $this->assertSame(2, $r['imported_count']);
        $this->assertSame(1, $r['skipped_count']);
        $this->assertSame(1, $r['notebooks_created']);
        $nb = $this->get('list-notebooks')[1]['data']['notebooks'];
        $proj = array_values(array_filter($nb, fn($n) => $n['name'] === 'Proj'))[0];

        $md = $this->client()->post('/api/import-markdown.php', [
            'headers' => ['X-API-Key' => $this->alice],
            'multipart' => [['name' => 'notebook_id', 'contents' => (string)$proj['id']], ['name' => 'files[]', 'contents' => "# Uploaded\n", 'filename' => 'u.md']],
        ]);
        $this->assertSame(201, $md->getStatusCode(), (string)$md->getBody());
        $this->assertSame(403, $this->client()->post('/api/import-markdown.php', [
            'headers' => ['X-API-Key' => $this->bot],
            'multipart' => [['name' => 'notebook_id', 'contents' => (string)$proj['id']], ['name' => 'file', 'contents' => 'x', 'filename' => 'u.md']],
        ])->getStatusCode());
        $this->assertSame(400, $this->client()->post('/api/import-markdown.php', [
            'headers' => ['X-API-Key' => $this->alice],
            'multipart' => [['name' => 'file', 'contents' => 'not a zip', 'filename' => 'bad.zip']],
        ])->getStatusCode());

        // export
        $one = $this->raw('/api/export-markdown.php', ['note_id' => $id], $this->alice);
        $this->assertSame(200, $one->getStatusCode());
        $this->assertStringContainsString('attachment; filename="Via_JSON.md"', $one->getHeaderLine('Content-Disposition'));
        $this->assertStringContainsString('title: Via JSON', (string)$one->getBody());
        $zipRes = $this->raw('/api/export-markdown.php', ['notebook_id' => $proj['id'], 'format' => 'zip'], $this->alice);
        $this->assertSame('application/zip', $zipRes->getHeaderLine('Content-Type'));
        $this->assertSame('PK', substr((string)$zipRes->getBody(), 0, 2));
        $this->assertSame('3', $zipRes->getHeaderLine('X-Export-Count'));
        $all = $this->raw('/api/export-markdown.php', ['all' => 1, 'include_attachments' => 1], $this->alice);
        $this->assertSame('application/zip', $all->getHeaderLine('Content-Type'));
        $this->assertSame(400, $this->raw('/api/export-markdown.php', [], $this->alice)->getStatusCode());
        $this->assertSame(404, $this->raw('/api/export-markdown.php', ['note_id' => $id], $this->bot)->getStatusCode());
        $this->assertSame([], glob(sys_get_temp_dir() . '/notes-export-*') ?: []);
    }

    public function testRateLimitReturns429WithRetryAfter(): void
    {
        $note = $this->mkNote();
        $last = null;
        for ($i = 0; $i < 61; $i++) {
            $last = $this->client()->post('/api/share-note.php', ['json' => ['note_id' => $note['id']], 'headers' => ['X-API-Key' => $this->alice]]);
            if ($last->getStatusCode() === 429) {
                break;
            }
            $this->assertSame(200, $last->getStatusCode());
        }
        $this->assertSame(429, $last->getStatusCode());
        $this->assertGreaterThan(0, (int)$last->getHeaderLine('Retry-After'));
        $this->assertSame('rate_limit.exceeded', json_decode((string)$last->getBody(), true)['error_object']['code']);
        // other users are unaffected by alice's bucket
        $this->assertSame(200, $this->post('share-note', ['note_id' => $note['id']], $this->admin)[0]);
    }
}
