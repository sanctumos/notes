<?php
declare(strict_types=1);

namespace SanctumNotes\Tests\Unit;

use PDO;
use SanctumNotes\Tests\TestCase;

final class DatabaseTest extends TestCase
{
    private const TABLES = [
        'users', 'api_keys', 'notebooks', 'notes', 'note_revisions', 'note_links', 'note_tags',
        'notes_fts', 'note_attachments', 'note_templates', 'agent_policies', 'proposals',
        'outbox_events', 'webhooks', 'audit_logs', 'app_settings',
    ];

    public function testAllSixteenTablesExistAndMigrationIsIdempotent(): void
    {
        $db = $this->memDb();
        notesRunMigrations($db);
        notesRunMigrations($db);
        $names = $db->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (self::TABLES as $t) {
            $this->assertContains($t, $names, "missing table $t");
        }
        $this->assertCount(16, self::TABLES);
    }

    public function testPragmasAndFtsQuery(): void
    {
        $db = $this->tempDb();
        $this->assertSame('wal', strtolower((string)$db->query('PRAGMA journal_mode')->fetchColumn()));
        $this->assertSame(1, (int)$db->query('PRAGMA foreign_keys')->fetchColumn());
        $this->assertSame(5000, (int)$db->query('PRAGMA busy_timeout')->fetchColumn());

        $db->exec("INSERT INTO notes_fts (note_id, title, body_md, tags_text) VALUES (1, 'Café plans', 'visit the archive', 'travel')");
        $hit = $db->query("SELECT note_id FROM notes_fts WHERE notes_fts MATCH 'cafe'")->fetchColumn();
        $this->assertSame('1', (string)$hit);
        $miss = $db->query("SELECT note_id FROM notes_fts WHERE notes_fts MATCH 'nothing'")->fetchColumn();
        $this->assertFalse($miss);
    }

    public function testConstraintsAndCascades(): void
    {
        $db = $this->memDb();
        $t = '2026-01-01T00:00:00Z';
        $db->exec("INSERT INTO users (username, email, password_hash, created_at, updated_at) VALUES ('a','a@x.io','h','$t','$t')");
        $db->exec("INSERT INTO notebooks (owner_user_id, slug, name, created_at, updated_at) VALUES (1,'p','P','$t','$t')");
        $ins = "INSERT INTO notes (notebook_id, slug, title, daily_date, created_by_user_id, updated_by_user_id, created_at, updated_at)
                VALUES (1, :s, 'T', :d, 1, 1, '$t', '$t')";
        $db->prepare($ins)->execute([':s' => 'one', ':d' => '2026-01-01']);
        try {
            $db->prepare($ins)->execute([':s' => 'two', ':d' => '2026-01-01']);
            $this->fail('duplicate daily_date allowed');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('UNIQUE', $e->getMessage());
        }
        $db->exec("UPDATE notes SET trashed_at = '$t' WHERE slug = 'one'");
        $db->prepare($ins)->execute([':s' => 'two', ':d' => '2026-01-01']);

        $db->exec("INSERT INTO note_tags (note_id, tag, normalized_tag, created_at) VALUES (1,'X','x','$t')");
        $db->exec("DELETE FROM notes WHERE id = 1");
        $this->assertSame(0, (int)$db->query('SELECT COUNT(*) FROM note_tags')->fetchColumn());

        $this->expectException(\PDOException::class);
        $db->exec("INSERT INTO users (username, email, password_hash, role, created_at, updated_at) VALUES ('b','b@x.io','h','root','$t','$t')");
    }

    public function testAgentPolicyUniquePerNotebookIncludingGlobal(): void
    {
        $db = $this->memDb();
        $t = '2026-01-01T00:00:00Z';
        $db->exec("INSERT INTO users (username, email, password_hash, account_type, created_at, updated_at) VALUES ('ag','ag@x.io','h','agent','$t','$t')");
        $db->exec("INSERT INTO agent_policies (agent_user_id, created_at, updated_at) VALUES (1,'$t','$t')");
        $this->expectException(\PDOException::class);
        $db->exec("INSERT INTO agent_policies (agent_user_id, created_at, updated_at) VALUES (1,'$t','$t')");
    }

    public function testSettingsGetSet(): void
    {
        $db = $this->tempDb();
        $this->assertNull(notesGetSetting('k', null, $db));
        $this->assertSame('d', notesGetSetting('k', 'd', $db));
        notesSetSetting('k', 'v1', $db);
        notesSetSetting('k', 'v2', $db);
        $this->assertSame('v2', notesGetSetting('k', null, $db));
        notesSetSetting('k', null, $db);
        $this->assertSame('d', notesGetSetting('k', 'd', $db));
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', notesUtcNow());
    }

    public function testSingletonAndReset(): void
    {
        $a = notesGetDb();
        $this->assertSame($a, notesGetDb());
        notesResetDb();
        $this->assertNotSame($a, notesGetDb());
    }

    public function testMigrationsFailWhenDirectoryEmpty(): void
    {
        [$code, , $err] = $this->runPhp($this->writeScript(
            "define('NOTES_MIGRATIONS_DIR', " . var_export($this->tmpDir, true) . ");"
            . "require " . var_export(__DIR__ . '/../../../public/includes/database.php', true) . ";"
            . "try { notesRunMigrations(new PDO('sqlite::memory:')); } catch (RuntimeException \$e) { echo 'caught'; exit(0); } exit(1);"
        ));
        $this->assertSame(0, $code, $err);
    }

    public function testMigrationsFailWhenFileUnreadable(): void
    {
        symlink($this->tmpDir . '/nowhere', $this->tmpDir . '/dangling.sql');
        [$code, $out] = $this->runPhp($this->writeScript(
            "define('NOTES_MIGRATIONS_DIR', " . var_export($this->tmpDir, true) . ");"
            . "require " . var_export(__DIR__ . '/../../../public/includes/database.php', true) . ";"
            . "set_error_handler(fn() => true);"
            . "try { notesRunMigrations(new PDO('sqlite::memory:')); } catch (RuntimeException \$e) { echo 'caught'; exit(0); } exit(1);"
        ));
        $this->assertSame(0, $code);
        $this->assertSame('caught', $out);
        unlink($this->tmpDir . '/dangling.sql');
    }

    public function testConfigDefaultsAndEnvOverrides(): void
    {
        $script = $this->writeScript(
            "require " . var_export(__DIR__ . '/../../../public/includes/config.php', true) . ";"
            . "echo json_encode([NOTES_DB_PATH, NOTES_COMPANION_DB_PATH, NOTES_ASSET_STORAGE_DIR, NOTES_ASSET_MAX_BYTES,"
            . "NOTES_COMPANION_ENABLED, NOTES_COMPANION_NAME, NOTES_SESSION_NAME, NOTES_APP_VERSION]);"
        );
        [$code, $out] = $this->runPhp($script, [], [
            'NOTES_DB_PATH' => '/tmp/a.db',
            'NOTES_COMPANION_DB_PATH' => '/tmp/c.db',
            'NOTES_ASSET_STORAGE_DIR' => '/tmp/assets',
            'NOTES_ASSET_MAX_BYTES' => '1234',
            'NOTES_COMPANION_ENABLED' => 'yes',
            'NOTES_COMPANION_NAME' => 'Helper',
            'NOTES_SESSION_NAME' => 'sess',
        ]);
        $this->assertSame(0, $code);
        $this->assertSame(['/tmp/a.db', '/tmp/c.db', '/tmp/assets', 1234, true, 'Helper', 'sess', '0.1.0'], json_decode($out, true));

        [, $out] = $this->runPhp($script, [], [
            'NOTES_DB_PATH' => '', 'NOTES_COMPANION_DB_PATH' => '', 'NOTES_ASSET_STORAGE_DIR' => '',
            'NOTES_ASSET_MAX_BYTES' => 'abc', 'NOTES_COMPANION_ENABLED' => '',
        ]);
        $d = json_decode($out, true);
        $this->assertStringEndsWith('/db/notes.db', $d[0]);
        $this->assertStringEndsWith('/db/companion.db', $d[1]);
        $this->assertStringEndsWith('/public/uploads/note-assets', $d[2]);
        $this->assertSame(10485760, $d[3]);
        $this->assertFalse($d[4]);
        $this->assertSame('Ask Archivist', $d[5]);
        $this->assertSame('sanctum_notes_session', $d[6]);
    }

    public function testEnvHelpers(): void
    {
        putenv('NOTES_T_BOOL=TRUE');
        $this->assertTrue(notesEnvBool('NOTES_T_BOOL'));
        putenv('NOTES_T_BOOL=no');
        $this->assertFalse(notesEnvBool('NOTES_T_BOOL', true));
        putenv('NOTES_T_BOOL');
        $this->assertTrue(notesEnvBool('NOTES_T_BOOL', true));
        putenv('NOTES_T_INT=42');
        $this->assertSame(42, notesEnvInt('NOTES_T_INT', 1));
        putenv('NOTES_T_INT');
        $this->assertSame(1, notesEnvInt('NOTES_T_INT', 1));
        $this->assertSame('dflt', notesEnv('NOTES_T_UNSET', 'dflt'));
    }

    public function testSecurityHeaders(): void
    {
        $this->assertSame([
            'X-Content-Type-Options: nosniff',
            'X-Frame-Options: SAMEORIGIN',
            'Referrer-Policy: same-origin',
        ], notesSecurityHeaderList());
        $this->assertContains('Cache-Control: no-store', notesSecurityHeaderList(true));
        // CLI: headers_sent() is true once PHPUnit has produced output, otherwise header() is a no-op.
        notesSendSecurityHeaders(true);
        $this->addToAssertionCount(1);
    }

    public function testHealthEndpoint(): void
    {
        [$code, $out] = $this->runApi('health');
        $this->assertSame(0, $code);
        $d = json_decode($out, true);
        $this->assertSame('ok', $d['status']);
        $this->assertSame('sanctum-notes', $d['app']);
        $this->assertSame('0.1.0', $d['version']);
        $this->assertTrue($d['db_ok']);
        $this->assertTrue($d['fts5_ok']);
    }

    public function testHealthEndpointReportsErrorWhenDbUnavailable(): void
    {
        file_put_contents($this->tmpDir . '/blocker', 'x');
        [, $out] = $this->runApi('health', ['NOTES_DB_PATH' => $this->tmpDir . '/blocker/sub/n.db']);
        $d = json_decode($out, true);
        $this->assertSame('error', $d['status']);
        $this->assertFalse($d['db_ok']);
    }

    public function testBootstrapAdminIsIdempotent(): void
    {
        $args = ['--username=admin', '--email=admin@example.com', '--password=secret-pass'];
        [$c1, $o1] = $this->runCli($args);
        $this->assertSame(0, $c1);
        $this->assertStringContainsString('created', $o1);
        [$c2, $o2] = $this->runCli($args);
        $this->assertSame(0, $c2);
        $this->assertStringContainsString('updated', $o2);

        $db = notesOpenDb($this->tmpDir . '/cli.db');
        $this->assertSame(1, (int)$db->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn());
        $nb = $db->query('SELECT slug, name, is_default, is_daily FROM notebooks ORDER BY id')->fetchAll();
        $this->assertCount(2, $nb);
        $this->assertSame(['personal', 'Personal', 1, 0], [$nb[0]['slug'], $nb[0]['name'], (int)$nb[0]['is_default'], (int)$nb[0]['is_daily']]);
        $this->assertSame(['daily-notes', 'Daily Notes', 0, 1], [$nb[1]['slug'], $nb[1]['name'], (int)$nb[1]['is_default'], (int)$nb[1]['is_daily']]);
        $this->assertSame('hey', notesGetSetting('default_skin_slug', null, $db));
        $this->assertSame('#0047ff', notesGetSetting('share_accent', null, $db));
        $this->assertSame('Ask Archivist', notesGetSetting('companion_name', null, $db));

        // Existing settings are not clobbered by a re-run.
        notesSetSetting('share_accent', '#112233', $db);
        $this->runCli($args);
        $this->assertSame('#112233', notesGetSetting('share_accent', null, $db));
    }

    public function testBootstrapAdminInputValidation(): void
    {
        [$code, , $err] = $this->runCli([]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Missing required', $err);

        [$code, , $err] = $this->runCli(['--username=a', '--email=nope', '--password=p']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Invalid email', $err);

        [$code, , $err] = $this->runCli(['--username=a', '--email=a@example.com', '--pass-file=' . $this->tmpDir . '/missing']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Cannot read pass file', $err);

        file_put_contents($this->tmpDir . '/pw', "from-file\n");
        [$code] = $this->runCli(['--username=a', '--email=a@example.com', '--pass-file=' . $this->tmpDir . '/pw']);
        $this->assertSame(0, $code);

        [$code] = $this->runCli([], [
            'NOTES_ADMIN_USERNAME' => 'envadmin', 'NOTES_ADMIN_EMAIL' => 'env@example.com', 'NOTES_ADMIN_PASSWORD' => 'pw',
        ]);
        $this->assertSame(0, $code);
    }

    public function testBootstrapAdminRollsBackOnFailure(): void
    {
        $this->runCli(['--username=a', '--email=a@example.com', '--password=p']);
        $db = notesOpenDb($this->tmpDir . '/cli.db');
        // Break a table the bootstrap writes to (migrations are IF NOT EXISTS, so it stays broken).
        $db->exec('DROP TABLE notebooks');
        $db->exec('CREATE TABLE notebooks (id INTEGER PRIMARY KEY, owner_user_id INTEGER)');
        $db = null;
        [$code, , $err] = $this->runCli(['--username=b', '--email=b@example.com', '--password=p']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Bootstrap failed', $err);
    }

    private function writeScript(string $body): string
    {
        $f = $this->tmpDir . '/s' . bin2hex(random_bytes(3)) . '.php';
        file_put_contents($f, "<?php\n" . $body . "\n");
        return $f;
    }
}
