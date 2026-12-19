<?php
declare(strict_types=1);

namespace SanctumNotes\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use SanctumNotes\Tests\TestCase;
use Symfony\Component\Process\Process;

/** P5-4: HTTP roundtrip of /companion-bridge/api/v1/*.php and the /admin/companion.php page. */
final class CompanionBridgeApiTest extends TestCase
{
    private const POLL = 'poll-key-for-tests';

    private ?Process $server = null;
    private string $base = '';
    private string $apiKey = '';
    private int $noteId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $dbPath = $this->tmpDir . '/api.db';
        [$code] = $this->runCli(['--username=admin', '--email=admin@example.com', '--password=admin-pass-123'], ['NOTES_DB_PATH' => $dbPath]);
        $this->assertSame(0, $code);
        $this->startServer($dbPath, ['NOTES_COMPANION_ENABLED' => '1', 'NOTES_COMPANION_POLL_KEY' => self::POLL]);

        $c = $this->client(new CookieJar());
        $login = $c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => 'admin-pass-123']]);
        $csrf = json_decode((string)$login->getBody(), true)['data']['csrf_token'];
        $this->apiKey = json_decode((string)$c->post('/api/create-api-key.php', ['json' => ['name' => 'admin'], 'headers' => ['X-CSRF-Token' => $csrf]])->getBody(), true)['data']['api_key']['api_key'];
        foreach ([['alice', 'human'], ['robot', 'agent']] as [$name, $type]) {
            $this->client()->post('/api/create-user.php', ['json' => [
                'username' => $name, 'email' => "$name@example.com", 'password' => 'password-123', 'account_type' => $type,
            ], 'headers' => ['X-API-Key' => $this->apiKey]]);
        }
        $note = $this->client()->post('/api/create-note.php', ['json' => ['title' => 'Admin plan', 'body_md' => 'x'], 'headers' => ['X-API-Key' => $this->apiKey]]);
        $this->noteId = (int)json_decode((string)$note->getBody(), true)['data']['note']['id'];
    }

    private function startServer(string $dbPath, array $env): void
    {
        $port = random_int(40001, 60000);
        $this->base = "http://127.0.0.1:$port";
        $this->server = new Process(
            [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', __DIR__ . '/../../../public'],
            null,
            $env + ['NOTES_DB_PATH' => $dbPath, 'NOTES_COMPANION_DB_PATH' => $this->tmpDir . '/companion_bridge_webchat.db']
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

    /** @return array{0:Client,1:string} logged-in cookie client + CSRF token */
    private function login(string $user, string $pass): array
    {
        $c = $this->client(new CookieJar());
        $r = $c->post('/api/session-login.php', ['json' => ['username' => $user, 'password' => $pass]]);
        $this->assertSame(200, $r->getStatusCode());
        return [$c, json_decode((string)$r->getBody(), true)['data']['csrf_token']];
    }

    /** @return array{0:int,1:array,2:array<string,string>} */
    private function call(Client $c, string $method, string $ep, array $opts = []): array
    {
        $res = $c->request($method, "/companion-bridge/api/v1/$ep.php", $opts);
        return [$res->getStatusCode(), json_decode((string)$res->getBody(), true) ?? [], array_map(fn($v) => $v[0], $res->getHeaders())];
    }

    private function poller(): array
    {
        return ['headers' => ['Authorization' => 'Bearer ' . self::POLL]];
    }

    public function testHealthIsPublicWithSecurityHeaders(): void
    {
        [$s, $b, $h] = $this->call($this->client(), 'GET', 'health');
        $this->assertSame(200, $s);
        $this->assertSame('ok', $b['status']);
        $this->assertTrue($b['enabled']);
        $this->assertSame('nosniff', $h['X-Content-Type-Options'] ?? null);
        $this->assertSame('no-store', $h['Cache-Control'] ?? null);
        $this->assertSame(405, $this->call($this->client(), 'POST', 'health')[0]);
    }

    public function testFullRoundTripWithNoteContextAndThreadIsolation(): void
    {
        [$admin, $csrf] = $this->login('admin', 'admin-pass-123');
        $hdr = ['X-CSRF-Token' => $csrf];

        // Auth + CSRF guards.
        $this->assertSame(401, $this->call($this->client(), 'GET', 'threads')[0]);
        $this->assertSame(403, $this->call($admin, 'POST', 'threads', ['json' => []])[0], 'missing CSRF');
        $this->assertSame(401, $this->call($admin, 'GET', 'threads', ['headers' => ['Authorization' => 'Bearer nope']])[0], 'bad bearer never falls back to the session');
        $this->assertSame(403, $this->call($this->client(), 'GET', 'threads', ['headers' => ['Authorization' => 'Bearer ' . $this->apiKey]])[0], 'standard key refused');

        [$s, $b] = $this->call($admin, 'POST', 'threads', ['json' => ['title' => 'Plans'], 'headers' => $hdr]);
        $this->assertSame(201, $s);
        $thread = $b['data']['thread']['id'];
        $this->assertSame([$thread], array_column($this->call($admin, 'GET', 'threads')[1]['data']['threads'], 'id'));

        [$s, $b] = $this->call($admin, 'POST', 'messages', ['json' => [
            'thread_id' => $thread, 'body' => 'Summarise this',
            'context' => ['note_id' => $this->noteId, 'note_title' => 'x', 'selection_text' => 'the selected bit'],
        ], 'headers' => $hdr]);
        $this->assertSame(201, $s);
        $msgId = $b['data']['message']['id'];
        $this->assertSame('Admin plan', $b['data']['message']['note']['title']);
        $this->assertStringNotContainsString('the selected bit', json_encode($b));

        // Over-long and empty messages.
        $this->assertSame(413, $this->call($admin, 'POST', 'messages', ['json' => ['body' => str_repeat('a', 16385)], 'headers' => $hdr])[0]);
        $this->assertSame(400, $this->call($admin, 'POST', 'messages', ['json' => ['body' => ' '], 'headers' => $hdr])[0]);
        $this->assertSame(400, $this->call($admin, 'GET', 'messages')[0], 'thread_id required');

        // The poller sees the note context and a per-user hidden key; humans cannot poll.
        $this->assertSame(401, $this->call($this->client(), 'GET', 'poll')[0]);
        $this->assertSame(401, $this->call($this->client(), 'GET', 'poll', ['headers' => ['Authorization' => 'Bearer wrong']])[0]);
        $this->assertSame(401, $this->call($admin, 'GET', 'poll')[0], 'a session is not a poll credential');
        [$s, $b] = $this->call($this->client(), 'GET', 'poll', $this->poller() + ['query' => ['since_id' => 0, 'limit' => 10]]);
        $this->assertSame(200, $s);
        $this->assertCount(1, $b['data']['messages']);
        $item = $b['data']['messages'][0];
        $this->assertSame($msgId, $item['message_id']);
        $this->assertSame($this->noteId, $item['context']['note_id']);
        $this->assertSame('the selected bit', $item['context']['selection_text']);
        $userToken = $item['api_key'];
        $this->assertMatchesRegularExpression('/^nts_[0-9a-f]{48}$/', $userToken);

        // The hidden key never shows up in the user's key list; it works as that user's companion token.
        $list = json_decode((string)$this->client()->get('/api/list-api-keys.php', ['headers' => ['X-API-Key' => $this->apiKey]])->getBody(), true);
        $this->assertStringNotContainsString($userToken, json_encode($list));
        $this->assertStringNotContainsString('companion_bridge', json_encode($list));
        [$s, $b] = $this->call($this->client(), 'GET', 'threads', ['headers' => ['Authorization' => 'Bearer ' . $userToken]]);
        $this->assertSame(200, $s);
        $this->assertSame([$thread], array_column($b['data']['threads'], 'id'));
        $this->assertSame(403, $this->call($this->client(), 'GET', 'poll', ['headers' => ['Authorization' => 'Bearer ' . $userToken]])[0], 'user token cannot poll');

        // Ack then no redelivery.
        $this->assertSame(401, $this->call($this->client(), 'POST', 'ack', ['json' => ['ids' => [$msgId]]])[0]);
        $this->assertSame(400, $this->call($this->client(), 'POST', 'ack', ['json' => ['ids' => []]] + $this->poller())[0]);
        [$s, $b] = $this->call($this->client(), 'POST', 'ack', ['json' => ['ids' => [$msgId]]] + $this->poller());
        $this->assertSame([200, 1], [$s, $b['data']['acked']]);
        $this->assertSame([], $this->call($this->client(), 'GET', 'poll', $this->poller())[1]['data']['messages']);

        // Reply, then the browser sees it.
        $this->assertSame(401, $this->call($this->client(), 'POST', 'reply', ['json' => ['thread_id' => $thread, 'body' => 'x']])[0]);
        $this->assertSame(404, $this->call($this->client(), 'POST', 'reply', ['json' => ['thread_id' => 'nope', 'body' => 'x']] + $this->poller())[0]);
        [$s, $b] = $this->call($this->client(), 'POST', 'reply', ['json' => ['thread_id' => $thread, 'body' => '**Done**', 'in_reply_to_id' => $msgId]] + $this->poller());
        $this->assertSame(201, $s);
        $this->assertSame('out', $b['data']['message']['direction']);
        [$s, $b] = $this->call($admin, 'GET', 'messages', ['query' => ['thread_id' => $thread, 'after_id' => $msgId]]);
        $this->assertSame(200, $s);
        $this->assertSame(['**Done**'], array_column($b['data']['messages'], 'body'));
        $all = $this->call($admin, 'GET', 'messages', ['query' => ['thread_id' => $thread]])[1]['data']['messages'];
        $this->assertSame('replied', $all[0]['status']);

        // Another user cannot read or write admin's thread.
        [$alice, $aCsrf] = $this->login('alice', 'password-123');
        $this->assertSame(404, $this->call($alice, 'GET', 'messages', ['query' => ['thread_id' => $thread]])[0]);
        $this->assertSame(404, $this->call($alice, 'POST', 'messages', ['json' => ['thread_id' => $thread, 'body' => 'hi'], 'headers' => ['X-CSRF-Token' => $aCsrf]])[0]);
        $this->assertSame([], $this->call($alice, 'GET', 'threads')[1]['data']['threads']);
        // ... and alice cannot attach admin's note as context.
        [, $b] = $this->call($alice, 'POST', 'messages', ['json' => ['body' => 'look', 'context' => ['note_id' => $this->noteId]], 'headers' => ['X-CSRF-Token' => $aCsrf]]);
        $this->assertNull($b['data']['message']['note']);

        // Methods.
        $this->assertSame(405, $this->call($admin, 'DELETE', 'threads', ['headers' => $hdr])[0]);
        $this->assertSame(405, $this->call($this->client(), 'POST', 'poll', $this->poller())[0]);
        $this->assertSame(405, $this->call($this->client(), 'GET', 'ack', $this->poller())[0]);
        $this->assertSame(405, $this->call($this->client(), 'GET', 'reply', $this->poller())[0]);
    }

    public function testCompanionPageSmokeAndAsset(): void
    {
        $this->assertSame('/admin/login.php', parse_url($this->client()->get('/admin/companion.php', ['allow_redirects' => false])->getHeaderLine('Location'), PHP_URL_PATH));

        [$admin] = $this->login('admin', 'admin-pass-123');
        $res = $admin->get('/admin/companion.php');
        $html = (string)$res->getBody();
        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringContainsString('<title>Ask Archivist · Notes</title>', $html);
        $this->assertStringContainsString('id="companion-app"', $html);
        $this->assertStringContainsString('data-companion-name="Archivist"', $html);
        $this->assertStringContainsString('/assets/js/companion-boot.js', $html);
        $this->assertStringNotContainsString('note-companion-bubble', $html);
        $this->assertStringNotContainsString('id="note-bottom-bar"', $html);
        $this->assertStringNotContainsString(self::POLL, $html);
        $this->assertStringNotContainsString('nts_', $html, 'no key material in the page');

        // Expand hand-off: validated context lands in <main>.
        $ctx = rawurlencode(json_encode(['note_id' => $this->noteId, 'page' => 'notes', 'evil' => 'x']));
        $html = (string)$admin->get('/admin/companion.php?ctx=' . $ctx)->getBody();
        $this->assertStringContainsString('&quot;note_id&quot;:' . $this->noteId, $html);
        $this->assertStringNotContainsString('evil', $html);

        // Workspace-style page: bubble + boot script, labelled per config.
        $page = (string)$admin->get('/admin/settings.php')->getBody();
        $this->assertStringContainsString('class="note-companion-bubble" aria-label="Ask Archivist"', $page);
        $this->assertStringContainsString('/assets/js/companion-boot.js', $page);

        // Static assets are served, with no external hosts.
        foreach (['/assets/js/companion-boot.js', '/assets/vendor/sanctum-companion-shell/css/companion.css',
                     '/assets/vendor/sanctum-companion-shell/js/chat/message-view.js'] as $path) {
            $r = $this->client()->get($path);
            $this->assertSame(200, $r->getStatusCode(), $path);
            $this->assertDoesNotMatchRegularExpression('#https?://(?!www\.w3\.org)#', (string)$r->getBody(), $path);
        }
    }

    public function testDisabledCompanionIsANoOpAndEndpointsFailClosed(): void
    {
        $this->server?->stop();
        $this->startServer($this->tmpDir . '/api.db', ['NOTES_COMPANION_ENABLED' => '0', 'NOTES_COMPANION_POLL_KEY' => self::POLL]);
        [$admin, $csrf] = $this->login('admin', 'admin-pass-123');
        $this->assertSame(503, $this->call($admin, 'GET', 'threads')[0]);
        $this->assertSame(503, $this->call($admin, 'POST', 'messages', ['json' => ['body' => 'x'], 'headers' => ['X-CSRF-Token' => $csrf]])[0]);
        $this->assertSame(503, $this->call($this->client(), 'GET', 'poll', $this->poller())[0]);
        $this->assertFalse($this->call($this->client(), 'GET', 'health')[1]['enabled']);

        $page = (string)$admin->get('/admin/settings.php')->getBody();
        $this->assertStringNotContainsString('note-companion-bubble', $page);
        $this->assertStringNotContainsString('companion-boot.js', $page);
        $html = (string)$admin->get('/admin/companion.php')->getBody();
        $this->assertStringContainsString('data-companion-enabled="0"', $html);
    }

    public function testNamedCompanionBranding(): void
    {
        $this->server?->stop();
        $this->startServer($this->tmpDir . '/api.db', ['NOTES_COMPANION_ENABLED' => '1', 'NOTES_COMPANION_NAME' => 'Ask Athena']);
        [$admin] = $this->login('admin', 'admin-pass-123');
        $html = (string)$admin->get('/admin/companion.php')->getBody();
        $this->assertStringContainsString('<title>Ask Athena · Notes</title>', $html);
        $this->assertStringContainsString('aria-label="Ask Athena"', (string)$admin->get('/admin/settings.php')->getBody());
        // Without a poll key and without an agent key, the poll path stays closed.
        $this->assertSame(401, $this->call($this->client(), 'GET', 'poll', $this->poller())[0]);
    }
}
