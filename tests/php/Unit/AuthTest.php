<?php
declare(strict_types=1);

namespace SanctumNotes\Tests\Unit;

use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use SanctumNotes\Tests\TestCase;

final class AuthTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__notes_test_mode'] = true;
        $_SESSION = [];
        $_SERVER = ['REQUEST_METHOD' => 'GET'];
        $_GET = [];
        $_POST = [];
        unset($GLOBALS['__notes_raw_body']);
        require_once __DIR__ . '/../../../public/includes/api_auth.php';
        $this->db = $this->memDb();
        $GLOBALS['__notes_db'] = $this->db;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__notes_test_mode'], $GLOBALS['__notes_raw_body']);
        $_SESSION = [];
        $_SERVER = [];
        $_GET = [];
        $_POST = [];
        parent::tearDown();
    }

    private function human(string $name = 'alice', array $extra = []): array
    {
        return notesCreateUser(array_merge([
            'username' => $name, 'email' => "$name@example.com", 'password' => 'password-123',
        ], $extra), $this->db);
    }

    /** @return \NotesApiResponse */
    private function capture(callable $fn): \NotesApiResponse
    {
        try {
            $fn();
        } catch (\NotesApiResponse $r) {
            return $r;
        }
        $this->fail('expected an API response');
    }

    // ------------------------------------------------------------ users

    public function testCreateHumanUserDefaultsAndNoSecrets(): void
    {
        $u = $this->human('alice', ['skin_slug' => 'hey', 'display_name' => 'Alice A']);
        $this->assertSame('member', $u['role']);
        $this->assertSame('human', $u['account_type']);
        $this->assertSame('active', $u['status']);
        $this->assertTrue($u['is_active']);
        $this->assertFalse($u['must_change_password']);
        $this->assertSame('hey', $u['skin_slug']);
        $this->assertSame('Alice A', $u['display_name']);
        $this->assertArrayNotHasKey('password_hash', $u);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM agent_policies')->fetchColumn());
        $this->assertSame('bob', $this->human('bob')['display_name'], 'display_name defaults to username');
    }

    public function testCreateAgentSeedsDefaultInboxCapturePolicy(): void
    {
        $a = notesCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent'], $this->db);
        $this->assertSame('agent', $a['account_type']);
        $rows = $this->db->query('SELECT * FROM agent_policies')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
        $this->assertSame($a['id'], (int)$rows[0]['agent_user_id']);
        $this->assertNull($rows[0]['notebook_id']);
        $this->assertSame('inbox_capture', $rows[0]['level']);
        // INSERT OR IGNORE: re-running the seed statement is a no-op.
        $this->db->prepare("INSERT OR IGNORE INTO agent_policies (agent_user_id, notebook_id, level, created_at, updated_at) VALUES (:i, NULL, 'full_manage', 'x', 'x')")
            ->execute([':i' => $a['id']]);
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM agent_policies')->fetchColumn());
        // Agents cannot log in with a session.
        $this->assertNull(notesLogin('bot', 'anything-at-all', $this->db));
    }

    #[DataProvider('invalidCreates')]
    public function testCreateValidation(array $data, string $needle): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($needle);
        notesCreateUser(array_merge(['username' => 'ok-user', 'email' => 'ok@example.com', 'password' => 'password-123'], $data), $this->db);
    }

    public static function invalidCreates(): array
    {
        return [
            'username' => [['username' => 'a'], 'username'],
            'email' => [['email' => 'nope'], 'email'],
            'role' => [['role' => 'root'], 'role'],
            'type' => [['account_type' => 'robot'], 'account_type'],
            'agent admin' => [['account_type' => 'agent', 'role' => 'admin'], 'Agent accounts'],
            'tz' => [['timezone' => 'Mars/Base'], 'timezone'],
            'skin' => [['skin_slug' => 'Bad Skin!'], 'skin_slug'],
            'short pw' => [['password' => 'short'], 'Password'],
            'missing pw' => [['password' => ''], 'Password'],
        ];
    }

    public function testDuplicateUsernameOrEmailRejectedCaseInsensitively(): void
    {
        $this->human('alice');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('already exists');
        notesCreateUser(['username' => 'ALICE', 'email' => 'other@example.com', 'password' => 'password-123'], $this->db);
    }

    public function testCreateUserRollsBackOnFailureAndHonoursOuterTransaction(): void
    {
        $this->db->exec("CREATE TRIGGER boom BEFORE INSERT ON agent_policies BEGIN SELECT RAISE(ABORT, 'boom'); END");
        try {
            notesCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent'], $this->db);
            $this->fail('expected failure');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('boom', $e->getMessage());
        }
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM users')->fetchColumn());

        // Inside a caller's transaction we neither begin, commit nor roll back.
        $this->db->beginTransaction();
        try {
            notesCreateUser(['username' => 'bot2', 'email' => 'bot2@example.com', 'account_type' => 'agent'], $this->db);
            $this->fail('expected failure');
        } catch (\Throwable) {
        }
        $this->assertTrue($this->db->inTransaction());
        $this->db->rollBack();
        $this->db->exec('DROP TRIGGER boom');
        $this->db->beginTransaction();
        $u = $this->human('inner');
        $this->db->commit();
        $this->assertSame('inner', $u['username']);
    }

    public function testGetListAndFilterUsers(): void
    {
        $a = $this->human('alice');
        $b = notesCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent'], $this->db);
        $this->assertNull(notesGetUserById(999, $this->db));
        $this->assertSame('alice', notesGetUserById($a['id'], $this->db)['username']);
        $this->assertCount(2, notesListUsers([], $this->db));
        $this->assertSame([$b['id']], array_column(notesListUsers(['account_type' => 'agent'], $this->db), 'id'));
        notesUpdateUser($b['id'], ['status' => 'disabled'], $this->db);
        $this->assertCount(1, notesListUsers([], $this->db));
        $this->assertCount(2, notesListUsers(['include_disabled' => true], $this->db));
    }

    public function testUpdateUserFields(): void
    {
        $u = $this->human('alice');
        $this->human('bob');
        $this->assertNull(notesUpdateUser(999, ['role' => 'admin'], $this->db));
        $same = notesUpdateUser($u['id'], [], $this->db);
        $this->assertSame($u['updated_at'], $same['updated_at']);

        $n = notesUpdateUser($u['id'], [
            'email' => 'new@example.com', 'display_name' => 'New Name', 'password' => 'another-pass-1',
            'role' => 'admin', 'timezone' => 'America/Chicago', 'skin_slug' => 'dark',
            'status' => 'disabled', 'must_change_password' => true,
        ], $this->db);
        $this->assertSame('new@example.com', $n['email']);
        $this->assertSame('New Name', $n['display_name']);
        $this->assertSame('admin', $n['role']);
        $this->assertSame('America/Chicago', $n['timezone']);
        $this->assertSame('dark', $n['skin_slug']);
        $this->assertFalse($n['is_active']);
        $this->assertTrue($n['must_change_password']);
        $this->assertNull(notesLogin('alice', 'another-pass-1', $this->db), 'disabled users cannot log in');

        $n = notesUpdateUser($u['id'], ['skin_slug' => null, 'status' => 'active', 'must_change_password' => 'false'], $this->db);
        $this->assertNull($n['skin_slug']);
        $this->assertFalse($n['must_change_password']);
        $this->assertSame('alice', notesLogin('new@example.com', 'another-pass-1', $this->db)['username']);
    }

    #[DataProvider('invalidUpdates')]
    public function testUpdateValidation(array $fields): void
    {
        $u = $this->human('alice');
        $this->human('bob');
        $this->expectException(InvalidArgumentException::class);
        notesUpdateUser($u['id'], $fields, $this->db);
    }

    public static function invalidUpdates(): array
    {
        return [
            'email' => [['email' => 'bad']],
            'dup email' => [['email' => 'bob@example.com']],
            'display' => [['display_name' => '  ']],
            'pw' => [['password' => 'short']],
            'role' => [['role' => 'king']],
            'tz' => [['timezone' => 'Nope/Nope']],
            'tz type' => [['timezone' => 5]],
            'skin' => [['skin_slug' => 'BAD SLUG']],
            'skin type' => [['skin_slug' => 5]],
            'status' => [['status' => 'gone']],
        ];
    }

    public function testAgentCannotBePromotedToAdmin(): void
    {
        $b = notesCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent'], $this->db);
        $this->expectException(InvalidArgumentException::class);
        notesUpdateUser($b['id'], ['role' => 'admin'], $this->db);
    }

    // ------------------------------------------------- password/session

    public function testVerifyPasswordAndLoginLogout(): void
    {
        $this->human('alice');
        $this->assertNull(notesVerifyPassword('nobody', 'password-123', $this->db));
        $this->assertNull(notesVerifyPassword('alice', 'wrong-password', $this->db));
        $this->assertSame('alice', notesVerifyPassword('ALICE@example.com', 'password-123', $this->db)['username']);

        $this->assertNull(notesCurrentUser($this->db));
        $this->assertNull(notesLogin('alice', 'bad', $this->db));
        $token = notesCsrfToken();
        $user = notesLogin('alice', 'password-123', $this->db);
        $this->assertSame('alice', $user['username']);
        $this->assertNotSame($token, notesCsrfToken(), 'csrf token rotates on login');
        $this->assertSame('alice', notesCurrentUser($this->db)['username']);

        notesLogout();
        $this->assertNull(notesCurrentUser($this->db));
        $this->assertSame([], $_SESSION);
    }

    public function testCurrentUserDropsStaleSessions(): void
    {
        $u = $this->human('alice');
        $_SESSION['notes_user_id'] = 4242;
        $this->assertNull(notesCurrentUser($this->db));
        $this->assertArrayNotHasKey('notes_user_id', $_SESSION);

        notesLogin('alice', 'password-123', $this->db);
        notesUpdateUser($u['id'], ['status' => 'disabled'], $this->db);
        $this->assertNull(notesCurrentUser($this->db));
        $_SESSION['notes_user_id'] = (string)$u['id'];
        $this->assertNull(notesCurrentUser($this->db));
    }

    public function testRequireSession(): void
    {
        $r = $this->capture(fn () => notesRequireSession($this->db));
        $this->assertSame(401, $r->status);
        $this->assertSame('auth.required', $r->body['error_object']['code']);
        $this->human('alice');
        notesLogin('alice', 'password-123', $this->db);
        $this->assertSame('alice', notesRequireSession($this->db)['username']);
    }

    public function testHttpsDetection(): void
    {
        $_SERVER = [];
        $this->assertFalse(notesIsHttps());
        $_SERVER['HTTPS'] = 'off';
        $this->assertFalse(notesIsHttps());
        $_SERVER['HTTPS'] = 'on';
        $this->assertTrue(notesIsHttps());
        $_SERVER = ['HTTP_X_FORWARDED_PROTO' => 'HTTPS'];
        $this->assertTrue(notesIsHttps());
    }

    // ---------------------------------------------------------- API keys

    public function testApiKeyLifecycle(): void
    {
        $u = $this->human('alice');
        $k = notesCreateApiKey($u['id'], ' ci ', ['read', 'read', 'write'], 'standard', $this->db);
        $this->assertMatchesRegularExpression('/^nts_[0-9a-f]{48}$/', $k['api_key']);
        $this->assertSame(['read', 'write'], $k['scopes']);
        $this->assertSame('ci', $k['name']);
        $this->assertSame(substr($k['api_key'], 0, 12), $k['key_prefix']);

        $stored = $this->db->query('SELECT key_hash FROM api_keys')->fetchColumn();
        $this->assertSame(hash('sha256', $k['api_key']), $stored);
        $this->assertStringNotContainsString($k['api_key'], json_encode(notesListApiKeys(null, true, $this->db)));

        $res = notesResolveApiKey($k['api_key'], $this->db);
        $this->assertSame($u['id'], $res['id']);
        $this->assertSame($k['id'], $res['api_key_id']);
        $this->assertSame('standard', $res['api_key_kind']);
        $this->assertSame(['read', 'write'], $res['api_key_scopes']);
        $this->assertNotNull(notesListApiKeys($u['id'], false, $this->db)[0]['last_used_at']);

        $this->assertNull(notesResolveApiKey('garbage', $this->db));
        $this->assertNull(notesResolveApiKey('nts_' . str_repeat('0', 48), $this->db));

        $this->assertFalse(notesRevokeApiKey(9999, $u['id'], $this->db));
        $this->assertTrue(notesRevokeApiKey($k['id'], $u['id'], $this->db));
        $this->assertFalse(notesRevokeApiKey($k['id'], $u['id'], $this->db));
        $this->assertNull(notesResolveApiKey($k['api_key'], $this->db));
        $this->assertNotNull(notesListApiKeys($u['id'], false, $this->db)[0]['revoked_at']);
    }

    public function testApiKeyValidationAndOwnerDisabled(): void
    {
        $u = $this->human('alice');
        foreach ([
            fn () => notesCreateApiKey($u['id'], 'x', [], 'weird', $this->db),
            fn () => notesCreateApiKey(999, 'x', [], 'standard', $this->db),
            fn () => notesCreateApiKey($u['id'], '  ', [], 'standard', $this->db),
        ] as $fn) {
            try {
                $fn();
                $this->fail('expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $k = notesCreateApiKey($u['id'], 'x', [], 'standard', $this->db);
        notesUpdateUser($u['id'], ['status' => 'disabled'], $this->db);
        $this->assertNull(notesResolveApiKey($k['api_key'], $this->db));
        $this->db->exec('UPDATE api_keys SET scopes_json = "oops"');
        notesUpdateUser($u['id'], ['status' => 'active'], $this->db);
        $this->assertSame([], notesResolveApiKey($k['api_key'], $this->db)['api_key_scopes']);
        $this->assertSame([], notesListApiKeys($u['id'], false, $this->db)[0]['scopes']);
    }

    public function testRevokePermissions(): void
    {
        $admin = $this->human('admin1', ['role' => 'admin']);
        $alice = $this->human('alice');
        $bob = $this->human('bob');
        $bot = notesCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent'], $this->db);
        $k = notesCreateApiKey($alice['id'], 'a', [], 'standard', $this->db);

        $this->assertFalse(notesRevokeApiKey($k['id'], $bob['id'], $this->db), 'non-owner member');
        $this->assertFalse(notesRevokeApiKey($k['id'], 9999, $this->db), 'unknown actor');
        $this->assertFalse(notesRevokeApiKey($k['id'], $bot['id'], $this->db), 'agent actor');
        $this->assertTrue(notesRevokeApiKey($k['id'], $admin['id'], $this->db), 'admin');

        $k2 = notesCreateApiKey($alice['id'], 'b', [], 'standard', $this->db);
        notesUpdateUser($admin['id'], ['status' => 'disabled'], $this->db);
        $this->assertFalse(notesRevokeApiKey($k2['id'], $admin['id'], $this->db), 'disabled admin');
    }

    public function testCompanionKeyIsHiddenAndEnsureIsIdempotent(): void
    {
        $u = $this->human('alice');
        $std = notesCreateApiKey($u['id'], 'std', [], 'standard', $this->db);
        $first = notesEnsureHiddenCompanionKey($u['id'], $this->db);
        $this->assertSame('companion_bridge', $first['key_kind']);
        $this->assertArrayHasKey('api_key', $first);
        $this->assertStringContainsString(NOTES_COMPANION_NAME, $first['name']);

        $again = notesEnsureHiddenCompanionKey($u['id'], $this->db);
        $this->assertSame($first['id'], $again['id']);
        $this->assertArrayNotHasKey('api_key', $again);

        $visible = notesListApiKeys($u['id'], false, $this->db);
        $this->assertSame([$std['id']], array_column($visible, 'id'));
        $all = notesListApiKeys($u['id'], true, $this->db);
        $this->assertCount(2, $all);
        $this->assertSame('companion_bridge', notesResolveApiKey($first['api_key'], $this->db)['api_key_kind']);

        // A revoked companion key is replaced.
        $this->db->prepare('UPDATE api_keys SET revoked_at = :t WHERE id = :id')->execute([':t' => 'x', ':id' => $first['id']]);
        $this->assertNotSame($first['id'], notesEnsureHiddenCompanionKey($u['id'], $this->db)['id']);
        // Other keys on the same user don't count.
        $this->assertSame($std['id'], notesListApiKeys($u['id'], false, $this->db)[0]['id']);
    }

    // -------------------------------------------------------------- CSRF

    public function testCsrfTokenAndVerify(): void
    {
        $t = notesCsrfToken();
        $this->assertSame(64, strlen($t));
        $this->assertSame($t, notesCsrfToken());
        $this->assertTrue(notesVerifyCsrf($t));
        $this->assertFalse(notesVerifyCsrf(null));
        $this->assertFalse(notesVerifyCsrf(''));
        $this->assertFalse(notesVerifyCsrf('nope'));
        $_SESSION['notes_csrf'] = '';
        $this->assertNotSame('', notesCsrfToken());
    }

    public function testRequireCsrfSources(): void
    {
        $t = notesCsrfToken();
        $r = $this->capture('notesRequireCsrf');
        $this->assertSame(403, $r->status);
        $this->assertSame('auth.csrf_invalid', $r->body['error_object']['code']);

        $_SERVER['HTTP_X_CSRF_TOKEN'] = 'wrong';
        $this->assertSame(403, $this->capture('notesRequireCsrf')->status);
        $_SERVER['HTTP_X_CSRF_TOKEN'] = " $t ";
        notesRequireCsrf();
        unset($_SERVER['HTTP_X_CSRF_TOKEN']);
        $_POST['csrf_token'] = $t;
        notesRequireCsrf();
        $_POST['csrf_token'] = ['array'];
        $this->assertSame(403, $this->capture('notesRequireCsrf')->status);
    }

    // ------------------------------------------------------------- audit

    public function testAuditLogRecordAndList(): void
    {
        $u = $this->human('alice');
        $_SERVER['REMOTE_ADDR'] = '10.0.0.9';
        $id = notesAuditLog($u['id'], 'x.one', 'thing', 5, ['k' => 'v'], null, $this->db);
        notesAuditLog(null, 'x.two', 'other', null, [], '1.2.3.4', $this->db);
        notesAuditLog($u['id'], 'x.three', 'thing', 6, [], null, $this->db);
        $this->assertGreaterThan(0, $id);

        $all = notesListAuditLogs([], $this->db);
        $this->assertSame(['x.three', 'x.two', 'x.one'], array_column($all, 'action'));
        $this->assertSame('1.2.3.4', $all[1]['ip_address']);
        $this->assertNull($all[1]['actor_user_id']);
        $this->assertNull($all[1]['entity_id']);
        $this->assertSame(['k' => 'v'], $all[2]['details']);
        $this->assertSame('10.0.0.9', $all[2]['ip_address']);
        $this->assertSame(5, $all[2]['entity_id']);

        $this->assertCount(2, notesListAuditLogs(['actor_user_id' => $u['id']], $this->db));
        $this->assertCount(1, notesListAuditLogs(['action' => 'x.one'], $this->db));
        $this->assertCount(2, notesListAuditLogs(['entity_type' => 'thing'], $this->db));
        $this->assertCount(1, notesListAuditLogs(['entity_id' => 6], $this->db));
        $this->assertCount(2, notesListAuditLogs(['actor_user_id' => '', 'limit' => 2], $this->db));
        $this->assertSame(['x.one'], array_column(notesListAuditLogs(['limit' => 1, 'offset' => 2], $this->db), 'action'));
        $this->assertCount(1, notesListAuditLogs(['limit' => 0], $this->db));
        $this->assertCount(3, notesListAuditLogs(['limit' => 'abc', 'offset' => -4], $this->db));
        $this->db->exec("UPDATE audit_logs SET details_json = 'garbage'");
        $this->assertSame([], notesListAuditLogs([], $this->db)[0]['details']);
    }

    // ----------------------------------------------------------- api_auth

    public function testEnvelopeHelpers(): void
    {
        $r = $this->capture(fn () => notesApiSuccess(['a' => 1], ['count' => 1], 201));
        $this->assertSame(201, $r->status);
        $this->assertTrue($r->body['success']);
        $this->assertSame(1, $r->body['a']);
        $this->assertSame(['a' => 1], $r->body['data']);
        $this->assertSame(['count' => 1], $r->body['meta']);

        $r = $this->capture(fn () => notesApiSuccess());
        $this->assertArrayNotHasKey('meta', $r->body);

        $r = $this->capture(fn () => notesApiError('x.y', 'Nope', 418, ['f' => 1], ['extra' => true]));
        $this->assertSame(418, $r->status);
        $this->assertFalse($r->body['success']);
        $this->assertSame('x.y', $r->body['error_object']['code']);
        $this->assertTrue($r->body['extra']);
    }

    public function testReadJsonBodyAndRequestInput(): void
    {
        $GLOBALS['__notes_raw_body'] = '';
        $this->assertSame([], notesReadJsonBody());
        $GLOBALS['__notes_raw_body'] = '{"a":1}';
        $this->assertSame(['a' => 1], notesReadJsonBody());
        $this->assertSame(['a' => 1], notesRequestInput());
        $GLOBALS['__notes_raw_body'] = 'not json';
        $this->assertNull(notesReadJsonBody());
        $r = $this->capture('notesRequestInput');
        $this->assertSame('request.invalid_json', $r->body['error_object']['code']);
        $_POST = ['f' => 'v'];
        $this->assertSame([], notesReadJsonBody());
        $this->assertSame(['f' => 'v'], notesRequestInput());
        unset($GLOBALS['__notes_raw_body']);
        $this->assertSame(['f' => 'v'], notesRequestInput(), 'php://input is empty under CLI');
    }

    public function testRequireMethod(): void
    {
        notesRequireMethod('GET');
        unset($_SERVER['REQUEST_METHOD']);
        notesRequireMethod('GET', 'POST');
        $_SERVER['REQUEST_METHOD'] = 'delete';
        $this->assertSame(405, $this->capture(fn () => notesRequireMethod('GET', 'POST'))->status);
    }

    public function testApiKeyHeaderExtraction(): void
    {
        $this->assertNull(notesGetApiKeyFromRequest());
        $_SERVER['HTTP_X_API_KEY'] = ' abc ';
        $this->assertSame('abc', notesGetApiKeyFromRequest());
        unset($_SERVER['HTTP_X_API_KEY']);
        $_SERVER['HTTP_AUTHORIZATION'] = 'bearer tok123';
        $this->assertSame('tok123', notesGetApiKeyFromRequest());
        $_SERVER['HTTP_AUTHORIZATION'] = 'Basic zzz';
        $this->assertNull(notesGetApiKeyFromRequest());
        $_GET['api_key'] = 'x';
        $this->assertSame('auth.query_key_rejected', $this->capture('notesGetApiKeyFromRequest')->body['error_object']['code']);
    }

    public function testRequireApiAuthViaKeyHeaderAndBearer(): void
    {
        $u = $this->human('alice');
        $k = notesCreateApiKey($u['id'], 'k', ['s'], 'standard', $this->db);

        $_SERVER['HTTP_X_API_KEY'] = $k['api_key'];
        $a = notesRequireApiAuth();
        $this->assertSame('api_key', $a['auth_method']);
        $this->assertSame($u['id'], $a['id']);
        unset($_SERVER['HTTP_X_API_KEY']);

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $k['api_key'];
        $_SERVER['REQUEST_METHOD'] = 'POST'; // keys do not need CSRF
        $this->assertSame('api_key', notesRequireApiAuth()['auth_method']);

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer nts_' . str_repeat('1', 48);
        $r = $this->capture('notesRequireApiAuth');
        $this->assertSame(401, $r->status);
        $this->assertSame('auth.invalid_api_key', $r->body['error_object']['code']);
    }

    public function testRequireApiAuthViaSessionAndCsrf(): void
    {
        $r = $this->capture('notesRequireApiAuth');
        $this->assertSame('auth.required', $r->body['error_object']['code']);

        $this->human('alice');
        notesLogin('alice', 'password-123', $this->db);
        $a = notesRequireApiAuth();
        $this->assertSame('session', $a['auth_method']);
        $this->assertSame([], $a['api_key_scopes']);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->assertSame('auth.csrf_invalid', $this->capture('notesRequireApiAuth')->body['error_object']['code']);
        $this->assertSame('session', notesRequireApiAuth(false)['auth_method']);
        $_SERVER['HTTP_X_CSRF_TOKEN'] = notesCsrfToken();
        $this->assertSame('session', notesRequireApiAuth()['auth_method']);
    }

    public function testRoleGuards(): void
    {
        $admin = $this->human('admin1', ['role' => 'admin']);
        notesRequireAdmin($admin);
        notesRequireHuman($admin);
        $bot = notesCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent'], $this->db);
        $member = $this->human('mem');
        $this->assertSame(403, $this->capture(fn () => notesRequireAdmin($member))->status);
        $this->assertSame(403, $this->capture(fn () => notesRequireAdmin(['role' => 'admin', 'account_type' => 'agent']))->status);
        $r = $this->capture(fn () => notesRequireHuman($bot));
        $this->assertSame('auth.human_required', $r->body['error_object']['code']);
    }
}
