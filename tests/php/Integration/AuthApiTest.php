<?php
declare(strict_types=1);

namespace SanctumNotes\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PDO;
use SanctumNotes\Tests\TestCase;
use Symfony\Component\Process\Process;

final class AuthApiTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $dbPath = '';
    private string $adminPw = 'admin-pass-123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dbPath = $this->tmpDir . '/api.db';
        [$code] = $this->runCli(
            ['--username=admin', '--email=admin@example.com', '--password=' . $this->adminPw],
            ['NOTES_DB_PATH' => $this->dbPath]
        );
        $this->assertSame(0, $code);
        $port = random_int(40001, 60000);
        $this->base = "http://127.0.0.1:$port";
        $this->server = new Process(
            [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', __DIR__ . '/../../../public'],
            null,
            ['NOTES_DB_PATH' => $this->dbPath]
        );
        $this->server->start();
        $probe = new Client(['base_uri' => $this->base, 'http_errors' => false, 'timeout' => 5]);
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            try {
                $probe->get('/api/health.php');
                return;
            } catch (\Throwable) {
                usleep(100000);
            }
        }
        $this->fail('server did not start');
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

    private function j($res): array
    {
        $d = json_decode((string)$res->getBody(), true);
        $this->assertIsArray($d, 'non-JSON body');
        return $d;
    }

    private function code($res): string
    {
        return $this->j($res)['error_object']['code'] ?? '';
    }

    /** @return array{0:Client,1:string} */
    private function login(string $user = 'admin', ?string $pw = null): array
    {
        $c = $this->client(new CookieJar());
        $res = $c->post('/api/session-login.php', ['json' => ['username' => $user, 'password' => $pw ?? $this->adminPw]]);
        $this->assertSame(200, $res->getStatusCode(), (string)$res->getBody());
        return [$c, $this->j($res)['data']['csrf_token']];
    }

    private function adminKey(): string
    {
        [$c, $csrf] = $this->login();
        $res = $c->post('/api/create-api-key.php', ['json' => ['name' => 'admin-key'], 'headers' => ['X-CSRF-Token' => $csrf]]);
        $this->assertSame(201, $res->getStatusCode());
        return $this->j($res)['data']['api_key']['api_key'];
    }

    private function k(string $key): array
    {
        return ['headers' => ['X-API-Key' => $key]];
    }

    private function mkUser(string $key, array $data): array
    {
        $res = $this->client()->post('/api/create-user.php', ['json' => $data] + $this->k($key));
        $this->assertSame(201, $res->getStatusCode(), (string)$res->getBody());
        return $this->j($res)['data']['user'];
    }

    private function assertNoLeak(string $body): void
    {
        $this->assertStringNotContainsString('password_hash', $body);
        $this->assertStringNotContainsString('key_hash', $body);
        $this->assertStringNotContainsString('$2y$', $body);
        $this->assertStringNotContainsString('$argon', $body);
    }

    private function db(): PDO
    {
        $db = new PDO('sqlite:' . $this->dbPath);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        return $db;
    }

    public function testSessionLoginMeLogoutFlow(): void
    {
        $c = $this->client(new CookieJar());
        $res = $c->get('/api/session-me.php');
        $this->assertSame(401, $res->getStatusCode());
        $this->assertSame('auth.required', $this->code($res));

        $res = $c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => $this->adminPw]]);
        $this->assertSame(200, $res->getStatusCode());
        $cookie = $res->getHeaderLine('Set-Cookie');
        $this->assertStringContainsString('sanctum_notes_session=', $cookie);
        $this->assertStringContainsString('HttpOnly', $cookie);
        $this->assertStringContainsString('SameSite=Lax', $cookie);
        $this->assertSame('no-store', $res->getHeaderLine('Cache-Control'));
        $body = $this->j($res);
        $this->assertSame('admin', $body['data']['user']['username']);
        $this->assertSame('admin', $body['user']['role']);
        $this->assertSame(64, strlen($body['data']['csrf_token']));
        $this->assertNoLeak((string)$res->getBody());

        $me = $c->get('/api/session-me.php');
        $this->assertSame(200, $me->getStatusCode());
        $this->assertSame($body['data']['csrf_token'], $this->j($me)['data']['csrf_token']);
        $this->assertSame('admin@example.com', $this->j($me)['user']['email']);

        $this->assertSame(403, $c->post('/api/session-logout.php')->getStatusCode());
        $out = $c->post('/api/session-logout.php', ['headers' => ['X-CSRF-Token' => $body['data']['csrf_token']]]);
        $this->assertSame(200, $out->getStatusCode());
        $this->assertSame(401, $c->get('/api/session-me.php')->getStatusCode());
        $this->assertSame(401, $c->post('/api/session-logout.php')->getStatusCode());
    }

    public function testLoginFailuresMethodsAndEmailLogin(): void
    {
        $c = $this->client();
        $res = $c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => 'nope']]);
        $this->assertSame(401, $res->getStatusCode());
        $this->assertSame('auth.invalid_credentials', $this->code($res));
        $this->assertSame('auth.invalid_credentials', $this->code($c->post('/api/session-login.php', ['json' => ['username' => 'ghost', 'password' => 'whatever1']])));
        $this->assertSame('validation.missing_fields', $this->code($c->post('/api/session-login.php', ['json' => ['username' => 'admin']])));
        $this->assertSame('request.invalid_json', $this->code($c->post('/api/session-login.php', ['body' => '{bad', 'headers' => ['Content-Type' => 'application/json']])));
        $this->assertSame(405, $c->get('/api/session-login.php')->getStatusCode());
        $this->assertSame(405, $c->post('/api/session-me.php')->getStatusCode());

        $form = $c->post('/api/session-login.php', ['form_params' => ['email' => 'ADMIN@example.com', 'password' => $this->adminPw]]);
        $this->assertSame(200, $form->getStatusCode());

        $actions = array_column($this->db()->query('SELECT action FROM audit_logs ORDER BY id')->fetchAll(), 'action');
        $this->assertContains('auth.login_failed', $actions);
        $this->assertContains('auth.login', $actions);
    }

    public function testAgentAccountsCannotUseSessionLogin(): void
    {
        $key = $this->adminKey();
        $this->mkUser($key, ['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent', 'password' => 'bot-password-1']);
        $res = $this->client()->post('/api/session-login.php', ['json' => ['username' => 'bot', 'password' => 'bot-password-1']]);
        $this->assertSame(401, $res->getStatusCode());
    }

    public function testApiKeyAuthBearerAndQueryRejection(): void
    {
        $key = $this->adminKey();
        $c = $this->client();
        $this->assertSame(200, $c->get('/api/list-users.php', $this->k($key))->getStatusCode());
        $this->assertSame(200, $c->get('/api/list-users.php', ['headers' => ['Authorization' => "Bearer $key"]])->getStatusCode());
        $res = $c->get('/api/list-users.php?api_key=' . $key);
        $this->assertSame(400, $res->getStatusCode());
        $this->assertSame('auth.query_key_rejected', $this->code($res));
        $res = $c->get('/api/list-users.php', $this->k('nts_' . str_repeat('a', 48)));
        $this->assertSame(401, $res->getStatusCode());
        $this->assertSame('auth.invalid_api_key', $this->code($res));
        $this->assertSame(401, $c->get('/api/list-users.php')->getStatusCode());
    }

    public function testSessionMutationsRequireCsrf(): void
    {
        [$c, $csrf] = $this->login();
        $payload = ['json' => ['username' => 'carol', 'email' => 'carol@example.com', 'password' => 'carol-pass-1']];
        $res = $c->post('/api/create-user.php', $payload);
        $this->assertSame(403, $res->getStatusCode());
        $this->assertSame('auth.csrf_invalid', $this->code($res));
        $this->assertSame(403, $c->post('/api/create-user.php', $payload + ['headers' => ['X-CSRF-Token' => 'wrong']])->getStatusCode());
        $this->assertSame(201, $c->post('/api/create-user.php', $payload + ['headers' => ['X-CSRF-Token' => $csrf]])->getStatusCode());
        // GET via session needs no CSRF
        $this->assertSame(200, $c->get('/api/list-users.php')->getStatusCode());
    }

    public function testUserAdminCrudAndAgentPolicySeed(): void
    {
        $key = $this->adminKey();
        $c = $this->client();

        $bob = $this->mkUser($key, ['username' => 'bob', 'email' => 'bob@example.com', 'password' => 'bob-pass-123', 'display_name' => 'Bob', 'skin_slug' => 'hey']);
        $this->assertSame('member', $bob['role']);
        $this->assertSame('hey', $bob['skin_slug']);
        $bot = $this->mkUser($key, ['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent']);
        $this->assertSame('agent', $bot['account_type']);

        $pol = $this->db()->query('SELECT * FROM agent_policies')->fetchAll();
        $this->assertCount(1, $pol);
        $this->assertSame($bot['id'], (int)$pol[0]['agent_user_id']);
        $this->assertSame('inbox_capture', $pol[0]['level']);
        $this->assertNull($pol[0]['notebook_id']);

        $this->assertSame('user.exists', $this->code($c->post('/api/create-user.php', ['json' => ['username' => 'BOB', 'email' => 'x@example.com', 'password' => 'bob-pass-123']] + $this->k($key))));
        $this->assertSame('validation.invalid', $this->code($c->post('/api/create-user.php', ['json' => ['username' => 'x', 'email' => 'bad']] + $this->k($key))));

        $list = $this->j($c->get('/api/list-users.php', $this->k($key)));
        $this->assertSame(3, $list['meta']['count']);
        $this->assertNoLeak(json_encode($list));
        $this->assertSame(1, $this->j($c->get('/api/list-users.php?account_type=agent', $this->k($key)))['meta']['count']);
        $this->assertSame('validation.invalid_account_type', $this->code($c->get('/api/list-users.php?account_type=zzz', $this->k($key))));

        // non-admin and agent keys are forbidden from admin endpoints
        $bobKey = $this->j($c->post('/api/create-api-key.php', ['json' => ['name' => 'bob', 'user_id' => $bob['id']]] + $this->k($key)))['data']['api_key']['api_key'];
        $this->assertSame(403, $c->get('/api/list-users.php', $this->k($bobKey))->getStatusCode());
        $this->assertSame(403, $c->post('/api/create-user.php', ['json' => ['username' => 'zed']] + $this->k($bobKey))->getStatusCode());
        $this->assertSame(403, $c->get('/api/list-audit-logs.php', $this->k($bobKey))->getStatusCode());

        // admin updates
        $res = $c->post('/api/update-user.php', ['json' => ['user_id' => $bob['id'], 'role' => 'admin', 'must_change_password' => true, 'status' => 'active', 'display_name' => 'Robert']] + $this->k($key));
        $this->assertSame(200, $res->getStatusCode());
        $u = $this->j($res)['data']['user'];
        $this->assertSame('admin', $u['role']);
        $this->assertTrue($u['must_change_password']);
        $this->assertSame('validation.no_changes', $this->code($c->post('/api/update-user.php', ['json' => ['user_id' => $bob['id']]] + $this->k($key))));
        $this->assertSame('validation.invalid', $this->code($c->post('/api/update-user.php', ['json' => ['user_id' => $bob['id'], 'timezone' => 'Mars/X']] + $this->k($key))));
        $this->assertSame('user.exists', $this->code($c->post('/api/update-user.php', ['json' => ['user_id' => $bob['id'], 'email' => 'admin@example.com']] + $this->k($key))));
        $this->assertSame('user.not_found', $this->code($c->post('/api/update-user.php', ['json' => ['user_id' => 9999, 'timezone' => 'UTC']] + $this->k($key))));

        // self lock-out guard (admin key belongs to admin id 1)
        $this->assertSame('validation.self_lockout', $this->code($c->post('/api/update-user.php', ['json' => ['role' => 'member']] + $this->k($key))));
        $this->assertSame('validation.self_lockout', $this->code($c->post('/api/update-user.php', ['json' => ['status' => 'disabled']] + $this->k($key))));

        // disabled user can no longer log in, and is hidden from the default list
        $this->assertSame(200, $c->post('/api/update-user.php', ['json' => ['user_id' => $bob['id'], 'status' => 'disabled']] + $this->k($key))->getStatusCode());
        $this->assertSame(401, $c->post('/api/session-login.php', ['json' => ['username' => 'bob', 'password' => 'bob-pass-123']])->getStatusCode());
        $this->assertSame(401, $c->get('/api/list-users.php', $this->k($bobKey))->getStatusCode());
        $this->assertSame(2, $this->j($c->get('/api/list-users.php', $this->k($key)))['meta']['count']);
        $this->assertSame(3, $this->j($c->get('/api/list-users.php?include_disabled=1', $this->k($key)))['meta']['count']);
    }

    public function testMembersCanOnlyUpdateOwnPreferences(): void
    {
        $key = $this->adminKey();
        $c = $this->client();
        $carol = $this->mkUser($key, ['username' => 'carol', 'email' => 'carol@example.com', 'password' => 'carol-pass-1']);
        $this->mkUser($key, ['username' => 'dave', 'email' => 'dave@example.com', 'password' => 'dave-pass-12']);
        [$cc, $csrf] = $this->login('carol', 'carol-pass-1');
        $h = ['headers' => ['X-CSRF-Token' => $csrf]];

        $res = $cc->post('/api/update-user.php', ['json' => ['skin_slug' => 'dark', 'timezone' => 'America/Chicago', 'display_name' => 'Carol C']] + $h);
        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('dark', $this->j($res)['data']['user']['skin_slug']);
        foreach (['role' => 'admin', 'email' => 'e@example.com', 'password' => 'newpassword1', 'status' => 'disabled', 'must_change_password' => true] as $f => $v) {
            $r = $cc->post('/api/update-user.php', ['json' => [$f => $v]] + $h);
            $this->assertSame(403, $r->getStatusCode(), $f);
        }
        $this->assertSame(403, $cc->post('/api/update-user.php', ['json' => ['user_id' => $carol['id'] + 1, 'skin_slug' => 'x']] + $h)->getStatusCode());
        $this->assertSame(403, $cc->get('/api/list-users.php')->getStatusCode());
    }

    public function testApiKeysCreateListRevokeAndCompanionIsolation(): void
    {
        $key = $this->adminKey();
        $c = $this->client();
        $bob = $this->mkUser($key, ['username' => 'bob', 'email' => 'bob@example.com', 'password' => 'bob-pass-123']);
        $bot = $this->mkUser($key, ['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent']);

        $res = $c->post('/api/create-api-key.php', ['json' => ['name' => 'ci', 'scopes' => ['notes:read']]] + $this->k($key));
        $this->assertSame(201, $res->getStatusCode());
        $created = $this->j($res)['data']['api_key'];
        $this->assertMatchesRegularExpression('/^nts_[0-9a-f]{48}$/', $created['api_key']);
        $this->assertSame('standard', $created['key_kind']);
        $this->assertSame(['notes:read'], $created['scopes']);

        foreach ([['name' => ''], ['name' => str_repeat('x', 101)], ['name' => 'n', 'scopes' => 'bad']] as $bad) {
            $this->assertSame(400, $c->post('/api/create-api-key.php', ['json' => $bad] + $this->k($key))->getStatusCode());
        }
        $this->assertSame('user.not_found', $this->code($c->post('/api/create-api-key.php', ['json' => ['name' => 'n', 'user_id' => 999]] + $this->k($key))));
        // agents get keys only when an admin mints them for them
        $this->assertSame(201, $c->post('/api/create-api-key.php', ['json' => ['name' => 'bot-key', 'user_id' => $bot['id']]] + $this->k($key))->getStatusCode());

        // hidden companion key (inserted server-side) never appears in the API
        $db = $this->db();
        $db->prepare("INSERT INTO api_keys (user_id, name, key_prefix, key_hash, key_kind, created_at) VALUES (1, 'Ask Archivist bridge', 'nts_deadbeef', :h, 'companion_bridge', '2026-01-01T00:00:00Z')")
            ->execute([':h' => hash('sha256', 'companion-secret')]);
        $companionId = (int)$db->lastInsertId();
        $mine = $this->j($c->get('/api/list-api-keys.php', $this->k($key)));
        $this->assertSame(['admin-key', 'ci'], array_column($mine['data']['api_keys'], 'name'));
        $all = $this->j($c->get('/api/list-api-keys.php?all=1', $this->k($key)));
        $this->assertSame(['admin-key', 'ci', 'bot-key'], array_column($all['data']['api_keys'], 'name'));
        $this->assertStringNotContainsString('companion_bridge', json_encode($all));
        $this->assertNoLeak(json_encode($all));
        $byUser = $this->j($c->get('/api/list-api-keys.php?user_id=' . $bot['id'], $this->k($key)));
        $this->assertSame(['bot-key'], array_column($byUser['data']['api_keys'], 'name'));
        $this->assertSame('api_key.not_found', $this->code($c->post('/api/revoke-api-key.php', ['json' => ['key_id' => $companionId]] + $this->k($key))));

        // non-admin cannot see others' keys, mint for others, or revoke others'
        $bobKey = $this->j($c->post('/api/create-api-key.php', ['json' => ['name' => 'bobk', 'user_id' => $bob['id']]] + $this->k($key)))['data']['api_key']['api_key'];
        $this->assertSame(403, $c->get('/api/list-api-keys.php?user_id=1', $this->k($bobKey))->getStatusCode());
        $this->assertSame(1, $this->j($c->get('/api/list-api-keys.php?all=1', $this->k($bobKey)))['meta']['count']);
        $this->assertSame(403, $c->post('/api/create-api-key.php', ['json' => ['name' => 'x', 'user_id' => 1]] + $this->k($bobKey))->getStatusCode());
        $this->assertSame(403, $c->post('/api/revoke-api-key.php', ['json' => ['key_id' => $created['id']]] + $this->k($bobKey))->getStatusCode());
        $this->assertSame(201, $c->post('/api/create-api-key.php', ['json' => ['name' => 'self']] + $this->k($bobKey))->getStatusCode());

        // agents cannot self-mint keys
        $botApiKey = $this->j($c->post('/api/create-api-key.php', ['json' => ['name' => 'b2', 'user_id' => $bot['id']]] + $this->k($key)))['data']['api_key']['api_key'];
        $this->assertSame('auth.human_required', $this->code($c->post('/api/create-api-key.php', ['json' => ['name' => 'mine']] + $this->k($botApiKey))));

        // revoke
        $this->assertSame('api_key.not_found', $this->code($c->post('/api/revoke-api-key.php', ['json' => []] + $this->k($key))));
        $res = $c->post('/api/revoke-api-key.php', ['json' => ['key_id' => $created['id']]] + $this->k($key));
        $this->assertSame(200, $res->getStatusCode());
        $this->assertTrue($this->j($res)['data']['revoked']);
        $this->assertSame('api_key.already_revoked', $this->code($c->post('/api/revoke-api-key.php', ['json' => ['id' => $created['id']]] + $this->k($key))));
        $this->assertSame(401, $c->get('/api/list-users.php', $this->k($created['api_key']))->getStatusCode());
    }

    public function testAuditLogsEndpoint(): void
    {
        $key = $this->adminKey();
        $c = $this->client();
        $this->mkUser($key, ['username' => 'bob', 'email' => 'bob@example.com', 'password' => 'bob-pass-123']);
        $c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => 'bad-password']]);

        $all = $this->j($c->get('/api/list-audit-logs.php', $this->k($key)));
        $actions = array_column($all['data']['audit_logs'], 'action');
        foreach (['auth.login', 'api_key.create', 'user.create', 'auth.login_failed'] as $a) {
            $this->assertContains($a, $actions);
        }
        $this->assertDoesNotMatchRegularExpression('/nts_[0-9a-f]{48}/', json_encode($all), 'never log plaintext keys');
        $this->assertStringNotContainsString('bob-pass-123', json_encode($all));
        $one = $this->j($c->get('/api/list-audit-logs.php?action=user.create&entity_type=user&limit=5&offset=0', $this->k($key)));
        $this->assertSame(1, $one['meta']['count']);
        $this->assertSame('bob', $one['data']['audit_logs'][0]['details']['username']);
        $this->assertSame(1, $this->j($c->get('/api/list-audit-logs.php?actor_user_id=1&action=user.create&entity_id=' . $one['data']['audit_logs'][0]['entity_id'], $this->k($key)))['meta']['count']);
        $this->assertSame(1, $this->j($c->get('/api/list-audit-logs.php?limit=1', $this->k($key)))['meta']['count']);
        $this->assertSame(401, $c->get('/api/list-audit-logs.php')->getStatusCode());
        $this->assertSame(405, $c->post('/api/list-audit-logs.php', $this->k($key))->getStatusCode());
    }

    public function testServerErrorsDoNotLeakInternals(): void
    {
        $this->adminKey();
        // Migrations recreate dropped tables on connect, so force a failure with a trigger instead.
        $this->db()->exec("CREATE TRIGGER no_audit BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT, 'secret internal detail'); END");
        $res = $this->client()->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => 'bad-password']]);
        $this->assertSame(500, $res->getStatusCode());
        $this->assertSame('server.error', $this->code($res));
        $this->assertStringNotContainsString('secret internal detail', (string)$res->getBody());
    }
}
