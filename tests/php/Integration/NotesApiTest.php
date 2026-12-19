<?php
declare(strict_types=1);

namespace SanctumNotes\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use SanctumNotes\Tests\TestCase;
use Symfony\Component\Process\Process;

final class NotesApiTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $adminPw = 'admin-pass-123';
    private string $admin = '';
    private string $alice = '';
    private string $bot = '';

    protected function setUp(): void
    {
        parent::setUp();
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
            ['NOTES_DB_PATH' => $dbPath]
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
                $this->client()->post('/api/set-agent-policy.php', ['json' => [
                    'agent_user_id' => $uid, 'level' => 'append_and_create',
                ], 'headers' => ['X-API-Key' => $this->admin]]);
            }
        }
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        foreach (glob($this->tmpDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        parent::tearDown();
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

    public function testAuthRequiredAndMethodGuards(): void
    {
        foreach (['list-notebooks', 'list-notes', 'get-note', 'list-note-revisions', 'diff-note-revisions'] as $ep) {
            $res = $this->client()->get("/api/$ep.php");
            $this->assertSame(401, $res->getStatusCode(), $ep);
            $this->assertSame(405, $this->client()->post("/api/$ep.php", ['headers' => ['X-API-Key' => $this->alice]])->getStatusCode(), $ep);
        }
        foreach (['create-notebook', 'update-notebook', 'archive-notebook', 'create-note', 'update-note', 'delete-note', 'restore-note', 'restore-note-revision'] as $ep) {
            $this->assertSame(401, $this->client()->post("/api/$ep.php", ['json' => []])->getStatusCode(), $ep);
            $this->assertSame(405, $this->client()->get("/api/$ep.php", ['headers' => ['X-API-Key' => $this->alice]])->getStatusCode(), $ep);
        }
    }

    public function testNotebookLifecycle(): void
    {
        [$s, $b] = $this->post('create-notebook', ['name' => 'Projects', 'color_token' => 'note-3', 'icon' => '📁']);
        $this->assertSame(201, $s);
        $nb = $b['data']['notebook'];
        $this->assertSame($nb, $b['notebook']);
        $this->assertSame('projects', $nb['slug']);
        $this->assertSame('note-3', $nb['color_token']);

        [$s, $b] = $this->post('create-notebook', ['name' => 'X', 'color_token' => 'red']);
        $this->assertSame(400, $s);
        $this->assertSame('validation.invalid_color_token', $b['error_object']['code']);

        [$s, $b] = $this->post('update-notebook', ['id' => $nb['id'], 'name' => 'Projects 2']);
        $this->assertSame(200, $s);
        $this->assertSame('Projects 2', $b['data']['notebook']['name']);
        $this->assertSame(404, $this->post('update-notebook', ['id' => 9999, 'name' => 'x'])[0]);

        [$s, $b] = $this->get('list-notebooks');
        $this->assertSame(200, $s);
        $this->assertSame(['Projects 2'], array_column($b['data']['notebooks'], 'name'));

        [$s, $b] = $this->post('archive-notebook', ['id' => $nb['id']]);
        $this->assertSame(200, $s);
        $this->assertNotNull($b['data']['notebook']['archived_at']);
        $this->assertSame([], $this->get('list-notebooks')[1]['data']['notebooks']);
        $this->assertCount(1, $this->get('list-notebooks', ['include_archived' => 'true'])[1]['data']['notebooks']);
        $this->assertSame(409, $this->post('create-note', ['title' => 'x', 'notebook_id' => $nb['id']])[0]);
        $this->assertNull($this->post('archive-notebook', ['id' => $nb['id'], 'archived' => false])[1]['data']['notebook']['archived_at']);
        $this->assertSame(400, $this->get('list-notebooks', ['include_archived' => 'zzz'])[0]);

        $inbox = $this->mkNote()['notebook_id'];
        $this->assertSame('notebook.protected', $this->post('archive-notebook', ['id' => $inbox])[1]['error_object']['code']);
    }

    public function testNotebookIsolationAndAdminView(): void
    {
        $nb = $this->post('create-notebook', ['name' => 'Alice only'])[1]['data']['notebook'];
        $this->assertSame(404, $this->post('update-notebook', ['id' => $nb['id'], 'name' => 'hax'], $this->bot)[0]);
        $this->assertSame(404, $this->post('archive-notebook', ['id' => $nb['id']], $this->bot)[0]);
        $this->assertSame(404, $this->post('create-note', ['title' => 'x', 'notebook_id' => $nb['id']], $this->bot)[0]);
        $this->assertSame(404, $this->get('list-notes', ['notebook_id' => $nb['id']], $this->bot)[0]);
        $this->assertSame([], $this->get('list-notebooks', [], $this->bot)[1]['data']['notebooks']);

        $this->assertContains('Alice only', array_column($this->get('list-notebooks', ['all' => '1'], $this->admin)[1]['data']['notebooks'], 'name'));
        $this->assertNotContains('Alice only', array_column($this->get('list-notebooks', [], $this->admin)[1]['data']['notebooks'], 'name'));
        $this->assertCount(1, $this->get('list-notebooks', ['owner_user_id' => $nb['owner_user_id']], $this->admin)[1]['data']['notebooks']);
        $this->assertSame(200, $this->post('update-notebook', ['id' => $nb['id'], 'name' => 'Admin edit'], $this->admin)[0]);
    }

    public function testNoteCrudAndProvenance(): void
    {
        $n = $this->mkNote(['title' => 'First', 'source_url' => 'https://example.com', 'source_ref' => 'r1']);
        $this->assertSame(1, $n['version']);
        $this->assertSame('api', $n['source_type'], 'API-key humans default to api');
        $this->assertSame('r1', $n['source_ref']);

        $botNote = $this->mkNote(['title' => 'By bot', 'source_type' => 'human'], $this->bot);
        $this->assertSame('agent', $botNote['source_type'], 'agents cannot claim human provenance');
        $this->assertSame('omi', $this->mkNote(['source_type' => 'omi'], $this->bot)['source_type']);
        $this->assertSame(400, $this->post('create-note', ['title' => 'x', 'source_type' => 'nope'])[0]);

        [$s, $b] = $this->get('get-note', ['id' => $n['id']]);
        $this->assertSame(200, $s);
        $this->assertSame('First', $b['data']['note']['title']);
        $this->assertSame(404, $this->get('get-note', ['id' => $n['id']], $this->bot)[0]);
        $this->assertSame(404, $this->get('get-note', ['id' => 9999])[0]);
        $this->assertSame(404, $this->get('get-note')[0]);
        $this->assertSame(200, $this->get('get-note', ['id' => $n['id']], $this->admin)[0]);

        [$s, $b] = $this->post('update-note', ['id' => $n['id'], 'expected_version' => 1, 'title' => 'Renamed', 'is_pinned' => true, 'source_type' => 'agent']);
        $this->assertSame(200, $s);
        $this->assertSame(2, $b['data']['note']['version']);
        $this->assertTrue($b['data']['note']['is_pinned']);
        $this->assertSame('agent', $b['data']['note']['source_type']);
        $this->assertSame(404, $this->post('update-note', ['id' => $n['id'], 'title' => 'hax'], $this->bot)[0]);
        $this->assertSame(400, $this->post('update-note', ['id' => $n['id'], 'expected_version' => 'abc'])[0]);
        $this->assertSame(400, $this->post('update-note', ['id' => $n['id'], 'expected_version' => 0])[0]);
        $this->assertSame(404, $this->post('update-note', ['id' => $n['id'], 'notebook_id' => 9999])[0]);
        $this->assertSame(404, $this->post('update-note', ['id' => $n['id'], 'notebook_id' => $botNote['notebook_id']])[0]);
        $this->assertSame(400, $this->post('update-note', ['id' => $n['id'], 'note_type' => 'zzz'])[0]);
        $this->assertSame(200, $this->post('update-note', ['id' => $n['id'], 'source_type' => null, 'title' => 'Again'])[0]);
        $this->assertSame(404, $this->post('create-note', ['title' => 'x', 'notebook_id' => 9999])[0]);
        $this->assertSame(201, $this->post('create-note', ['title' => 'x', 'notebook_id' => '', 'note_type' => 'daily', 'daily_date' => '2026-05-05'])[0]);
        $this->assertSame(409, $this->post('create-note', ['title' => 'y', 'note_type' => 'daily', 'daily_date' => '2026-05-05'])[0]);
    }

    public function testUpdateConflictReturns409WithCurrentSnapshot(): void
    {
        $n = $this->mkNote(['title' => 'Race', 'body_md' => 'v1']);
        $this->assertSame(200, $this->post('update-note', ['id' => $n['id'], 'expected_version' => 1, 'body_md' => 'theirs'])[0]);

        [$s, $b] = $this->post('update-note', ['id' => $n['id'], 'expected_version' => 1, 'body_md' => 'mine']);
        $this->assertSame(409, $s);
        $this->assertFalse($b['success']);
        $this->assertSame('note.version_conflict', $b['error_object']['code']);
        $this->assertSame(2, $b['current_version']);
        $this->assertSame('theirs', $b['current_note']['body_md']);
        $this->assertSame($n['id'], $b['error_object']['details']['current_note']['id']);
        $this->assertSame(1, $b['error_object']['details']['expected_version']);

        // Reconcile with the returned version.
        [$s, $b] = $this->post('update-note', ['id' => $n['id'], 'expected_version' => $b['current_version'], 'body_md' => 'merged']);
        $this->assertSame(200, $s);
        $this->assertSame(3, $b['data']['note']['version']);
    }

    public function testListNotesFilters(): void
    {
        $a = $this->mkNote(['title' => 'a', 'is_pinned' => true]);
        $this->mkNote(['title' => 'b', 'note_type' => 'clipping', 'source_type' => 'web_clip']);
        $this->mkNote(['title' => 'c', 'is_archived' => true]);
        $d = $this->mkNote(['title' => 'd']);
        $this->post('delete-note', ['id' => $d['id']]);
        $this->mkNote(['title' => 'bots'], $this->bot);

        $titles = fn(array $q, ?string $k = null) => array_column($this->get('list-notes', $q, $k)[1]['data']['notes'], 'title');
        $this->assertSame('a', $titles([])[0]);
        $this->assertCount(2, $titles([]));
        $this->assertSame(['a'], $titles(['pinned' => 'true']));
        $this->assertSame(['b'], $titles(['note_type' => 'clipping']));
        $this->assertSame(['b'], $titles(['source_type' => 'web_clip']));
        $this->assertSame(['c'], $titles(['archived' => 'true']));
        $this->assertSame(['d'], $titles(['trashed' => 'true']));
        $this->assertCount(4, $titles(['archived' => 'any', 'trashed' => 'any']));
        $this->assertSame(['bots'], $titles([], $this->bot));
        $this->assertContains('bots', $titles(['archived' => 'any'], $this->admin));
        $this->assertSame(['limit' => 1, 'offset' => 1], array_intersect_key($this->get('list-notes', ['limit' => 1, 'offset' => 1])[1]['meta'], ['limit' => 1, 'offset' => 1]));
        $this->assertCount(1, $titles(['limit' => 1]));
        $this->assertSame(400, $this->get('list-notes', ['note_type' => 'bogus'])[0]);
        $nb = $a['notebook_id'];
        $this->assertCount(2, $titles(['notebook_id' => $nb]));
    }

    public function testDeleteTrashRestoreAndForever(): void
    {
        $n = $this->mkNote(['title' => 'Trash me']);
        [$s, $b] = $this->post('delete-note', ['id' => $n['id']]);
        $this->assertSame(200, $s);
        $this->assertNotNull($b['data']['note']['trashed_at']);
        $this->assertSame(409, $this->post('update-note', ['id' => $n['id'], 'title' => 'x'])[0]);
        $this->assertSame('note.trashed', $this->post('update-note', ['id' => $n['id'], 'title' => 'x'])[1]['error_object']['code']);
        $this->assertSame(404, $this->post('restore-note', ['id' => $n['id']], $this->bot)[0]);
        $this->assertSame(404, $this->post('delete-note', ['id' => $n['id'], 'forever' => true], $this->bot)[0]);

        [$s, $b] = $this->post('restore-note', ['id' => $n['id']]);
        $this->assertSame(200, $s);
        $this->assertNull($b['data']['note']['trashed_at']);

        $this->assertSame(400, $this->post('delete-note', ['id' => $n['id'], 'forever' => 'maybe'])[0]);
        [$s, $b] = $this->post('delete-note', ['id' => $n['id'], 'forever' => 'true']);
        $this->assertSame(200, $s);
        $this->assertTrue($b['data']['deleted']);
        $this->assertSame(404, $this->get('get-note', ['id' => $n['id']])[0]);
        $this->assertSame(404, $this->post('restore-note', ['id' => $n['id']])[0]);
    }

    public function testRevisionsListDiffAndRestore(): void
    {
        $n = $this->mkNote(['title' => 'Doc', 'body_md' => "line1\nline2\n"]);
        $this->post('update-note', ['id' => $n['id'], 'expected_version' => 1, 'body_md' => "line1\nline2 changed\nline3\n", 'change_summary' => 'edit']);
        $this->post('update-note', ['id' => $n['id'], 'title' => 'Doc v3']);

        [$s, $b] = $this->get('list-note-revisions', ['note_id' => $n['id']]);
        $this->assertSame(200, $s);
        $this->assertSame([3, 2, 1], array_column($b['data']['revisions'], 'version'));
        $this->assertArrayNotHasKey('body_md', $b['data']['revisions'][0]);
        $this->assertSame('edit', $b['data']['revisions'][1]['change_summary']);
        $withBody = $this->get('list-note-revisions', ['note_id' => $n['id'], 'include_body' => '1', 'limit' => 1, 'offset' => 2])[1]['data']['revisions'];
        $this->assertSame("line1\nline2\n", $withBody[0]['body_md']);
        $this->assertSame(404, $this->get('list-note-revisions', ['note_id' => $n['id']], $this->bot)[0]);

        [$s, $b] = $this->get('diff-note-revisions', ['note_id' => $n['id'], 'from_version' => 1, 'to_version' => 2]);
        $this->assertSame(200, $s);
        $d = $b['data']['diff'];
        $this->assertSame(['added' => 2, 'removed' => 1, 'unchanged' => 1], $d['stats']);
        $this->assertStringContainsString("-line2\n+line2 changed\n+line3\n", $d['unified']);
        $this->assertSame('del', $d['ops'][1]['op']);
        $dd = $this->get('diff-note-revisions', ['note_id' => $n['id']])[1]['data']['diff'];
        $this->assertSame([2, 3], [$dd['from_version'], $dd['to_version']]);
        $this->assertTrue($dd['title_changed']);
        $this->assertSame(404, $this->get('diff-note-revisions', ['note_id' => $n['id'], 'to_version' => 99])[0]);
        $this->assertSame(404, $this->get('diff-note-revisions', ['note_id' => $n['id']], $this->bot)[0]);

        [$s, $b] = $this->post('restore-note-revision', ['note_id' => $n['id'], 'version' => 1, 'expected_version' => 3]);
        $this->assertSame(200, $s);
        $this->assertSame(4, $b['data']['note']['version']);
        $this->assertSame("line1\nline2\n", $b['data']['note']['body_md']);
        $this->assertSame('Doc', $b['data']['note']['title']);
        $revs = $this->get('list-note-revisions', ['note_id' => $n['id']])[1]['data']['revisions'];
        $this->assertCount(4, $revs);
        $this->assertSame('Restored from version 1', $revs[0]['change_summary']);
        $this->assertSame('edit', $revs[2]['change_summary'], 'old revisions untouched');

        [$s, $b] = $this->post('restore-note-revision', ['note_id' => $n['id'], 'version' => 2, 'expected_version' => 3]);
        $this->assertSame(409, $s);
        $this->assertSame(4, $b['current_version']);
        $this->assertSame(404, $this->post('restore-note-revision', ['note_id' => $n['id'], 'version' => 42])[0]);
        $this->assertSame(404, $this->post('restore-note-revision', ['note_id' => $n['id'], 'version' => 1], $this->bot)[0]);
    }

    public function testMalformedJsonAndHeaders(): void
    {
        $res = $this->client()->post('/api/create-note.php', ['body' => '{nope', 'headers' => ['X-API-Key' => $this->alice, 'Content-Type' => 'application/json']]);
        $this->assertSame(400, $res->getStatusCode());
        $this->assertStringContainsString('nosniff', $res->getHeaderLine('X-Content-Type-Options'));
        $this->assertSame(401, $this->client()->get('/api/list-notes.php', ['headers' => ['X-API-Key' => 'nts_' . str_repeat('0', 48)]])->getStatusCode());
    }
}
