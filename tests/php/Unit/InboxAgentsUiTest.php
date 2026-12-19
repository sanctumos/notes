<?php

declare(strict_types=1);

namespace SanctumNotes\Tests\Unit;

use PDO;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use SanctumNotes\Tests\TestCase;

#[RunTestsInSeparateProcesses]
final class InboxAgentsUiTest extends TestCase
{
    private PDO $db;
    private array $admin;
    private array $member;
    private array $agent;
    private array $nb;
    private array $note;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/layout.php';
        require_once __DIR__ . '/../../../public/includes/notebooks.php';
        require_once __DIR__ . '/../../../public/includes/notes.php';
        require_once __DIR__ . '/../../../public/includes/skin.php';
        require_once __DIR__ . '/../../../public/includes/agent_policies.php';
        require_once __DIR__ . '/../../../public/includes/proposals.php';

        $GLOBALS['__notes_test_mode'] = true;
        unset($GLOBALS['__notes_layout']);
        $this->db = $this->memDb();
        $GLOBALS['__notes_db'] = $this->db;

        $this->admin = notesCreateUser([
            'username' => 'mark',
            'email' => 'mark@example.com',
            'password' => 'CorrectHorseBatteryStaple1!',
            'role' => 'admin',
        ], $this->db);
        $this->member = notesCreateUser([
            'username' => 'alice',
            'email' => 'alice@example.com',
            'password' => 'CorrectHorseBatteryStaple2!',
            'role' => 'member',
        ], $this->db);
        $this->agent = notesCreateUser([
            'username' => 'archivist',
            'display_name' => 'The Archivist',
            'email' => 'archivist@example.local',
            'account_type' => 'agent',
            'role' => 'member',
        ], $this->db);
        $this->db->exec('UPDATE users SET must_change_password = 0');
        $this->admin = (array)notesGetUserById((int)$this->admin['id'], $this->db);
        $this->member = (array)notesGetUserById((int)$this->member['id'], $this->db);
        $this->agent = (array)notesGetUserById((int)$this->agent['id'], $this->db);

        $this->nb = notesCreateNotebook(['name' => 'Research'], (int)$this->admin['id'], $this->db);
        $this->note = notesCreateNote([
            'title' => 'Target Spec',
            'body_md' => "Line one\nLine two\nLine three",
            'notebook_id' => $this->nb['id'],
        ], (int)$this->admin['id'], $this->db);

        notesSubmitProposal($this->db, $this->agent, [
            'kind' => 'capture',
            'proposed_title' => 'Quick Clip',
            'proposed_body_md' => 'Remember to check the ferry schedule.',
            'target_notebook_id' => $this->nb['id'],
            'rationale' => 'Mentioned on call',
        ]);
        notesSubmitProposal($this->db, $this->agent, [
            'kind' => 'patch',
            'target_note_id' => $this->note['id'],
            'base_version' => $this->note['version'],
            'proposed_body_md' => "Line one\nLine TWO updated\nLine three",
            'rationale' => 'Clarified line two',
        ]);

        $_SESSION = ['notes_user_id' => $this->admin['id'], 'notes_csrf' => bin2hex(random_bytes(16))];
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/inbox.php', 'HTTP_HOST' => '127.0.0.1'];
        $_GET = $_POST = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__notes_test_mode'], $GLOBALS['__notes_layout'], $GLOBALS['__notes_db']);
        $_SESSION = $_SERVER = $_GET = $_POST = [];
        http_response_code(200);
        parent::tearDown();
    }

    private function renderFile(string $rel): string
    {
        unset($GLOBALS['__notes_layout']);
        ob_start();
        try {
            require __DIR__ . '/../../../public/' . $rel;
        } finally {
            $out = (string)ob_get_clean();
        }
        return $out;
    }

    public function testInboxCapturesHasTwoStepBulkDismissAndEditsHasNone(): void
    {
        foreach (['hey', 'ledger', 'brutalist', 'obsidian'] as $skin) {
            notesSetDefaultSkin($skin, $this->db);
            $_GET = ['tab' => 'captures'];
            $capHtml = $this->renderFile('admin/inbox.php');
            $this->assertStringContainsString('data-skin-comp="' . $skin . '"', $capHtml);
            $this->assertStringContainsString('id="inbox-bulk-bar"', $capHtml);
            $this->assertStringContainsString('data-step="idle"', $capHtml);
            $this->assertStringContainsString('note-bulk-check', $capHtml);
            $this->assertStringContainsString('Quick Clip', $capHtml);
            $this->assertStringNotContainsString('btn-bulk-accept', $capHtml);
            $this->assertStringContainsString('inbox-ui.js', $capHtml);
        }

        $_GET = ['tab' => 'edits'];
        $editHtml = $this->renderFile('admin/inbox.php');
        $this->assertStringNotContainsString('id="inbox-bulk-bar"', $editHtml);
        $this->assertStringNotContainsString('note-bulk-check', $editHtml);
        $this->assertStringContainsString('note-diff', $editHtml);
        $this->assertStringContainsString('Line TWO updated', $editHtml);
        $this->assertStringContainsString('Clarified line two', $editHtml);

        $_GET = ['tab' => 'resolved'];
        $resHtml = $this->renderFile('admin/inbox.php');
        $this->assertStringContainsString('No resolved proposals yet.', $resHtml);
    }

    public function testAgentsPageShowsAllFivePoliciesForAdminAndBlocksMember(): void
    {
        $html = $this->renderFile('admin/agents.php');
        $this->assertStringContainsString('The Archivist', $html);
        foreach (notesAgentPolicyLevels() as $meta) {
            $this->assertStringContainsString(htmlspecialchars($meta['label'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), $html);
            $this->assertStringContainsString(htmlspecialchars($meta['sentence'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), $html);
        }

        $_SESSION['notes_user_id'] = $this->member['id'];
        $denied = $this->renderFile('admin/agents.php');
        $this->assertSame(403, http_response_code());
        $this->assertStringContainsString('Admin access required', $denied);
        $this->assertStringNotContainsString('The Archivist', $denied);
    }

    public function testImportExportRendersFormsAndAdminReindex(): void
    {
        $html = $this->renderFile('admin/import-export.php');
        $this->assertStringContainsString('id="import-md-form"', $html);
        $this->assertStringContainsString('/api/export-markdown.php', $html);
        $this->assertStringContainsString('Reindex now', $html);

        $_SESSION['notes_user_id'] = $this->member['id'];
        $memberHtml = $this->renderFile('admin/import-export.php');
        $this->assertStringNotContainsString('Reindex now', $memberHtml);
    }
}
