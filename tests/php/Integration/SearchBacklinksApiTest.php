<?php
declare(strict_types=1);

namespace SanctumNotes\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use SanctumNotes\Tests\TestCase;
use Symfony\Component\Process\Process;

final class SearchBacklinksApiTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $dbPath = '';
    private string $alice = '';
    private string $bob = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dbPath = $this->tmpDir . '/api.db';
        $pw = 'admin-pass-123';
        [$code] = $this->runCli(['--username=admin', '--email=admin@example.com', '--password=' . $pw], ['NOTES_DB_PATH' => $this->dbPath]);
        $this->assertSame(0, $code);
        $port = random_int(40001, 60000);
        $this->base = "http://127.0.0.1:$port";
        $this->server = new Process([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', __DIR__ . '/../../../public'], null, ['NOTES_DB_PATH' => $this->dbPath]);
        $this->server->start();
        $probe = $this->client();
        $up = false;
        for ($i = 0; $i < 50 && !$up; $i++) {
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
        $login = $c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => $pw]]);
        $csrf = json_decode((string)$login->getBody(), true)['data']['csrf_token'];
        $adminKey = json_decode((string)$c->post('/api/create-api-key.php', ['json' => ['name' => 'admin'], 'headers' => ['X-CSRF-Token' => $csrf]])->getBody(), true)['data']['api_key']['api_key'];
        foreach (['alice', 'bob'] as $name) {
            $res = $this->client()->post('/api/create-user.php', ['json' => [
                'username' => $name, 'email' => "$name@example.com", 'password' => 'password-123', 'account_type' => 'human',
            ], 'headers' => ['X-API-Key' => $adminKey]]);
            $uid = json_decode((string)$res->getBody(), true)['data']['user']['id'];
            $kr = $this->client()->post('/api/create-api-key.php', ['json' => ['name' => $name, 'user_id' => $uid], 'headers' => ['X-API-Key' => $adminKey]]);
            $this->{$name} = json_decode((string)$kr->getBody(), true)['data']['api_key']['api_key'];
        }
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        parent::tearDown();
    }

    private function client(?CookieJar $jar = null): Client
    {
        return new Client(['base_uri' => $this->base, 'http_errors' => false, 'timeout' => 10, 'cookies' => $jar ?? false]);
    }

    /** @return array{0:int,1:array} */
    private function post(string $ep, array $json, ?string $key = null): array
    {
        $res = $this->client()->post("/api/$ep.php", ['json' => $json, 'headers' => ['X-API-Key' => $key ?? $this->alice]]);
        return [$res->getStatusCode(), json_decode((string)$res->getBody(), true) ?? []];
    }

    /** @return array{0:int,1:array} */
    private function get(string $ep, array $query = [], ?string $key = null): array
    {
        $headers = $key === '' ? [] : ['X-API-Key' => $key ?? $this->alice];
        $res = $this->client()->get("/api/$ep.php", ['query' => $query, 'headers' => $headers]);
        return [$res->getStatusCode(), json_decode((string)$res->getBody(), true) ?? []];
    }

    private function mk(string $title, string $body, ?string $key = null): int
    {
        [$s, $b] = $this->post('create-note', ['title' => $title, 'body_md' => $body], $key);
        $this->assertSame(201, $s, json_encode($b));
        return $b['data']['note']['id'];
    }

    public function testAuthAndMethodGuards(): void
    {
        foreach (['search', 'backlinks', 'list-tags', 'graph-summary'] as $ep) {
            $this->assertSame(401, $this->get($ep, [], '')[0], $ep);
            $this->assertSame(405, $this->client()->post("/api/$ep.php", ['headers' => ['X-API-Key' => $this->alice]])->getStatusCode(), $ep);
        }
    }

    public function testSearchBacklinksTagsAndGraph(): void
    {
        $hub = $this->mk('Hub Page', 'central #wiki');
        $a = $this->mk('Alpha', 'Quantum widgets: see [[Hub Page|the hub]] and [[Missing Page]] #wiki #sci/physics');
        $this->mk('Bob private', 'Quantum secrets [[Hub Page]] #wiki', $this->bob);
        // The P1 endpoints do not load links_tags.php; build derived indexes via the reindex CLI.
        [$code, $out] = $this->runPhp(__DIR__ . '/../../../tools/reindex-fts.php', [], ['NOTES_DB_PATH' => $this->dbPath]);
        $this->assertSame(0, $code, $out);

        [$s, $b] = $this->get('search', ['q' => 'quantum']);
        $this->assertSame(200, $s);
        $this->assertTrue($b['success']);
        $this->assertSame([$a], array_column($b['data']['items'], 'id'), 'only own notes');
        $this->assertSame($b['data']['items'], $b['data']['results']);
        $this->assertSame(1, $b['meta']['total']);
        $this->assertStringContainsString('<mark>', $b['data']['items'][0]['snippet']);

        [$s, $b] = $this->get('search', ['q' => 'tag:wiki', 'limit' => 1]);
        $this->assertSame(200, $s);
        $this->assertSame(2, $b['meta']['total']);
        $this->assertCount(1, $b['data']['items']);

        [$s, $b] = $this->get('search', ['q' => 'quantum', 'tag' => 'sci', 'type' => 'note', 'pinned' => '0']);
        $this->assertSame([$a], array_column($b['data']['items'], 'id'));
        [$s, $b] = $this->get('search', ['q' => 'quantum', 'tag' => 'nothing']);
        $this->assertSame(0, $b['meta']['total']);
        [$s, $b] = $this->get('search', ['q' => '"((:- OR']);
        $this->assertSame(200, $s, 'hostile query never errors');
        [$s] = $this->get('search', ['q' => 'x', 'type' => 'bogus']);
        $this->assertSame(400, $s);
        [$s, $b] = $this->get('search', ['q' => ['array']]);
        $this->assertSame(200, $s);

        [$s, $b] = $this->get('backlinks', ['note_id' => $hub]);
        $this->assertSame(200, $s);
        $this->assertSame([$a], array_column($b['data']['incoming'], 'note_id'));
        $this->assertStringContainsString('[[Hub Page|the hub]]', $b['data']['incoming'][0]['snippet']);
        [$s, $b] = $this->get('backlinks', ['note_id' => $a]);
        $this->assertSame('Hub Page', $b['data']['outgoing'][0]['title']);
        $this->assertSame('Missing Page', $b['data']['unresolved'][0]['target']);
        $this->assertSame(400, $this->get('backlinks')[0]);
        $this->assertSame(404, $this->get('backlinks', ['note_id' => $hub], $this->bob)[0], 'no cross-user access');

        [$s, $b] = $this->get('list-tags');
        $this->assertSame(200, $s);
        $this->assertSame([['tag' => 'wiki', 'count' => 2], ['tag' => 'sci/physics', 'count' => 1]], $b['data']['tags']);

        [$s, $b] = $this->get('graph-summary');
        $this->assertSame(200, $s);
        $this->assertSame(2, $b['data']['graph']['total_notes']);
        $this->assertSame(2, $b['data']['graph']['linked_notes']);
        $this->assertSame('missing page', $b['data']['graph']['unresolved_targets'][0]['normalized']);
    }
}
