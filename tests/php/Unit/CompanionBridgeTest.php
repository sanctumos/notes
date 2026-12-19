<?php
declare(strict_types=1);

namespace SanctumNotes\Tests\Unit;

use NotesApiResponse;
use NotesDomainException;
use PDO;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use SanctumNotes\Tests\TestCase;

/** P5-4: companion bridge DB, threads, context handoff, poll/ack/reply, hidden keys and fail-closed auth. */
#[RunTestsInSeparateProcesses]
final class CompanionBridgeTest extends TestCase
{
    private PDO $db;
    private PDO $cdb;
    private array $alice;
    private array $bob;
    private array $bot;
    private array $note;
    private array $bobNote;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__notes_test_mode'] = true;
        $_SERVER = ['REQUEST_METHOD' => 'GET'];
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        putenv('NOTES_COMPANION_DB_PATH=' . $this->tmpDir . '/companion_bridge_webchat.db');
        putenv('NOTES_COMPANION_ENABLED=1');
        putenv('NOTES_COMPANION_POLL_KEY=poll-secret-123');
        require_once __DIR__ . '/../../../public/includes/companion_bridge.php';
        $this->db = $this->memDb();
        $GLOBALS['__notes_db'] = $this->db;
        $this->cdb = notesCompanionDb();
        $this->alice = notesCreateUser(['username' => 'alice', 'email' => 'a@example.com', 'password' => 'password-123'], $this->db);
        $this->bob = notesCreateUser(['username' => 'bob', 'email' => 'b@example.com', 'password' => 'password-123'], $this->db);
        $this->bot = notesCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'password' => 'password-123', 'account_type' => 'agent'], $this->db);
        $nb = notesCreateNotebook(['name' => 'Work'], $this->alice['id'], $this->db);
        $this->note = notesCreateNote(['title' => 'Plan', 'body_md' => 'x', 'notebook_id' => $nb['id']], $this->alice['id'], $this->db);
        $nb2 = notesCreateNotebook(['name' => 'Private'], $this->bob['id'], $this->db);
        $this->bobNote = notesCreateNote(['title' => 'Bob secret', 'body_md' => 'x', 'notebook_id' => $nb2['id']], $this->bob['id'], $this->db);
    }

    protected function tearDown(): void
    {
        notesCompanionResetDb();
        foreach (['NOTES_COMPANION_DB_PATH', 'NOTES_COMPANION_ENABLED', 'NOTES_COMPANION_POLL_KEY'] as $k) {
            putenv($k);
        }
        unset($GLOBALS['__notes_test_mode'], $GLOBALS['__notes_raw_body']);
        $_SERVER = [];
        $_GET = [];
        $_SESSION = [];
        foreach (glob($this->tmpDir . '/companion_bridge_webchat.db*') ?: [] as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function capture(callable $fn): NotesApiResponse
    {
        try {
            try {
                $fn();
            } catch (NotesApiResponse $r) {
                return $r;
            } catch (\Throwable $e) {
                notesApiHandleException($e); // what the endpoint files do
            }
        } catch (NotesApiResponse $r) {
            return $r;
        }
        $this->fail('expected an API response');
    }

    private function asSession(array $user, string $method = 'GET', bool $csrf = true): void
    {
        $_SESSION = ['notes_user_id' => $user['id']];
        $_SERVER = ['REQUEST_METHOD' => $method];
        unset($_SERVER['HTTP_AUTHORIZATION']);
        if ($csrf) {
            $_SERVER['HTTP_X_CSRF_TOKEN'] = notesCsrfToken();
        }
    }

    private function asBearer(string $token, string $method = 'GET'): void
    {
        $_SESSION = [];
        $_SERVER = ['REQUEST_METHOD' => $method, 'HTTP_AUTHORIZATION' => 'Bearer ' . $token];
    }

    private function json(array $body): void
    {
        $GLOBALS['__notes_raw_body'] = json_encode($body);
    }

    // ------------------------------------------------------------ DB bootstrap + branding

    public function testDbBootstrapIsWalAndIdempotent(): void
    {
        $path = $this->tmpDir . '/boot.db';
        $db = notesCompanionOpenDb($path);
        $this->assertSame('wal', strtolower((string)$db->query('PRAGMA journal_mode')->fetchColumn()));
        $db->prepare("INSERT INTO companion_threads (id, user_id, created_at, updated_at) VALUES ('t', 1, 'n', 'n')")->execute();
        $again = notesCompanionOpenDb($path);
        $this->assertSame(1, (int)$again->query('SELECT COUNT(*) FROM companion_threads')->fetchColumn());
        $tables = $again->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['companion_threads', 'companion_messages', 'companion_cursors', 'companion_tokens'] as $t) {
            $this->assertContains($t, $tables);
        }
        $nested = notesCompanionOpenDb($this->tmpDir . '/sub/dir/n.db');
        $this->assertInstanceOf(PDO::class, $nested);
        @unlink($this->tmpDir . '/sub/dir/n.db');
        @unlink($this->tmpDir . '/sub/dir/n.db-wal');
        @unlink($this->tmpDir . '/sub/dir/n.db-shm');
        @rmdir($this->tmpDir . '/sub/dir');
        @rmdir($this->tmpDir . '/sub');
        foreach (glob($this->tmpDir . '/boot.db*') ?: [] as $f) {
            @unlink($f);
        }
        $this->assertSame($this->cdb, notesCompanionDb(), 'cached');
        $this->assertSame($this->tmpDir . '/companion_bridge_webchat.db', notesCompanionDbPath());
    }

    public function testDefaultDbPathAndEnabledFlag(): void
    {
        putenv('NOTES_COMPANION_DB_PATH');
        $this->assertStringEndsWith('/db/companion_bridge_webchat.db', notesCompanionDbPath());
        $this->assertTrue(notesCompanionEnabled());
        putenv('NOTES_COMPANION_ENABLED=0');
        $this->assertFalse(notesCompanionEnabled());
        putenv('NOTES_COMPANION_ENABLED');
        $this->assertFalse(notesCompanionEnabled(), 'defaults to the (disabled) constant');
    }

    public function testBrandingAndPollKeySources(): void
    {
        $this->assertSame('Archivist', notesCompanionBridgeName($this->db));
        notesSetSetting('companion_name', 'Ask Athena', $this->db);
        $this->assertSame('Athena', notesCompanionBridgeName($this->db));
        putenv('NOTES_COMPANION_NAME=Ask Sage');
        $this->assertSame('Sage', notesCompanionBridgeName($this->db), 'explicit env wins');
        putenv('NOTES_COMPANION_NAME');
        notesSetSetting('companion_name', '  ', $this->db);
        $this->assertSame('Archivist', notesCompanionBridgeName($this->db));

        $this->assertSame('poll-secret-123', notesCompanionPollKey($this->db));
        putenv('NOTES_COMPANION_POLL_KEY');
        $this->assertNull(notesCompanionPollKey($this->db));
        notesSetSetting('companion_poll_key', ' stored-key ', $this->db);
        $this->assertSame('stored-key', notesCompanionPollKey($this->db));
    }

    // ------------------------------------------------------------ threads + isolation

    public function testThreadIsolationAcrossUsers(): void
    {
        $a = notesCompanionSendMessage($this->alice, 'hello from alice');
        $b = notesCompanionSendMessage($this->bob, 'hello from bob');
        $this->assertNotSame($a['thread_id'], $b['thread_id']);
        $this->assertCount(1, notesCompanionListThreads($this->alice['id']));
        $this->assertSame(1, notesCompanionListThreads($this->bob['id'])[0]['message_count']);

        $this->assertCount(1, notesCompanionListMessages($this->alice['id'], $a['thread_id']));
        foreach ([fn() => notesCompanionListMessages($this->bob['id'], $a['thread_id']),
                     fn() => notesCompanionSendMessage($this->bob, 'sneak', [], $a['thread_id'])] as $fn) {
            try {
                $fn();
                $this->fail('cross-user thread access must fail');
            } catch (\NotesNotFoundException $e) {
                $this->assertSame('companion.thread_not_found', $e->errorCode);
            }
        }
        $this->assertCount(1, notesCompanionListMessages($this->alice['id'], $a['thread_id']), 'bob wrote nothing into alice\'s thread');
    }

    public function testCreateThreadAndReuseLatest(): void
    {
        $t1 = notesCompanionCreateThread($this->alice['id'], '  Planning  ');
        $this->assertSame('Planning', $t1['title']);
        $sent = notesCompanionSendMessage($this->alice, 'one');
        $this->assertSame($t1['id'], $sent['thread_id'], 'reuses the latest thread');
        $t2 = notesCompanionCreateThread($this->alice['id']);
        $this->assertSame($t2['id'], notesCompanionSendMessage($this->alice, 'two')['thread_id']);
        $this->assertCount(2, notesCompanionListThreads($this->alice['id']));
    }

    // ------------------------------------------------------------ messages + note context

    public function testSendMessageStoresNoteContextInMetadata(): void
    {
        $r = notesCompanionSendMessage($this->alice, '  What is this?  ', [
            'note_id' => (string)$this->note['id'], 'note_title' => 'spoofed title', 'selection_text' => 'selected words', 'page' => 'notes', 'junk' => 'x',
        ], null, $this->db);
        $this->assertSame('What is this?', $r['message']['body']);
        $this->assertSame('pending', $r['message']['status']);
        $this->assertSame(['id' => $this->note['id'], 'title' => 'Plan'], $r['message']['note'], 'title comes from the DB');
        $this->assertTrue($r['message']['has_selection']);
        $this->assertArrayNotHasKey('metadata_json', $r['message']);
        $this->assertStringNotContainsString('selected words', json_encode($r['message']), 'selection never echoed to the UI');

        $raw = json_decode((string)$this->cdb->query('SELECT metadata_json FROM companion_messages')->fetchColumn(), true);
        $this->assertSame($this->note['id'], $raw['context']['note_id']);
        $this->assertSame('selected words', $raw['context']['selection_text']);
        $this->assertSame('notes', $raw['context']['page']);
        $this->assertArrayNotHasKey('junk', $raw['context']);
    }

    public function testContextDropsForeignOrInvalidNotesAndCapsSelection(): void
    {
        $ctx = notesCompanionNormalizeContext(['note_id' => $this->bobNote['id'], 'note_title' => 'Bob secret'], $this->alice, $this->db);
        $this->assertNull($ctx['note_id'], 'alice cannot hand bob\'s note to the companion');
        $this->assertNull($ctx['note_title']);
        foreach ([0, -3, 'abc', '1e3', 999999, null, [1]] as $bad) {
            $this->assertNull(notesCompanionNormalizeContext(['note_id' => $bad], $this->alice, $this->db)['note_id']);
        }
        $this->assertNull(notesCompanionNormalizeContext(['selection_text' => "  \n "], $this->alice)['selection_text']);
        $this->assertNull(notesCompanionNormalizeContext(['page' => 'graph'], $this->alice)['page']);
        $long = notesCompanionNormalizeContext(['selection_text' => str_repeat('é', 9000)], $this->alice);
        $this->assertSame(NOTES_COMPANION_MAX_SELECTION, mb_strlen($long['selection_text']));
        $admin = notesCreateUser(['username' => 'root', 'email' => 'r@example.com', 'password' => 'password-123', 'role' => 'admin'], $this->db);
        $this->assertSame($this->note['id'], notesCompanionNormalizeContext(['note_id' => $this->note['id']], $admin, $this->db)['note_id']);
    }

    public function testMessageValidationAndLengthCap(): void
    {
        foreach ([null, '', '   ', 12, ['x']] as $bad) {
            try {
                notesCompanionSendMessage($this->alice, $bad);
                $this->fail('empty body must be rejected');
            } catch (\NotesValidationException $e) {
                $this->assertSame('companion.body_required', $e->errorCode);
            }
        }
        $max = notesCompanionSendMessage($this->alice, str_repeat('a', 16384));
        $this->assertSame(16384, strlen($max['message']['body']));
        try {
            notesCompanionSendMessage($this->alice, str_repeat('a', 16385));
            $this->fail('over 16 KB must be rejected');
        } catch (NotesDomainException $e) {
            $this->assertSame(413, $e->httpStatus);
            $this->assertSame('companion.message_too_long', $e->errorCode);
        }
        // Multibyte: the cap is in bytes.
        $this->expectException(NotesDomainException::class);
        notesCompanionSendMessage($this->alice, str_repeat('é', 8200));
    }

    public function testRateLimit(): void
    {
        $this->assertNull(notesCompanionRateLimit('x', 2, 60, $this->cdb, 1000));
        notesCompanionRateLimit('x', 2, 60, $this->cdb, 1001);
        try {
            notesCompanionRateLimit('x', 2, 60, $this->cdb, 1002);
            $this->fail('third hit in the window is limited');
        } catch (NotesDomainException $e) {
            $this->assertSame(429, $e->httpStatus);
        }
        notesCompanionRateLimit('x', 2, 60, $this->cdb, 1061);
        notesCompanionRateLimit('y', 2, 60, $this->cdb, 1002);

        for ($i = 0; $i < NOTES_COMPANION_RATE_MAX; $i++) {
            notesCompanionSendMessage($this->alice, "m$i");
        }
        $this->expectException(NotesDomainException::class);
        notesCompanionSendMessage($this->alice, 'one too many');
    }

    // ------------------------------------------------------------ poll / ack / reply lifecycle

    public function testPollAckReplyLifecycle(): void
    {
        $m1 = notesCompanionSendMessage($this->alice, 'first', ['note_id' => $this->note['id'], 'selection_text' => 'sel']);
        $m2 = notesCompanionSendMessage($this->bob, 'second');
        $t1 = $m1['thread_id'];

        $p = notesCompanionPoll(0, 20, 'poll_key', $this->db);
        $this->assertSame([$m1['message']['id'], $m2['message']['id']], array_column($p['messages'], 'message_id'));
        $first = $p['messages'][0];
        $this->assertSame('alice', $first['username']);
        $this->assertSame($this->note['id'], $first['context']['note_id']);
        $this->assertSame('sel', $first['context']['selection_text']);
        $this->assertSame('Plan', $first['context']['note_title']);
        $this->assertMatchesRegularExpression(NOTES_API_KEY_PATTERN, $first['api_key']);
        $this->assertSame($m2['message']['id'], $p['next_since_id']);
        $this->assertSame($p['next_since_id'], notesCompanionGetCursor($this->cdb, 'poll_key', 'polled'));

        // At-least-once: redelivered until acked; since_id and limit filter.
        $this->assertCount(2, notesCompanionPoll(0, 20, 'poll_key', $this->db)['messages']);
        $this->assertCount(1, notesCompanionPoll($m1['message']['id'], 20, 'poll_key', $this->db)['messages']);
        $this->assertCount(1, notesCompanionPoll(0, 1, 'poll_key', $this->db)['messages']);

        $this->assertSame(1, notesCompanionAck([$m1['message']['id'], 9999, 'x', -1, $m1['message']['id']]));
        $this->assertSame(0, notesCompanionAck([(string)$m1['message']['id']]), 'second ack is a no-op');
        $this->assertSame([$m2['message']['id']], array_column(notesCompanionPoll(0, 20, 'poll_key', $this->db)['messages'], 'message_id'));
        $this->assertSame($m1['message']['id'], notesCompanionGetCursor($this->cdb, 'poll_key', 'acked'));
        $this->assertSame(0, notesCompanionGetCursor($this->cdb, 'nobody', 'acked'));

        // Reply without in_reply_to answers the oldest open (here: acked) inbound message.
        $reply = notesCompanionReply($t1, 'Here is the answer', null, ['chips' => ['x']]);
        $this->assertSame('out', $reply['direction']);
        $this->assertSame('delivered', $reply['status']);
        $this->assertSame($m1['message']['id'], $reply['in_reply_to_id']);
        $this->assertSame('replied', notesCompanionListMessages($this->alice['id'], $t1)[0]['status']);
        $this->assertCount(2, notesCompanionListMessages($this->alice['id'], $t1));
        $this->assertCount(1, notesCompanionListMessages($this->alice['id'], $t1, $m1['message']['id']));

        // Replying straight to a pending message also closes it (no need to ack first).
        $r2 = notesCompanionReply($m2['thread_id'], 'reply to bob', $m2['message']['id']);
        $this->assertSame($m2['message']['id'], $r2['in_reply_to_id']);
        $this->assertSame([], notesCompanionPoll(0, 20, 'poll_key', $this->db)['messages']);
        $row = $this->cdb->query('SELECT acked_at, replied_at FROM companion_messages WHERE id = ' . $m2['message']['id'])->fetch(PDO::FETCH_ASSOC);
        $this->assertNotNull($row['acked_at']);
        $this->assertNotNull($row['replied_at']);

        // A reply with nothing open is a standalone companion message.
        $this->assertNull(notesCompanionReply($t1, 'unprompted')['in_reply_to_id']);
    }

    public function testReplyAndAckValidation(): void
    {
        $m = notesCompanionSendMessage($this->alice, 'q');
        $other = notesCompanionSendMessage($this->bob, 'q2');
        foreach ([fn() => notesCompanionReply('nope', 'x'),
                     fn() => notesCompanionReply($m['thread_id'], 'x', $other['message']['id'])] as $fn) {
            try {
                $fn();
                $this->fail('expected not found');
            } catch (\NotesNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\NotesValidationException::class);
        notesCompanionReply($m['thread_id'], '   ');
    }

    public function testReplyLengthCapAndAckIdValidation(): void
    {
        $m = notesCompanionSendMessage($this->alice, 'q');
        try {
            notesCompanionReply($m['thread_id'], str_repeat('a', NOTES_COMPANION_MAX_REPLY + 1));
            $this->fail('too long');
        } catch (NotesDomainException $e) {
            $this->assertSame(413, $e->httpStatus);
        }
        foreach ([[], [0, 'abc'], range(1, 501)] as $bad) {
            try {
                notesCompanionAck($bad);
                $this->fail('invalid ids');
            } catch (\NotesValidationException $e) {
                $this->assertSame('companion.invalid_ids', $e->errorCode);
            }
        }
    }

    public function testPollSkipsInactiveUsers(): void
    {
        notesCompanionSendMessage($this->bob, 'hi');
        $this->db->exec("UPDATE users SET status = 'disabled' WHERE username = 'bob'");
        $p = notesCompanionPoll(0, 20, 'poll_key', $this->db);
        $this->assertSame([], $p['messages']);
        $this->assertGreaterThan(0, $p['next_since_id'], 'cursor still advances past skipped rows');
    }

    // ------------------------------------------------------------ hidden companion_bridge keys

    public function testHiddenBridgeKeyIsolationAndStability(): void
    {
        $token = notesCompanionUserToken($this->alice['id'], $this->db);
        $this->assertSame($token, notesCompanionUserToken($this->alice['id'], $this->db), 'stable across calls');
        $this->assertNotSame($token, notesCompanionUserToken($this->bob['id'], $this->db));

        // Hidden from the user-facing listing, visible only with includeCompanion.
        $this->assertSame([], notesListApiKeys($this->alice['id'], false, $this->db));
        $all = notesListApiKeys($this->alice['id'], true, $this->db);
        $this->assertCount(1, $all);
        $this->assertSame('companion_bridge', $all[0]['key_kind']);
        $this->assertSame('Archivist bridge', $all[0]['name']);
        $this->assertStringNotContainsString($token, json_encode($all));

        // The DB holds neither the plaintext key in api_keys nor in the clear in the companion DB.
        $this->assertStringNotContainsString($token, json_encode($this->db->query('SELECT * FROM api_keys')->fetchAll(PDO::FETCH_ASSOC)));
        $cipher = (string)$this->cdb->query('SELECT token_ciphertext FROM companion_tokens WHERE user_id = ' . $this->alice['id'])->fetchColumn();
        $this->assertStringNotContainsString($token, $cipher);
        $this->assertSame($this->alice['id'], notesResolveApiKey($token, $this->db)['id']);
    }

    public function testBridgeKeyRotatesWhenRevokedOrSecretRotated(): void
    {
        $t1 = notesCompanionUserToken($this->alice['id'], $this->db);
        $keyId = notesResolveApiKey($t1, $this->db)['api_key_id'];
        notesRevokeApiKey($keyId, $this->alice['id'], $this->db);
        $t2 = notesCompanionUserToken($this->alice['id'], $this->db);
        $this->assertNotSame($t1, $t2);
        $this->assertNull(notesResolveApiKey($t1, $this->db));
        $this->assertNotNull(notesResolveApiKey($t2, $this->db));

        putenv('NOTES_COMPANION_POLL_KEY=rotated-poll-key');
        $t3 = notesCompanionUserToken($this->alice['id'], $this->db);
        $this->assertNotSame($t2, $t3, 'undecryptable ciphertext forces a rotation');
        $this->assertNull(notesResolveApiKey($t2, $this->db), 'the old key was revoked');

        $this->assertNull(notesCompanionDecrypt('not base64!!', str_repeat('k', 32)));
        $this->assertNull(notesCompanionDecrypt(base64_encode('short'), str_repeat('k', 32)));
        $enc = notesCompanionEncrypt('hello', str_repeat('k', 32));
        $this->assertSame('hello', notesCompanionDecrypt($enc, str_repeat('k', 32)));
        $this->assertNull(notesCompanionDecrypt($enc, str_repeat('z', 32)));
    }

    // ------------------------------------------------------------ fail-closed auth

    public function testRequireUserFailsClosed(): void
    {
        $this->asSession($this->alice);
        $this->assertSame('alice', notesCompanionRequireUser(false)['username']);
        $this->assertSame('session', notesCompanionRequireUser(false)['auth_method']);

        $_SESSION = [];
        $this->assertSame(401, $this->capture(fn() => notesCompanionRequireUser(false))->status);

        $this->asSession($this->alice, 'POST', false);
        $r = $this->capture(fn() => notesCompanionRequireUser(true));
        $this->assertSame(403, $r->status);
        $this->assertSame('auth.csrf_invalid', $r->body['error_object']['code']);
        $this->asSession($this->alice, 'POST');
        $this->assertSame('alice', notesCompanionRequireUser(true)['username']);

        $this->asSession($this->bot);
        $this->assertSame(403, $this->capture(fn() => notesCompanionRequireUser(false))->status, 'agent session');

        // Bearer: a bogus header never falls back to a valid session.
        $this->asSession($this->alice);
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer nts_' . str_repeat('0', 48);
        $this->assertSame(401, $this->capture(fn() => notesCompanionRequireUser(false))->status);
        $_SERVER['HTTP_AUTHORIZATION'] = 'Basic abc';
        $this->assertSame(401, $this->capture(fn() => notesCompanionRequireUser(false))->status);

        // A standard API key is refused; only the user's own companion token works.
        $std = notesCreateApiKey($this->alice['id'], 'std', [], 'standard', $this->db)['api_key'];
        $this->asBearer($std);
        $this->assertSame(403, $this->capture(fn() => notesCompanionRequireUser(false))->status);
        $this->asBearer(notesCompanionUserToken($this->alice['id'], $this->db));
        $u = notesCompanionRequireUser(true);
        $this->assertSame('alice', $u['username']);
        $this->assertSame('companion_token', $u['auth_method']);

        // An agent's companion key is not a user token.
        $this->asBearer(notesCreateApiKey($this->bot['id'], 'b', [], 'companion_bridge', $this->db)['api_key']);
        $this->assertSame(403, $this->capture(fn() => notesCompanionRequireUser(false))->status);

        putenv('NOTES_COMPANION_ENABLED=0');
        $this->asSession($this->alice);
        $this->assertSame(503, $this->capture(fn() => notesCompanionRequireUser(false))->status);
    }

    public function testRequirePollerFailsClosed(): void
    {
        $_SERVER = ['REQUEST_METHOD' => 'GET'];
        $this->assertSame(401, $this->capture(fn() => notesCompanionRequirePoller($this->db))->status, 'no header');
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ';
        $this->assertSame(401, $this->capture(fn() => notesCompanionRequirePoller($this->db))->status);
        $this->asBearer('wrong-key');
        $this->assertSame(401, $this->capture(fn() => notesCompanionRequirePoller($this->db))->status);

        $this->asBearer('poll-secret-123');
        $this->assertSame(['kind' => 'poll_key', 'consumer' => 'poll_key'], notesCompanionRequirePoller($this->db));

        // Humans (session or token) can never poll; standard agent keys cannot either.
        $this->asBearer(notesCompanionUserToken($this->alice['id'], $this->db));
        $this->assertSame(403, $this->capture(fn() => notesCompanionRequirePoller($this->db))->status);
        $this->asBearer(notesCreateApiKey($this->bot['id'], 'std', [], 'standard', $this->db)['api_key']);
        $this->assertSame(403, $this->capture(fn() => notesCompanionRequirePoller($this->db))->status);

        // The agent's own companion_bridge key is accepted.
        $agent = notesCreateApiKey($this->bot['id'], 'bridge', [], 'companion_bridge', $this->db);
        $this->asBearer($agent['api_key']);
        $this->assertSame(['kind' => 'agent_key', 'consumer' => 'agent:' . $this->bot['id']], notesCompanionRequirePoller($this->db));

        // With no poll key configured the poll key path stays closed (and an empty bearer never matches).
        putenv('NOTES_COMPANION_POLL_KEY');
        $this->asBearer('poll-secret-123');
        $this->assertSame(401, $this->capture(fn() => notesCompanionRequirePoller($this->db))->status);

        putenv('NOTES_COMPANION_ENABLED=0');
        $this->asBearer($agent['api_key']);
        $this->assertSame(503, $this->capture(fn() => notesCompanionRequirePoller($this->db))->status);
    }

    // ------------------------------------------------------------ endpoint handlers (envelope)

    public function testApiHandlersRoundTrip(): void
    {
        $r = $this->capture(fn() => notesCompanionApiHealth());
        $this->assertSame(200, $r->status);
        $this->assertSame('ok', $r->body['status']);
        $this->assertTrue($r->body['enabled']);

        $this->asSession($this->alice, 'POST');
        $this->json(['title' => 'Chat']);
        $r = $this->capture(fn() => notesCompanionApiThreads());
        $this->assertSame(201, $r->status);
        $threadId = $r->body['data']['thread']['id'];

        $this->asSession($this->alice, 'POST');
        $this->json(['body' => 'hi', 'thread_id' => $threadId, 'context' => ['note_id' => $this->note['id'], 'selection_text' => 's']]);
        $r = $this->capture(fn() => notesCompanionApiMessages());
        $this->assertSame(201, $r->status);
        $this->assertSame($threadId, $r->body['data']['thread_id']);
        $msgId = $r->body['data']['message']['id'];

        $this->asSession($this->alice);
        $_GET = ['thread_id' => $threadId, 'after_id' => '0'];
        $this->assertCount(1, $this->capture(fn() => notesCompanionApiMessages())->body['data']['messages']);
        $_GET = [];
        $this->assertSame(400, $this->capture(fn() => notesCompanionApiMessages())->status);
        $this->assertSame(1, count($this->capture(fn() => notesCompanionApiThreads())->body['data']['threads']));

        // Alice's token path, with a non-array context ignored.
        $this->asBearer(notesCompanionUserToken($this->alice['id'], $this->db), 'POST');
        $this->json(['message' => 'via token', 'context' => 'oops']);
        $this->assertSame(201, $this->capture(fn() => notesCompanionApiMessages())->status);

        // Poller side.
        $this->asBearer('poll-secret-123');
        $_GET = ['since_id' => '0', 'limit' => '0'];
        $poll = $this->capture(fn() => notesCompanionApiPoll())->body['data'];
        $this->assertCount(2, $poll['messages']);

        $this->asBearer('poll-secret-123', 'POST');
        $this->json(['ids' => [$msgId]]);
        $this->assertSame(1, $this->capture(fn() => notesCompanionApiAck())->body['data']['acked']);
        $this->json(['message_ids' => 'nope']);
        $this->assertSame(400, $this->capture(fn() => notesCompanionApiAck())->status);

        $this->json(['thread_id' => $threadId, 'body' => 'answer', 'in_reply_to_id' => (string)$msgId, 'metadata' => ['k' => 1]]);
        $r = $this->capture(fn() => notesCompanionApiReply());
        $this->assertSame(201, $r->status);
        $this->assertSame($msgId, $r->body['data']['message']['in_reply_to_id']);
        $this->json(['thread_id' => $threadId, 'body' => 'free', 'in_reply_to_id' => 'x', 'metadata' => 'bad']);
        $this->assertSame(201, $this->capture(fn() => notesCompanionApiReply())->status);
        $this->json(['body' => 'no thread']);
        $this->assertSame(404, $this->capture(fn() => notesCompanionApiReply())->status);

        // Wrong methods.
        $this->asBearer('poll-secret-123', 'POST');
        $this->assertSame(405, $this->capture(fn() => notesCompanionApiPoll())->status);
        $this->assertSame(405, $this->capture(fn() => notesCompanionApiHealth())->status);
    }

    public function testHealthReportsBrokenDb(): void
    {
        $GLOBALS['__notes_companion_db'] = new PDO('sqlite::memory:');
        $r = $this->capture(fn() => notesCompanionApiHealth());
        $this->assertSame(503, $r->status);
        $this->assertSame('error', $r->body['status']);
    }
}
