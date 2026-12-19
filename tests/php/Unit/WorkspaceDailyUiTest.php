<?php

declare(strict_types=1);

namespace SanctumNotes\Tests\Unit;

use PDO;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use SanctumNotes\Tests\TestCase;

#[RunTestsInSeparateProcesses]
final class WorkspaceDailyUiTest extends TestCase
{
    private PDO $db;
    private array $user;
    private array $nb;
    private array $note;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/layout.php';
        require_once __DIR__ . '/../../../public/includes/notebooks.php';
        require_once __DIR__ . '/../../../public/includes/notes.php';
        require_once __DIR__ . '/../../../public/includes/skin.php';
        $GLOBALS['__notes_test_mode'] = true;
        unset($GLOBALS['__notes_layout']);
        $this->db = $this->memDb();
        $GLOBALS['__notes_db'] = $this->db;

        $this->user = notesCreateUser([
            'username' => 'mark',
            'email' => 'mark@example.com',
            'password' => 'CorrectHorseBatteryStaple1!',
            'role' => 'admin',
        ], $this->db);
        $this->db->prepare('UPDATE users SET must_change_password = 0 WHERE id = :id')
            ->execute([':id' => $this->user['id']]);
        $this->user = (array)notesGetUserById((int)$this->user['id'], $this->db);
        $this->nb = notesCreateNotebook(['name' => 'Work'], (int)$this->user['id'], $this->db);
        $this->note = notesCreateNote([
            'title' => 'Alpha Plan',
            'body_md' => "Hello **world** with [[Beta]] and #launch.",
            'notebook_id' => $this->nb['id'],
        ], (int)$this->user['id'], $this->db);

        $_SESSION = ['notes_user_id' => $this->user['id'], 'notes_csrf' => bin2hex(random_bytes(16))];
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/index.php', 'HTTP_HOST' => '127.0.0.1'];
        $_GET = [];
        $_POST = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__notes_test_mode'], $GLOBALS['__notes_layout'], $GLOBALS['__notes_db']);
        $_SESSION = $_SERVER = $_GET = $_POST = [];
        parent::tearDown();
    }

    public function testWorkspaceRendersAllFourSkinsAndNoSplitButton(): void
    {
        foreach (['hey', 'ledger', 'brutalist', 'obsidian'] as $skin) {
            notesSetDefaultSkin($skin, $this->db);
            unset($GLOBALS['__notes_layout']);
            $_GET = ['note' => (string)$this->note['id'], 'pane' => 'editor'];
            ob_start();
            require __DIR__ . '/../../../public/admin/index.php';
            $html = (string)ob_get_clean();

            $this->assertStringContainsString('data-skin-comp="' . $skin . '"', $html);
            $this->assertStringContainsString('/assets/skins/' . $skin . '.css', $html);
            $this->assertStringContainsString('id="note-workspace"', $html);
            $this->assertStringContainsString('id="note-rail"', $html);
            $this->assertStringContainsString('id="note-list"', $html);
            $this->assertStringContainsString('id="note-title"', $html);
            $this->assertStringContainsString('id="note-body"', $html);
            $this->assertStringContainsString('id="btn-mode-write"', $html);
            $this->assertStringContainsString('id="btn-mode-preview"', $html);
            $this->assertStringNotContainsString('btn-mode-split', $html);
            $this->assertStringContainsString('id="cmdk-modal"', $html);
            $this->assertStringContainsString('id="note-drawer"', $html);
            $this->assertStringContainsString('Alpha Plan', $html);
            $this->assertStringContainsString('notes-ui.js', $html);
        }
    }

    public function testWorkspaceNewNoteAndWikilinkMode(): void
    {
        notesSetDefaultSkin('ledger', $this->db);
        $_GET = ['wikilink' => 'Missing Page', 'pane' => 'editor'];
        ob_start();
        require __DIR__ . '/../../../public/admin/index.php';
        $html = (string)ob_get_clean();
        $this->assertStringContainsString('value="Missing Page"', $html);
        $this->assertStringContainsString('data-is-new="1"', $html);
    }

    public function testWorkspaceTrashAndPreviewViews(): void
    {
        $_GET = ['note' => (string)$this->note['id'], 'mode' => 'preview', 'pane' => 'editor'];
        ob_start();
        require __DIR__ . '/../../../public/admin/index.php';
        $html = (string)ob_get_clean();
        $this->assertStringContainsString('data-mode="preview"', $html);
        $this->assertStringContainsString('<strong>world</strong>', $html);

        unset($GLOBALS['__notes_layout']);
        $_GET = ['view' => 'trash', 'pane' => 'list'];
        ob_start();
        require __DIR__ . '/../../../public/admin/index.php';
        $trashHtml = (string)ob_get_clean();
        $this->assertStringContainsString('Trash', $trashHtml);
    }

    public function testDailyNoteRendersNavStripAndQuickAppend(): void
    {
        notesSetDefaultSkin('obsidian', $this->db);
        $_GET = ['date' => '2026-12-19'];
        $_SERVER['REQUEST_URI'] = '/admin/daily.php?date=2026-12-19';
        ob_start();
        require __DIR__ . '/../../../public/admin/daily.php';
        $html = (string)ob_get_clean();

        $this->assertStringContainsString('data-skin-comp="obsidian"', $html);
        $this->assertStringContainsString('/assets/skins/obsidian.css', $html);
        $this->assertStringContainsString('id="note-daily-page"', $html);
        $this->assertStringContainsString('2026-12-18', $html);
        $this->assertStringContainsString('2026-12-20', $html);
        $this->assertStringContainsString('id="daily-append-form"', $html);
        $this->assertStringContainsString('id="btn-mode-write"', $html);
        $this->assertStringContainsString('id="btn-mode-preview"', $html);
        $this->assertStringNotContainsString('btn-mode-split', $html);
        $this->assertStringContainsString('notes-ui.js', $html);
    }

    public function testRenderMarkdownHelperAndScriptSyntax(): void
    {
        require_once __DIR__ . '/../../../public/includes/markdown_render.php';
        $html = notesRenderMarkdown("# Hi\n\n[[Alpha Plan]] and <script>alert(1)</script>", [
            'mode' => 'admin',
            'id_prefix' => 'h-',
            'resolved_map' => ['alpha plan' => (int)$this->note['id']],
        ]);
        $this->assertStringContainsString('<h1', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('Alpha Plan', $html);
        $this->assertStringContainsString('note=' . $this->note['id'], $html);
        $this->assertFileExists(__DIR__ . '/../../../public/api/render-markdown.php');
        $this->assertFileExists(__DIR__ . '/../../../public/assets/js/notes-ui.js');
    }
}
