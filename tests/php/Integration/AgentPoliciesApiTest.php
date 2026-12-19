<?php
declare(strict_types=1);

namespace SanctumNotes\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use SanctumNotes\Tests\TestCase;
use Symfony\Component\Process\Process;

final class AgentPoliciesApiTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $admin = '';
    private string $alice = '';
    private string $bot = '';
    private string $bot2 = '';
    private int $botId = 0;
    private int $bot2Id = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $dbPath = $this->tmpDir . '/api.db';
        [$code] = $this->runCli(['--username=admin', '--email=admin@example.com', '--password=admin-pass-123'], ['NOTES_DB_PATH' => $dbPath]);
        $this->assertSame(0, $code);
        $port = random_int(40001, 60000);
        $this->base = "http://127.0.0.1:$port";
        $this->server = new Process([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', __DIR__ . '/../../../public'], null, ['NOTES_DB_PATH' => $dbPath]);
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
        $login = $c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => 'admin-pass-123']]);
        $csrf = json_decode((string)$login->getBody(), true)['data']['csrf_token'];
        $this->admin = json_decode((string)$c->post('/api/create-api-key.php', ['json' => ['name' => 'admin'], 'headers' => ['X-CSRF-Token' => $csrf]])->getBody(), true)['data']['api_key']['api_key'];
        foreach ([['alice', 'human'], ['robot', 'agent'], ['robot2', 'agent']] as [$name, $type]) {
            $res = $this->client()->post('/api/create-user.php', ['json' => [
                'username' => $name, 'email' => "$name@example.com", 'password' => 'password-123', 'account_type' => $type,
            ], 'headers' => ['X-API-Key' => $this->admin]]);
            $uid = json_decode((string)$res->getBody(), true)['data']['user']['id'];
            $kr = $this->client()->post('/api/create-api-key.php', ['json' => ['name' => $name, 'user_id' => $uid], 'headers' => ['X-API-Key' => $this->admin]]);
            $key = json_decode((string)$kr->getBody(), true)['data']['api_key']['api_key'];
            match ($name) {
                'alice' => $this->alice = $key,
                'robot' => [$this->bot, $this->botId] = [$key, $uid],
                default => [$this->bot2, $this->bot2Id] = [$key, $uid],
            };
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
    private function post(string $ep, array $json, ?string $key = null): array
    {
        $res = $this->client()->post("/api/$ep.php", ['json' => $json, 'headers' => ['X-API-Key' => $key ?? $this->admin]]);
        return [$res->getStatusCode(), json_decode((string)$res->getBody(), true) ?? []];
    }

    /** @return array{0:int,1:array} */
    private function get(string $ep, array $q = [], ?string $key = null): array
    {
        $res = $this->client()->get("/api/$ep.php", ['query' => $q, 'headers' => ['X-API-Key' => $key ?? $this->admin]]);
        return [$res->getStatusCode(), json_decode((string)$res->getBody(), true) ?? []];
    }

    public function testAuthAndMethodGuards(): void
    {
        $this->assertSame(401, $this->client()->get('/api/list-agent-policies.php')->getStatusCode());
        $this->assertSame(401, $this->client()->get('/api/check-agent-policy.php')->getStatusCode());
        foreach (['set-agent-policy', 'delete-agent-policy'] as $ep) {
            $this->assertSame(401, $this->client()->post("/api/$ep.php", ['json' => []])->getStatusCode(), $ep);
            $this->assertSame(405, $this->client()->get("/api/$ep.php", ['headers' => ['X-API-Key' => $this->admin]])->getStatusCode(), $ep);
            $this->assertSame(403, $this->post($ep, [], $this->alice)[0], $ep);
            $this->assertSame(403, $this->post($ep, [], $this->bot)[0], $ep);
        }
        $this->assertSame(405, $this->post('list-agent-policies', [])[0]);
        $this->assertSame(403, $this->get('list-agent-policies', [], $this->alice)[0]);
    }

    public function testSetListDelete(): void
    {
        [$s, $b] = $this->post('set-agent-policy', ['agent_user_id' => $this->botId, 'level' => 'read_full', 'max_captures_per_hour' => 3]);
        $this->assertSame(200, $s, json_encode($b));
        $id = $b['data']['policy']['id'];
        $this->assertSame('Read Full', $b['data']['policy']['label']);
        $this->assertSame(400, $this->post('set-agent-policy', ['agent_user_id' => $this->botId, 'level' => 'zzz'])[0]);
        $this->assertSame(404, $this->post('set-agent-policy', ['agent_user_id' => 99999, 'level' => 'read_full'])[0]);
        $this->assertSame(400, $this->post('set-agent-policy', ['agent_user_id' => $this->botId, 'level' => 'read_full', 'max_captures_per_hour' => 'x'])[0]);

        $this->post('set-agent-policy', ['agent_user_id' => $this->bot2Id, 'level' => 'full_manage']);
        [$s, $b] = $this->get('list-agent-policies');
        $this->assertSame(200, $s);
        $this->assertCount(2, $b['data']['policies']);
        $this->assertCount(5, $b['data']['levels']);
        $this->assertCount(1, $this->get('list-agent-policies', ['agent_user_id' => $this->bot2Id])[1]['data']['policies']);
        // An agent sees only its own policies, and cannot read another agent's.
        $this->assertSame($this->botId, $this->get('list-agent-policies', [], $this->bot)[1]['data']['policies'][0]['agent_user_id']);
        $this->assertSame(403, $this->get('list-agent-policies', ['agent_user_id' => $this->bot2Id], $this->bot)[0]);

        $this->assertSame(404, $this->post('delete-agent-policy', ['id' => 99999])[0]);
        $this->assertSame(200, $this->post('delete-agent-policy', ['id' => $id])[0]);
        // Global row is reset, not removed.
        $row = $this->get('list-agent-policies', ['agent_user_id' => $this->botId])[1]['data']['policies'][0];
        $this->assertSame('inbox_capture', $row['level']);
    }

    public function testCheckEndpoint(): void
    {
        $this->post('set-agent-policy', ['agent_user_id' => $this->botId, 'level' => 'search_snippets_only']);
        [$s, $b] = $this->get('check-agent-policy', ['action' => 'read_note'], $this->bot);
        $this->assertSame(200, $s);
        $this->assertFalse($b['data']['decision']['allowed']);
        $this->assertSame('policy.snippets_only', $b['data']['decision']['error_code']);

        [, $b] = $this->get('check-agent-policy', ['agent_user_id' => $this->botId]);
        $this->assertCount(10, $b['data']['checks']);
        $this->assertTrue($b['data']['checks']['search']['allowed']);

        $res = $this->post('check-agent-policy', ['agent_user_id' => $this->botId, 'action' => 'search'], $this->admin);
        $this->assertTrue($res[1]['data']['decision']['allowed']);

        [, $b] = $this->get('check-agent-policy', ['action' => 'delete_note'], $this->alice);
        $this->assertSame('human', $b['data']['decision']['reason']);
        $this->assertNull($b['data']['policy']);

        $this->assertSame(400, $this->get('check-agent-policy', ['action' => 'fly'])[0]);
        $this->assertSame(403, $this->get('check-agent-policy', ['agent_user_id' => $this->bot2Id], $this->bot)[0]);
        $this->assertSame(404, $this->get('check-agent-policy', ['agent_user_id' => 99999])[0]);
    }
}
