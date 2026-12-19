<?php
declare(strict_types=1);

namespace SanctumNotes\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use SanctumNotes\Tests\TestCase;
use Symfony\Component\Process\Process;

final class ProposalsOutboxApiTest extends TestCase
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

    private function mkNote(string $body = "alpha\nbeta\n"): array
    {
        [, $b] = $this->post('create-note', ['title' => 'Target', 'body_md' => $body], $this->alice);
        return $b['data']['note'] ?? $b['data'];
    }

    public function testAuthAndMethodGuards(): void
    {
        $gets = ['inbox-count', 'list-proposals', 'get-proposal', 'list-outbox', 'list-webhooks'];
        $posts = ['inbox-capture', 'create-proposal', 'accept-proposal', 'dismiss-proposal', 'bulk-dismiss-captures', 'ack-outbox', 'create-webhook', 'update-webhook', 'delete-webhook'];
        foreach ($gets as $ep) {
            $this->assertSame(401, $this->client()->get("/api/$ep.php")->getStatusCode(), $ep);
            $this->assertSame(405, $this->post($ep, [])[0], $ep);
        }
        foreach ($posts as $ep) {
            $this->assertSame(401, $this->client()->post("/api/$ep.php", ['json' => []])->getStatusCode(), $ep);
            $this->assertSame(405, $this->get($ep)[0], $ep);
        }
        foreach (['accept-proposal', 'dismiss-proposal', 'bulk-dismiss-captures'] as $ep) {
            $this->assertSame(403, $this->post($ep, ['id' => 1, 'ids' => [1]], $this->bot)[0], $ep);
        }
        foreach (['create-webhook', 'update-webhook', 'delete-webhook'] as $ep) {
            $this->assertSame(403, $this->post($ep, ['url' => 'https://93.184.216.34/'], $this->alice)[0], $ep);
        }
        $this->assertSame(403, $this->get('list-webhooks', [], $this->alice)[0]);
    }

    public function testCaptureRoundtripAcceptAndInboxCount(): void
    {
        [$s, $b] = $this->post('inbox-capture', [
            'title' => 'Clip', 'body_md' => 'Body', 'tags' => ['web'], 'source_url' => 'https://example.com/x', 'source_label' => 'Web', 'kind' => 'patch',
        ], $this->bot);
        $this->assertSame(201, $s, json_encode($b));
        $p = $b['data']['proposal'];
        $this->assertSame('capture', $p['kind']); // convenience endpoint always captures
        $this->assertSame('robot', $p['agent_username']);

        [$s, $b] = $this->get('inbox-count', [], $this->admin);
        $this->assertSame(200, $s);
        $this->assertSame(1, $b['data']['pending_count']);
        $this->assertSame(1, $b['data']['captures']);
        $this->assertSame(0, $b['data']['edits']);

        [$s, $b] = $this->get('list-proposals', ['status' => 'pending'], $this->admin);
        $this->assertSame([$p['id']], array_column($b['data']['proposals'], 'id'));
        $this->assertSame(1, $b['meta']['count']);
        $this->assertSame(200, $this->get('get-proposal', ['id' => $p['id']], $this->bot)[0]);
        $this->assertSame(404, $this->get('get-proposal', ['id' => 99999], $this->admin)[0]);
        $this->assertSame(0, $this->get('list-proposals', [], $this->bot2)[1]['meta']['count']);
        $this->assertSame(404, $this->get('get-proposal', ['id' => $p['id']], $this->bot2)[0]);

        [$s, $b] = $this->post('accept-proposal', ['id' => $p['id'], 'title' => 'Filed'], $this->admin);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertSame('accepted', $b['data']['proposal']['status']);
        $this->assertSame('Filed', $b['data']['proposal']['result_note']['title']);
        $this->assertSame(409, $this->post('accept-proposal', ['id' => $p['id']], $this->admin)[0]);
        $this->assertSame(0, $this->get('inbox-count', [], $this->admin)[1]['data']['pending_count']);
        $this->assertSame(400, $this->post('inbox-capture', ['title' => '', 'body_md' => 'x'], $this->bot)[0]);
    }

    public function testGenericProposalKindsAndStaleConflict(): void
    {
        $n = $this->mkNote();
        $id = $n['id'];
        [$s, $b] = $this->post('create-proposal', ['kind' => 'patch', 'target_note_id' => $id, 'body_md' => "alpha\ngamma\n"], $this->bot);
        $this->assertSame(201, $s, json_encode($b));
        $patch = $b['data']['proposal'];
        $this->assertSame(1, $patch['base_version']);
        $this->assertNotEmpty($patch['diff_hunks']);
        $append = $this->post('create-proposal', ['kind' => 'append', 'target_note_id' => $id, 'body_md' => 'tail'], $this->bot)[1]['data']['proposal'];
        $sum = $this->post('create-proposal', ['kind' => 'summarize', 'target_note_id' => $id, 'body_md' => 'tldr'], $this->bot)[1]['data']['proposal'];
        $this->assertSame(400, $this->post('create-proposal', ['kind' => 'bogus', 'body_md' => 'x'], $this->bot)[0]);
        $this->assertSame(404, $this->post('create-proposal', ['kind' => 'append', 'target_note_id' => 99999, 'body_md' => 'x'], $this->bot)[0]);
        $this->assertCount(1, $this->get('list-proposals', ['target_note_id' => $id, 'kind' => 'append'], $this->admin)[1]['data']['proposals']);
        $this->assertSame(3, $this->get('inbox-count', [], $this->alice)[1]['data']['edits']);

        // human edits the note -> stale patch conflicts with live snapshot
        $this->post('update-note', ['id' => $id, 'body_md' => "alpha\nbeta\nlive\n"], $this->alice);
        [$s, $b] = $this->post('accept-proposal', ['id' => $patch['id']], $this->alice);
        $this->assertSame(409, $s);
        $this->assertSame(2, $b['current_version']);
        $this->assertSame("alpha\nbeta\nlive\n", $b['current_note']['body_md']);
        $this->assertTrue($this->get('get-proposal', ['id' => $patch['id']], $this->alice)[1]['data']['proposal']['is_stale']);
        $this->assertSame(200, $this->post('accept-proposal', ['id' => $patch['id'], 'force' => true], $this->alice)[0]);
        $this->assertSame(200, $this->post('accept-proposal', ['id' => $append['id']], $this->alice)[0]);
        $this->assertSame(409, $this->post('accept-proposal', ['id' => $sum['id'], 'expected_version' => 1], $this->alice)[0]);
        $this->assertSame(200, $this->post('dismiss-proposal', ['id' => $sum['id'], 'note' => 'nope'], $this->alice)[0]);
        $this->assertSame('dismissed', $this->get('get-proposal', ['id' => $sum['id']], $this->alice)[1]['data']['proposal']['status']);
        $this->assertSame(404, $this->post('dismiss-proposal', ['id' => 99999], $this->alice)[0]);
    }

    public function testBulkDismissRejectsMixedRequestsAtomically(): void
    {
        $n = $this->mkNote();
        $caps = [];
        foreach (range(1, 3) as $i) {
            $caps[] = $this->post('inbox-capture', ['title' => "C$i", 'body_md' => 'b'], $this->bot)[1]['data']['proposal']['id'];
        }
        $patch = $this->post('create-proposal', ['kind' => 'patch', 'target_note_id' => $n['id'], 'body_md' => 'x'], $this->bot)[1]['data']['proposal']['id'];
        $append = $this->post('create-proposal', ['kind' => 'append', 'target_note_id' => $n['id'], 'body_md' => 'x'], $this->bot)[1]['data']['proposal']['id'];

        [$s, $b] = $this->post('bulk-dismiss-captures', ['ids' => [$caps[0], $caps[1], $patch, $append]], $this->admin);
        $this->assertSame(422, $s, json_encode($b));
        $this->assertSame('bulk_capture_only', $b['error_object']['code']);
        $this->assertSame([$patch, $append], $b['error_object']['details']['offending_ids']);
        $this->assertSame(5, $this->get('inbox-count', [], $this->admin)[1]['data']['pending_count']);

        $this->assertSame(400, $this->post('bulk-dismiss-captures', ['ids' => 'x'], $this->admin)[0]);
        $this->assertSame(400, $this->post('bulk-dismiss-captures', ['ids' => []], $this->admin)[0]);
        [$s, $b] = $this->post('bulk-dismiss-captures', ['ids' => $caps], $this->admin);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertSame(3, $b['data']['dismissed_count']);
        $this->assertSame($caps, $b['data']['ids']);
        $this->assertSame(2, $this->get('inbox-count', [], $this->admin)[1]['data']['pending_count']);
    }

    public function testAgentPolicyAndRateLimitOverHttp(): void
    {
        $this->post('set-agent-policy', ['agent_user_id' => $this->botId, 'level' => 'inbox_capture', 'max_captures_per_hour' => 1]);
        $this->assertSame(201, $this->post('inbox-capture', ['title' => 'a', 'body_md' => 'b'], $this->bot)[0]);
        [$s, $b] = $this->post('inbox-capture', ['title' => 'a', 'body_md' => 'b'], $this->bot);
        $this->assertSame(403, $s);
        $this->assertSame('policy.rate_limited', $b['error_object']['code']);
        $this->post('set-agent-policy', ['agent_user_id' => $this->bot2Id, 'level' => 'read_full']);
        $this->assertSame(403, $this->post('inbox-capture', ['title' => 'a', 'body_md' => 'b'], $this->bot2)[0]);
    }

    public function testOutboxAndWebhookEndpoints(): void
    {
        $this->post('inbox-capture', ['title' => 'a', 'body_md' => 'b'], $this->bot);
        [$s, $b] = $this->get('list-outbox', [], $this->admin);
        $this->assertSame(200, $s);
        $ev = $b['data']['events'][0];
        $this->assertSame('proposal.submitted', $ev['event_type']);
        $this->assertSame('pending', $ev['status']);
        $this->assertCount(1, $this->get('list-outbox', ['since_id' => 0, 'event_type' => 'proposal.submitted', 'limit' => 5], $this->bot)[1]['data']['events']);
        $this->assertCount(0, $this->get('list-outbox', ['since_id' => $ev['id']], $this->admin)[1]['data']['events']);
        $this->assertSame(400, $this->get('list-outbox', ['status' => 'zzz'], $this->admin)[0]);

        [$s, $b] = $this->post('ack-outbox', ['id' => $ev['id']], $this->admin);
        $this->assertSame(200, $s);
        $this->assertSame('acked', $b['data']['event']['status']);
        $this->assertSame(200, $this->post('ack-outbox', ['event_id' => $ev['id']], $this->admin)[0]);
        $this->assertSame(404, $this->post('ack-outbox', ['id' => 99999], $this->admin)[0]);
        $this->assertSame(404, $this->post('ack-outbox', ['id' => $ev['id']], $this->bot2)[0]);

        // webhooks
        $this->assertSame(400, $this->post('create-webhook', ['url' => 'http://127.0.0.1/x'])[0]);
        $this->assertSame(400, $this->post('create-webhook', ['url' => 'nope'])[0]);
        [$s, $b] = $this->post('create-webhook', ['url' => 'https://93.184.216.34/hook', 'events' => ['proposal.*'], 'name' => 'Hook']);
        $this->assertSame(201, $s, json_encode($b));
        $hook = $b['data']['webhook'];
        $this->assertStringStartsWith('whsec_', $hook['secret']);
        [$s, $b] = $this->get('list-webhooks');
        $this->assertSame(200, $s);
        $this->assertArrayNotHasKey('secret', $b['data']['webhooks'][0]);
        $this->assertStringNotContainsString($hook['secret'], json_encode($b));
        [$s, $b] = $this->post('update-webhook', ['id' => $hook['id'], 'is_active' => false, 'events' => ['*']]);
        $this->assertSame(200, $s);
        $this->assertFalse($b['data']['webhook']['is_active']);
        $this->assertSame(404, $this->post('update-webhook', ['id' => 99999, 'is_active' => true])[0]);
        $this->assertSame(200, $this->post('delete-webhook', ['id' => $hook['id']])[0]);
        $this->assertSame(404, $this->post('delete-webhook', ['id' => $hook['id']])[0]);
        $this->assertSame([], $this->get('list-webhooks')[1]['data']['webhooks']);
    }
}
