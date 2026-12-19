<?php
declare(strict_types=1);

namespace SanctumNotes\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use SanctumNotes\Tests\TestCase;
use Symfony\Component\Process\Process;

final class DailyApiTest extends TestCase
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

    public function testAuthAndMethodGuards(): void
    {
        foreach (['daily-note', 'list-daily-notes', 'list-templates'] as $ep) {
            $this->assertSame(401, $this->client()->get("/api/$ep.php")->getStatusCode(), $ep);
            $this->assertSame(405, $this->client()->post("/api/$ep.php", ['headers' => ['X-API-Key' => $this->alice]])->getStatusCode(), $ep);
        }
        foreach (['daily-append', 'create-template', 'update-template', 'delete-template', 'apply-template'] as $ep) {
            $this->assertSame(401, $this->client()->post("/api/$ep.php", ['json' => []])->getStatusCode(), $ep);
            $this->assertSame(405, $this->client()->get("/api/$ep.php", ['headers' => ['X-API-Key' => $this->alice]])->getStatusCode(), $ep);
        }
    }

    public function testDailyNoteLifecycle(): void
    {
        [$s, $b] = $this->get('daily-note', ['date' => '2026-03-07']);
        $this->assertSame(200, $s);
        $this->assertNull($b['data']['note']);
        $this->assertSame('2026-03-07', $b['data']['date']);

        [$s, $b] = $this->get('daily-note', ['date' => '2026-03-07', 'create' => '1']);
        $this->assertSame(200, $s);
        $id = $b['data']['note']['id'];
        $this->assertSame("# 2026-03-07 (Saturday)\n", $b['data']['note']['body_md']);
        $this->assertSame([ '2026-03-07' => $id], $b['data']['month_dates']);
        $this->assertSame($id, $this->get('daily-note', ['date' => '2026-03-07', 'create' => 'true'])[1]['data']['note']['id']);

        $this->get('daily-note', ['date' => '2026-03-01', 'create' => '1']);
        $b = $this->get('daily-note', ['date' => '2026-03-05'])[1];
        $this->assertSame('2026-03-01', $b['data']['neighbors']['prev_date']);
        $this->assertSame('2026-03-07', $b['data']['neighbors']['next_date']);

        $b = $this->get('daily-note', ['tz' => 'Pacific/Auckland'])[1];
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d$/', $b['data']['date']);
        $this->assertSame(400, $this->get('daily-note', ['tz' => 'Mars/Base'])[0]);
        $this->assertSame(400, $this->get('daily-note', ['date' => '2026-02-30'])[0]);
        $this->assertSame(400, $this->get('daily-note', ['date' => '2026-03-07', 'create' => 'maybe'])[0]);
    }

    public function testQuickAppend(): void
    {
        [$s, $b] = $this->post('daily-append', ['date' => '2026-03-07', 'content' => 'Coffee with Sam']);
        $this->assertSame(201, $s, json_encode($b));
        $this->assertTrue($b['data']['created']);
        $this->assertMatchesRegularExpression('/^- \*\*\d\d:\d\d\*\* Coffee with Sam$/', $b['data']['entry']);
        $this->assertSame('api', $b['data']['note']['source_type']);

        [$s, $b] = $this->post('daily-append', [
            'date' => '2026-03-07', 'content' => 'raw', 'with_timestamp' => false,
            'source_type' => 'web_clip', 'source_ref' => 'r', 'source_url' => 'https://example.com',
        ]);
        $this->assertSame(201, $s);
        $this->assertFalse($b['data']['created']);
        $this->assertSame('raw', $b['data']['entry']);
        $this->assertSame('web_clip', $b['data']['note']['source_type']);
        $this->assertStringContainsString("Coffee with Sam\n\nraw", $b['data']['note']['body_md']);

        $this->assertSame(400, $this->post('daily-append', ['content' => '  '])[0]);
        $this->assertSame(400, $this->post('daily-append', [])[0]);
        $this->assertSame(400, $this->post('daily-append', ['content' => 'x', 'with_timestamp' => 'perhaps'])[0]);
        [$s, $b] = $this->post('daily-append', ['content' => 'bot note', 'date' => '2026-03-08', 'source_type' => 'human'], $this->bot);
        $this->assertSame(201, $s);
        $this->assertSame('agent', $b['data']['note']['source_type']);
    }

    public function testListDailyNotes(): void
    {
        foreach (['2026-02-27', '2026-03-01', '2026-03-31'] as $d) {
            $this->get('daily-note', ['date' => $d, 'create' => '1']);
        }
        $dates = fn(array $q) => array_column($this->get('list-daily-notes', $q)[1]['data']['notes'], 'daily_date');
        $this->assertSame(['2026-03-31', '2026-03-01', '2026-02-27'], $dates([]));
        $this->assertSame(['2026-03-31', '2026-03-01'], $dates(['month' => '2026-03']));
        $this->assertSame(['2026-02-27'], $dates(['month' => '2026-02']));
        $this->assertSame(['2026-03-01'], $dates(['from' => '2026-03-01', 'to' => '2026-03-30']));
        $this->assertSame(['2026-03-31'], $dates(['limit' => '1']));
        $this->assertSame([], array_column($this->get('list-daily-notes', [], $this->admin)[1]['data']['notes'], 'id'));
        $this->assertSame(400, $this->get('list-daily-notes', ['month' => '2026-13'])[0]);
        $this->assertSame(400, $this->get('list-daily-notes', ['from' => 'bad'])[0]);
    }

    public function testTemplatesCrudAndAccess(): void
    {
        [$s, $b] = $this->post('create-template', ['name' => 'Standup', 'body_md' => "# {{title}} {{date}}\n"]);
        $this->assertSame(201, $s, json_encode($b));
        $t = $b['data']['template'];
        $this->assertSame('standup', $t['slug']);
        $this->assertSame(400, $this->post('create-template', ['name' => ''])[0]);

        $this->assertCount(1, $this->get('list-templates', [], $this->bot)[1]['data']['templates']);

        // Non-owner cannot touch it; admin can.
        $this->assertSame(404, $this->post('update-template', ['id' => $t['id'], 'name' => 'x'], $this->bot)[0]);
        $this->assertSame(404, $this->post('delete-template', ['id' => $t['id']], $this->bot)[0]);
        [$s, $b] = $this->post('update-template', ['id' => $t['id'], 'name' => 'Standup 2', 'is_daily_default' => true], $this->admin);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertTrue($b['data']['template']['is_daily_default']);
        $this->assertSame(404, $this->post('update-template', ['id' => 999, 'name' => 'x'])[0]);

        // Agents may not set the daily default.
        $this->assertSame(403, $this->post('create-template', ['name' => 'Bot', 'is_daily_default' => true], $this->bot)[0]);
        [$s, $b] = $this->post('create-template', ['name' => 'Bot T'], $this->bot);
        $this->assertSame(201, $s);
        $this->assertSame(403, $this->post('update-template', ['id' => $b['data']['template']['id'], 'is_daily_default' => true], $this->bot)[0]);

        // Default template is used for new daily notes.
        $d = $this->get('daily-note', ['date' => '2026-03-07', 'create' => '1'])[1];
        $this->assertStringStartsWith('# 2026-03-07 2026-03-07', $d['data']['note']['body_md']);

        // Notebook access checks on default_notebook_id.
        $this->assertSame(404, $this->post('create-template', ['name' => 'N', 'default_notebook_id' => 99999])[0]);
        $this->assertSame(404, $this->post('update-template', ['id' => $t['id'], 'default_notebook_id' => 99999], $this->admin)[0]);

        $this->assertSame(200, $this->post('delete-template', ['id' => $t['id']])[0]);
        $this->assertSame(404, $this->post('delete-template', ['id' => $t['id']])[0]);
    }

    public function testApplyTemplate(): void
    {
        $nb = $this->post('create-notebook', ['name' => 'Meetings'])[1]['data']['notebook'];
        $t = $this->post('create-template', ['name' => 'Meeting', 'body_md' => "# {{title}}\n{{weekday}} {{date}}", 'default_notebook_id' => $nb['id']])[1]['data']['template'];

        [$s, $b] = $this->post('apply-template', ['template_id' => $t['id'], 'title' => 'Kickoff', 'vars' => ['date' => '2026-03-07']]);
        $this->assertSame(201, $s, json_encode($b));
        $this->assertSame("# Kickoff\nSaturday 2026-03-07", $b['data']['note']['body_md']);
        $this->assertSame('Kickoff', $b['data']['note']['title']);
        $this->assertSame($nb['id'], $b['data']['note']['notebook_id']);

        [$s, $b] = $this->post('apply-template', ['template_id' => $t['id']]);
        $this->assertSame('Meeting', $b['data']['note']['title']);

        $other = $this->post('create-notebook', ['name' => 'Other'])[1]['data']['notebook'];
        $this->assertSame($other['id'], $this->post('apply-template', ['template_id' => $t['id'], 'notebook_id' => $other['id']])[1]['data']['note']['notebook_id']);
        $this->assertSame(404, $this->post('apply-template', ['template_id' => $t['id'], 'notebook_id' => $other['id']], $this->bot)[0]);

        // Default notebook not owned by caller -> falls back to the caller's inbox.
        $inbox = $this->post('apply-template', ['template_id' => $t['id']], $this->bot)[1]['data']['note'];
        $this->assertNotSame($nb['id'], $inbox['notebook_id']);
        $this->assertSame('agent', $inbox['source_type']);

        $this->assertSame(404, $this->post('apply-template', ['template_id' => 999])[0]);
        $this->assertSame(400, $this->post('apply-template', ['template_id' => $t['id'], 'title' => ['x']])[0]);
    }
}
