<?php
declare(strict_types=1);

namespace SanctumNotes\Tests\Unit;

use InvalidArgumentException;
use NotesPageRedirect;
use PDO;
use SanctumNotes\Tests\TestCase;

/** P5-1: skins, resolution chain, contrast, the admin shell and the Settings / login / logout pages. */
final class SkinLayoutTest extends TestCase
{
    private const SKINS = ['hey', 'ledger', 'brutalist', 'obsidian'];

    /** VISUAL-SPEC §13.1–13.3, verbatim (hey, ledger, brutalist, obsidian). */
    private const SPEC_TOKENS = [
        'note-bg-app' => ['#e9edf3', '#faf6ef', '#d8d8d6', '#0a0b0f'],
        'note-bg-surface' => ['#ffffff', '#fffdf8', '#ececea', '#14161c'],
        'note-bg-soft' => ['#ffffff', '#f5f0e6', '#cfcfcf', '#101218'],
        'note-bg-elevated' => ['#ffffff', '#fffdf8', '#f2f2f0', '#1a1d24'],
        'note-bg-input' => ['#ffffff', '#ffffff', '#ffffff', '#0d1117'],
        'note-border-subtle' => ['#000000', 'rgba(26,24,20,.14)', '#000000', 'rgba(242,235,227,.10)'],
        'note-border-strong' => ['#000000', 'rgba(26,24,20,.28)', '#000000', 'rgba(242,235,227,.20)'],
        'note-text-primary' => ['#000000', '#1a1814', '#000000', '#f2ebe3'],
        'note-text-secondary' => ['#111111', '#3d3830', '#111111', '#cfc5b8'],
        'note-text-muted' => ['#444444', '#6b6458', '#333333', '#8f877c'],
        'note-accent' => ['#0047ff', '#1a1814', '#000000', '#e8a838'],
        'note-accent-soft' => ['#e8f0ff', '#efe9dc', '#c8c8c6', 'rgba(232,168,56,.12)'],
        'note-accent-hover' => ['#0036cc', '#000000', '#000000', '#f0b84a'],
        'note-on-accent' => ['#ffffff', '#fffdf8', '#ffffff', '#0a0b0f'],
        'note-shadow-sm' => ['2px 2px 0 rgba(0,0,0,.12)', '0 1px 2px rgba(26,24,20,.08), 0 5px 14px rgba(26,24,20,.05)', 'none', '0 1px 2px rgba(0,0,0,.55), 0 7px 18px rgba(0,0,0,.28)'],
        'note-shadow-md' => ['3px 3px 0 rgba(0,0,0,.14)', '0 2px 4px rgba(26,24,20,.1), 0 8px 20px rgba(26,24,20,.06)', 'none', '0 12px 32px rgba(0,0,0,.55)'],
        'note-radius' => ['12px', '0', '0', '10px'],
        'note-radius-sm' => ['8px', '0', '0', '8px'],
        'note-control-border' => ['#000000', '#8a8173', '#000000', '#7a7268'],
        'note-focus-ring' => ['0 0 0 3px #e8f0ff, 0 0 0 5px #0047ff', '0 0 0 2px #1a1814', 'none', '0 0 0 2px #e8a838'],
        'note-focus-outline' => ['none', 'none', '3px solid #000000', 'none'],
        'note-link' => ['#0047ff', '#2b4c7e', '#0033cc', '#8fb3e8'],
        'note-row-selected-bg' => ['#e8f0ff', '#efe9dc', '#c8c8c6', 'rgba(232,168,56,.12)'],
        'note-mark-bg' => ['#fff1a8', '#f1e2a6', '#ffe500', 'rgba(232,168,56,.30)'],
        'note-code-bg' => ['#f3f5f8', '#f5f0e6', '#dcdcda', '#0d1117'],
        'note-ok' => ['#0a7a3d', '#2f5d3a', '#006b2e', '#6fcf8e'],
        'note-warn' => ['#8a5300', '#7a5600', '#8a3d00', '#e0be7a'],
        'note-danger' => ['#c8102e', '#9b1c1c', '#b00000', '#ff6b6b'],
        'note-capture-rail' => ['#444444', '#6b6458', '#333333', '#8f877c'],
        'note-proposal-rail' => ['#0047ff', '#2b4c7e', '#000000', '#e8a838'],
        'note-diff-add-bg' => ['#e6f4ea', '#e9efe1', '#c9e8d2', '#16291e'],
        'note-diff-add-fg' => ['#0a5c2e', '#2f5d3a', '#004d21', '#8fe0a8'],
        'note-diff-del-bg' => ['#fde8ea', '#f5e4e1', '#f2c9c9', '#2e1719'],
        'note-diff-del-fg' => ['#a10e25', '#8a1a1a', '#8f0000', '#ff9a9a'],
        'note-diff-hunk-bg' => ['var(--note-code-bg)', 'var(--note-code-bg)', 'var(--note-code-bg)', 'var(--note-code-bg)'],
        'note-diff-hunk-fg' => ['var(--note-text-muted)', 'var(--note-text-muted)', 'var(--note-text-muted)', 'var(--note-text-muted)'],
        'note-nb-fill-pct' => ['14%', '12%', '18%', '24%'],
        'note-editor-font' => ['"IBM Plex Sans", system-ui, sans-serif', '"Crimson Pro", Georgia, serif', '"IBM Plex Mono", ui-monospace, monospace', '"Source Sans 3", system-ui, sans-serif'],
        'note-editor-size' => ['1.0625rem', '1.1875rem', '1rem', '1.0625rem'],
        'note-editor-leading' => ['1.65', '1.6', '1.6', '1.65'],
        'note-mono' => ['"IBM Plex Mono", ui-monospace, monospace', '"IBM Plex Mono", ui-monospace, monospace', '"IBM Plex Mono", ui-monospace, monospace', '"IBM Plex Mono", ui-monospace, monospace'],
        'note-nb-1' => ['#0047ff', '#2b4c7e', '#0033cc', '#8fb3e8'],
        'note-nb-2' => ['#d1242f', '#7a2840', '#d40000', '#e8949a'],
        'note-nb-3' => ['#16804f', '#4a6b3a', '#007a33', '#8fcfa6'],
        'note-nb-4' => ['#b35c00', '#8a6200', '#b34700', '#e0be7a'],
        'note-nb-5' => ['#6e3ad6', '#6b3a5e', '#7a00cc', '#b9a2e3'],
        'note-nb-6' => ['#00777a', '#4a5866', '#006b75', '#86c9c4'],
    ];

    private PDO $db;
    private string $publicDir;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/layout.php';
        $GLOBALS['__notes_test_mode'] = true;
        $_SESSION = [];
        $_SERVER = ['REQUEST_METHOD' => 'GET'];
        $_GET = $_POST = [];
        unset($GLOBALS['__notes_layout']);
        $this->db = $this->memDb();
        $GLOBALS['__notes_db'] = $this->db;
        $this->publicDir = (string)realpath(__DIR__ . '/../../../public');
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__notes_test_mode'], $GLOBALS['__notes_layout']);
        $_SESSION = [];
        $_SERVER = [];
        $_GET = $_POST = [];
        parent::tearDown();
    }

    private function user(string $name = 'alice', array $extra = []): array
    {
        return notesCreateUser(array_merge(['username' => $name, 'email' => "$name@example.com", 'password' => 'password-123'], $extra), $this->db);
    }

    private function admin(string $name = 'root', array $extra = []): array
    {
        return $this->user($name, ['role' => 'admin'] + $extra);
    }

    private function norm(string $v): string
    {
        $v = strtolower((string)preg_replace('/\s+/', '', $v));
        return (string)preg_replace('/(?<![\d.])0\.(\d)/', '.$1', $v);
    }

    private function render(callable $fn): string
    {
        ob_start();
        try {
            $fn();
        } finally {
            $out = (string)ob_get_clean();
        }
        return $out;
    }

    /** @return array{0:string,1:?NotesPageRedirect} */
    private function page(string $file, string $method = 'GET', array $get = [], array $post = []): array
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = '/' . $file . ($get ? '?' . http_build_query($get) : '');
        $_GET = $get;
        $_POST = $post;
        unset($GLOBALS['__notes_layout']);
        $redirect = null;
        ob_start();
        try {
            include $this->publicDir . '/' . $file;
        } catch (NotesPageRedirect $r) {
            $redirect = $r;
        } finally {
            $out = (string)ob_get_clean();
        }
        return [$out, $redirect];
    }

    private function signIn(array $user): void
    {
        $_SESSION['notes_user_id'] = $user['id'];
    }

    private function contextFrom(string $html): array
    {
        $this->assertSame(1, preg_match("/<main id=\"note-main\"[^>]*data-companion-context='([^']*)'/", $html, $m));
        $ctx = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
        $this->assertIsArray($ctx);
        return $ctx;
    }

    // ------------------------------------------------------------ catalog & resolver

    public function testCatalogHasExactlyTheFourSanctumSkins(): void
    {
        $cat = notesSkinCatalog();
        $this->assertSame(self::SKINS, array_keys($cat));
        $this->assertSame(self::SKINS, notesSkinSlugs());
        $this->assertSame(['HEY Bold', 'Ledger & Ink', 'Brutalist Signal', 'Obsidian Focus'], array_column($cat, 'label'));
        $this->assertSame(['light', 'light', 'light', 'dark'], array_column($cat, 'theme'));
        $this->assertSame(['navbar-light', 'navbar-light', 'navbar-light', ''], array_column($cat, 'navbar'));
        foreach ($cat as $slug => $meta) {
            $this->assertSame($slug, $meta['slug']);
            $this->assertStringStartsWith('https://fonts.googleapis.com/css2?', $meta['fonts_href']);
            $this->assertStringContainsString('IBM+Plex+Mono', $meta['fonts_href'], 'every skin needs --note-mono');
        }
        $this->assertStringContainsString('Source+Sans+3', $cat['obsidian']['fonts_href']);
        $this->assertStringContainsString('Crimson+Pro', $cat['ledger']['fonts_href']);
    }

    public function testNormalizeMetaLabelAndTheme(): void
    {
        $this->assertSame('ledger', notesSkinNormalizeSlug('  LEDGER '));
        $this->assertNull(notesSkinNormalizeSlug('neon'));
        $this->assertNull(notesSkinNormalizeSlug(''));
        $this->assertNull(notesSkinNormalizeSlug(['hey']));
        $this->assertNull(notesSkinNormalizeSlug(null));
        $this->assertSame('hey', notesSkinMeta('nope')['slug'], 'unknown slugs give the default entry');
        $this->assertSame('Obsidian Focus', notesSkinLabel('obsidian'));
        $this->assertSame('dark', notesSkinBootstrapTheme('obsidian'));
        foreach (['hey', 'ledger', 'brutalist', 'bogus'] as $s) {
            $this->assertSame('light', notesSkinBootstrapTheme($s));
        }
        $this->assertSame('/assets/skins/brutalist.css?v=1', notesSkinStylesheetHref('brutalist'));
        $this->assertSame('/assets/skins/hey.css?v=1', notesSkinStylesheetHref('x'));
        $this->assertStringEndsWith('/assets/skins/obsidian.css', notesSkinCssPath('obsidian'));
    }

    public function testResolutionChainAndPreviewIsAdminOnly(): void
    {
        $member = $this->user('mem', ['skin_slug' => 'ledger']);
        $admin = $this->admin('adm', ['skin_slug' => 'brutalist']);
        $agent = notesCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent', 'skin_slug' => 'ledger'], $this->db);

        // 1. ?preview_skin= wins for admins only, and an unknown preview falls through.
        $this->assertSame('obsidian', notesResolveSkin($admin, ['preview_skin' => 'obsidian'], $this->db));
        $this->assertSame('brutalist', notesResolveSkin($admin, ['preview_skin' => 'neon'], $this->db));
        $this->assertSame('ledger', notesResolveSkin($member, ['preview_skin' => 'obsidian'], $this->db), 'members cannot preview');
        $this->assertSame('ledger', notesResolveSkin($agent, ['preview_skin' => 'obsidian'], $this->db), 'agents cannot preview');
        $this->assertFalse(notesSkinCanPreview(null));
        $this->assertFalse(notesSkinCanPreview(['role' => 'admin', 'account_type' => 'human', 'status' => 'disabled']));
        $this->assertTrue(notesSkinCanPreview($admin));

        // 2. users.skin_slug, 3. app_settings default, 4. hey.
        $this->assertSame('hey', notesResolveSkin(null, [], $this->db));
        notesSetSetting('default_skin_slug', 'obsidian', $this->db);
        $this->assertSame('obsidian', notesResolveSkin(null, [], $this->db));
        $this->assertSame('obsidian', notesResolveSkin($this->user('plain'), [], $this->db));
        $this->assertSame('ledger', notesResolveSkin($member, [], $this->db));
        $this->assertSame('obsidian', notesResolveSkin(['skin_slug' => 'retro'], [], $this->db), 'unknown user skin falls through');
        notesSetSetting('default_skin_slug', 'vaporwave', $this->db);
        $this->assertSame('hey', notesResolveSkin(null, [], $this->db), 'unknown default falls through to hey');

        // $_GET is the default query, and the preview is never persisted.
        $_GET = ['preview_skin' => 'ledger'];
        $this->assertSame('ledger', notesResolveSkin($admin, null, $this->db));
        $this->assertSame('brutalist', notesGetUserById($admin['id'], $this->db)['skin_slug']);
    }

    public function testDefaultAndUserSkinPersistence(): void
    {
        $this->assertSame('hey', notesGetDefaultSkin($this->db));
        $this->assertSame('ledger', notesSetDefaultSkin(' Ledger ', $this->db));
        $this->assertSame('ledger', notesGetDefaultSkin($this->db));
        try {
            notesSetDefaultSkin('neon', $this->db);
            $this->fail('unknown default accepted');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Unknown skin.', $e->getMessage());
        }

        $u = $this->user();
        $this->assertSame('obsidian', notesSaveUserSkin($u['id'], 'obsidian', $this->db));
        $this->assertSame('obsidian', notesGetUserById($u['id'], $this->db)['skin_slug']);
        $this->assertNull(notesSaveUserSkin($u['id'], '', $this->db));
        $this->assertNull(notesGetUserById($u['id'], $this->db)['skin_slug']);
        $this->assertNull(notesSaveUserSkin($u['id'], null, $this->db));
        $this->expectException(InvalidArgumentException::class);
        notesSaveUserSkin($u['id'], 'neon', $this->db);
    }

    public function testSaveUserSkinRejectsMissingUser(): void
    {
        $this->expectExceptionMessage('User not found.');
        notesSaveUserSkin(999, 'hey', $this->db);
    }

    // ------------------------------------------------------------ colour maths

    public function testContrastRatioMath(): void
    {
        $this->assertEqualsWithDelta(21.0, notesHexContrastRatio('#000000', '#ffffff'), 0.001);
        $this->assertEqualsWithDelta(21.0, notesHexContrastRatio('#fff', '000'), 0.001, 'order and shorthand do not matter');
        $this->assertEqualsWithDelta(1.0, notesHexContrastRatio('#777777', '#777777'), 0.0001);
        $this->assertSame(6.28, round(notesHexContrastRatio('#0047ff', '#ffffff'), 2));
        $this->assertSame(8.69, round(notesHexContrastRatio('#e8a838', '#14161c'), 2), 'obsidian solid gold ring (Δ Calendar)');
        $this->assertLessThan(3.0, notesHexContrastRatio(notesCompositeOver('rgba(232,168,56,.35)', '#14161c'), '#14161c'), 'Calendar ring fails, hence Δ');

        $this->assertSame('#aabbcc', notesNormalizeHex('ABC'));
        $this->assertSame('#0047ff', notesNormalizeHex(' #0047FF '));
        $this->assertNull(notesNormalizeHex('#12345'));
        $this->assertNull(notesNormalizeHex('blue'));
        $this->assertSame([0, 71, 255], notesHexToRgb('#0047ff'));
        $this->assertSame('#ff0000', notesRgbToHex([300, -5, 0.2]));
        $this->assertSame('#dbe5ff', notesMixHex('#0047ff', 14, '#ffffff'), '§13.4 hey nb-1 tint');
        $this->assertSame('#ffffff', notesMixHex('#000000', -10, '#ffffff'));
        $this->assertSame('#2d281f', notesCompositeOver('rgba(232,168,56,.12)', '#14161c'), '§13.2 obsidian row-selected-bg');
        $this->assertSame('#102030', notesCompositeOver('rgb(16, 32, 48)', '#ffffff'));
        $this->assertSame('#abcdef', notesCompositeOver('#ABCDEF', '#000000'));
        $this->assertSame('#e8a838', notesFocusRingColor('0 0 0 2px #E8A838'));
        $this->assertSame('#0047ff', notesFocusRingColor('0 0 0 3px #e8f0ff, 0 0 0 5px #0047ff'));
        $this->assertSame('#000000', notesFocusRingColor('3px solid #000'));
        $this->assertNull(notesFocusRingColor('none'));

        $this->expectException(InvalidArgumentException::class);
        notesHexContrastRatio('#zzzzzz', '#ffffff');
    }

    public function testCompositeRejectsUnsupportedColour(): void
    {
        $this->expectExceptionMessage('Unsupported colour: hsl(0 0% 0%)');
        notesCompositeOver('hsl(0 0% 0%)', '#ffffff');
    }

    public function testShareAccentValidation(): void
    {
        $this->assertSame('#0047ff', notesGetShareAccent($this->db), 'default');
        $this->assertSame('#123456', notesSetShareAccent('123456', $this->db));
        $this->assertSame('#123456', notesGetShareAccent($this->db));
        $this->assertSame('#0047ff', notesValidateShareAccent('#0047FF'));

        foreach (['#ffff00' => '1.07:1', '#e8a838' => 'at least 4.5:1'] as $bad => $msg) {
            try {
                notesSetShareAccent($bad, $this->db);
                $this->fail("$bad accepted");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($msg, $e->getMessage());
            }
        }
        try {
            notesSetShareAccent('red', $this->db);
            $this->fail('non-hex accepted');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('hex colour', $e->getMessage());
        }
        $this->assertSame('#123456', notesGetShareAccent($this->db), 'rejected saves do not persist');

        // A low-contrast or garbage value written behind the validator's back is never served.
        notesSetSetting('share_accent', '#fafafa', $this->db);
        $this->assertSame('#0047ff', notesGetShareAccent($this->db));
        notesSetSetting('share_accent', 'javascript:alert(1)', $this->db);
        $this->assertSame('#0047ff', notesGetShareAccent($this->db));
    }

    // ------------------------------------------------------------ skin files

    public function testSkinFilesDeclareExactSpecTokens(): void
    {
        foreach (self::SKINS as $i => $slug) {
            $tokens = notesSkinTokens($slug);
            foreach (self::SPEC_TOKENS as $name => $values) {
                $this->assertArrayHasKey($name, $tokens, "$slug misses --$name");
                $this->assertSame($this->norm($values[$i]), $this->norm($tokens[$name]), "$slug --$name");
            }
            $css = (string)file_get_contents(notesSkinCssPath($slug));
            $this->assertStringContainsString('html[data-skin-comp="' . $slug . '"]', $css);
            // Every rule is scoped to its own skin.
            preg_match_all('/^([^\s\/*@}][^{]*)\{/m', $css, $m);
            foreach ($m[1] as $selector) {
                foreach (explode(',', $selector) as $part) {
                    $this->assertStringStartsWith('html[data-skin-comp="' . $slug . '"]', trim($part), "$slug: unscoped selector $part");
                }
            }
        }
        $this->assertSame([], notesSkinTokens('hey', $this->tmpDir), 'missing file gives no tokens');
        $this->assertSame(['note-a' => '1'], notesParseCssTokens('/* --note-b: 2 */ :root{--note-a: 1; --note-a: 9;}'));
    }

    public function testContrastAuditPassesEveryRowAndMatchesSpec(): void
    {
        $this->assertSame([], notesContrastAuditFailures());
        $rows = [];
        foreach (self::SKINS as $slug) {
            foreach (notesSkinContrastRows(notesSkinTokens($slug)) as $r) {
                $rows[$slug][$r['pair']] = $r['ratio'];
                $this->assertTrue($r['ok']);
            }
        }
        // Spot-check §13.4 rows, including each table's worst case.
        $this->assertSame(4.76, $rows['obsidian']['text-muted / bg-elevated']);
        $this->assertSame(8.69, $rows['obsidian']['focus-ring / bg-surface']);
        $this->assertSame(17.75, $rows['brutalist']['focus-ring / bg-surface']);
        $this->assertSame(6.28, $rows['hey']['focus-ring / bg-surface']);
        $this->assertSame(3.38, $rows['ledger']['control-border / bg-soft']);
        $this->assertSame(3.56, $rows['obsidian']['control-border / bg-elevated']);
        $this->assertSame(6.45, $rows['brutalist']['diff-del-fg / diff-del-bg']);
        $this->assertSame(9.78, $rows['obsidian']['diff-add-fg / diff-add-bg']);
        $this->assertSame(12.38, $rows['obsidian']['text-primary / row-selected-bg']);
        $this->assertSame(8.14, $rows['obsidian']['text-primary / mark-bg']);
        $this->assertSame(7.38, $rows['brutalist']['on-accent / danger']);
        $this->assertSame(4.63, $rows['brutalist']['nb-3 dot / bg-surface']);
        $this->assertSame(16.66, $rows['hey']['text-primary / nb-1 tint']);
        $this->assertSame(8.93, $rows['obsidian']['text-primary / nb-4 tint']);
        $this->assertCount(46, $rows['hey']);
    }

    public function testContrastAuditReportsFailures(): void
    {
        $dir = $this->tmpDir;
        foreach (self::SKINS as $slug) {
            copy(notesSkinCssPath($slug), "$dir/$slug.css");
        }
        // Make ledger's muted text too light, and break obsidian's tokens entirely.
        file_put_contents("$dir/ledger.css", str_replace('--note-text-muted: #6b6458', '--note-text-muted: #c0bbb0', (string)file_get_contents("$dir/ledger.css")));
        file_put_contents("$dir/obsidian.css", 'html[data-skin-comp="obsidian"]{--note-bg-surface: hsl(0 0% 0%);}');
        file_put_contents("$dir/share.css", ':root{--share-accent:#ffff00;--share-bg:#f6f7f9;--share-surface:#ffffff;--share-text:#111418;--share-muted:#5b6470;--share-code-bg:#f3f4f6;}');

        $fails = notesContrastAuditFailures($dir, "$dir/share.css");
        $bySkin = [];
        foreach ($fails as $f) {
            $bySkin[$f['skin']][] = $f['pair'];
        }
        $this->assertSame(['ledger', 'obsidian', 'share'], array_keys($bySkin));
        $this->assertContains('text-muted / bg-surface', $bySkin['ledger']);
        $this->assertStringStartsWith('tokens: Unsupported colour', $bySkin['obsidian'][0]);
        $this->assertSame(['share-accent / share-surface', 'share-accent / share-bg'], $bySkin['share']);

        file_put_contents("$dir/share-ok.css", ':root{--share-accent:#0047ff;--share-bg:#f6f7f9;--share-surface:#ffffff;--share-text:#111418;--share-muted:#5b6470;--share-code-bg:#f3f4f6;}');
        $this->assertSame([], notesContrastAuditFailures(null, "$dir/share-ok.css"));
        file_put_contents("$dir/share-bad.css", ':root{--share-text:#111418;}');
        $this->assertCount(7, notesContrastAuditFailures(null, "$dir/share-bad.css"), 'missing share tokens fail');
    }

    public function testSkinAndBaseCssGuardrails(): void
    {
        $css = static fn(string $slug): string => (string)file_get_contents(notesSkinCssPath($slug));

        // Brutalist: IBM Plex Mono prose; uppercase only on the page title and rail headings; no shadows.
        $brutal = $css('brutalist');
        $this->assertMatchesRegularExpression('/#note-body,[^{]*\{[^}]*font-family:\s*var\(--note-editor-font\)/s', $brutal);
        preg_match_all('/([^{}]+)\{[^}]*text-transform:\s*uppercase/', $brutal, $m);
        $this->assertCount(2, $m[1]);
        $this->assertStringContainsString('.page-header__title', $m[1][0]);
        $this->assertStringContainsString('.note-rail__heading', $m[1][1]);
        $this->assertStringNotContainsString('box-shadow: var', $brutal);

        // Obsidian: controls rely on --note-control-border; gold never signals alarm.
        $obs = $css('obsidian');
        $this->assertMatchesRegularExpression('/\.form-control,[^{]*\{[^}]*border-color:\s*var\(--note-control-border\)/s', $obs);
        $this->assertStringContainsString('[data-attention="1"]::after {' . "\n" . '    background: var(--note-danger)', $obs);

        // HEY: stamp frames never land on list rows or diff lines.
        $this->assertMatchesRegularExpression('/\.note-row,\s*html\[data-skin-comp="hey"\] \.note-diff__line \{\s*box-shadow: none;/', $css('hey'));

        // notes.css: tokens only (no hard-coded colours), the overlay rule, geometry and breakpoints.
        $base = (string)file_get_contents($this->publicDir . '/assets/css/notes.css');
        $code = (string)preg_replace('#/\*.*?\*/#s', '', $base);
        $this->assertDoesNotMatchRegularExpression('/#[0-9a-f]{3,8}\b|rgba?\(|hsla?\(/i', $code, 'component CSS must only use --note-* tokens');
        $this->assertStringContainsString('body[data-note-overlay="open"] .note-companion-bubble { display: none; }', $base);
        foreach (['--note-rail-w: 220px', '--note-strip-w: 44px', '--note-list-w: 280px', '--note-list-w: 260px', '--note-editor-measure: 68ch',
                  '--note-drawer-w: 420px', '--note-bottom-bar-h: 56px', '@media (min-width: 768px)', '@media (min-width: 992px)',
                  '@media (min-width: 1200px)', '@media (max-width: 767.98px)', 'prefers-reduced-motion: reduce',
                  '#inbox-bulk-bar[data-step="idle"]', '.note-diff__line[data-op="add"]::before', '.note-diff__line[data-op="del"]::before',
                  'max-width: var(--note-editor-measure)', 'width: min(640px, calc(100vw - 32px))', 'border-left: 2px solid var(--note-border-strong)'] as $needle) {
            $this->assertStringContainsString($needle, $base);
        }
        $this->assertStringContainsString('content: "+"', $base);
        $this->assertStringContainsString('content: "\2212"', $base);
    }

    // ------------------------------------------------------------ layout helpers

    public function testEscapingRedirectAndSafeNext(): void
    {
        $this->assertSame('&lt;a href=&quot;x&quot;&gt;&#039;', notesE('<a href="x">\''));
        try {
            notesRedirect('/admin/x.php', 303);
            $this->fail('no redirect');
        } catch (NotesPageRedirect $r) {
            $this->assertSame('/admin/x.php', $r->location);
            $this->assertSame(303, $r->status);
        }
        $this->assertSame('/admin/settings.php?tab=share', notesSafeNextPath('/admin/settings.php?tab=share'));
        foreach (['', 'https://evil.example', '//evil.example', '/\\evil', "/a\nb", null, ['x'], 'admin'] as $bad) {
            $this->assertSame('/admin/index.php', notesSafeNextPath($bad));
        }
        $this->assertSame('/x', notesSafeNextPath(null, '/x'));
        notesSendPageHeaders(); // no-op in test mode
        $this->assertTrue(notesIsAdmin(['role' => 'admin', 'account_type' => 'human']));
        $this->assertFalse(notesIsAdmin(['role' => 'member', 'account_type' => 'human']));
        $this->assertFalse(notesIsAdmin(null));
    }

    public function testRequirePageGuards(): void
    {
        $_SERVER['REQUEST_URI'] = '/admin/settings.php?tab=share';
        try {
            notesRequirePage($this->db);
            $this->fail('anonymous allowed');
        } catch (NotesPageRedirect $r) {
            $this->assertSame('/admin/login.php?next=' . rawurlencode('/admin/settings.php?tab=share'), $r->location);
        }

        $agent = notesCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent'], $this->db);
        $this->signIn($agent);
        try {
            notesRequirePage($this->db);
            $this->fail('agent allowed');
        } catch (NotesPageRedirect $r) {
            $this->assertStringStartsWith('/admin/login.php?next=', $r->location);
        }

        $forced = $this->user('forced', ['must_change_password' => true]);
        $this->signIn($forced);
        try {
            notesRequirePage($this->db);
            $this->fail('must_change_password ignored');
        } catch (NotesPageRedirect $r) {
            $this->assertSame('/admin/login.php?step=change-password', $r->location);
        }

        $u = $this->user();
        $this->signIn($u);
        $this->assertSame($u['id'], notesRequirePage($this->db)['id']);
    }

    public function testFlashesAndCsrfField(): void
    {
        $this->assertSame([], notesTakeFlashes());
        notesFlash('success', 'Saved.');
        notesFlash('bogus', '<b>x</b>');
        $html = $this->render(fn() => notesRenderFlashes());
        $this->assertStringContainsString('<div class="alert alert-success note-alert" role="status">Saved.</div>', $html);
        $this->assertStringContainsString('<div class="alert alert-info note-alert" role="status">&lt;b&gt;x&lt;/b&gt;</div>', $html);
        $this->assertSame([], notesTakeFlashes());
        $this->assertSame('', $this->render(fn() => notesRenderFlashes()));
        $this->assertSame('<input type="hidden" name="csrf_token" value="' . notesCsrfToken() . '">', notesCsrfField());
    }

    public function testNavItemsAreOptionBWithoutToday(): void
    {
        $items = notesNavItems();
        $this->assertSame(['Notes', 'Inbox', 'Agents', 'Settings'], array_column($items, 'label'));
        $this->assertSame(['/admin/index.php', '/admin/inbox.php', '/admin/agents.php', '/admin/settings.php'], array_column($items, 'href'));
        $this->assertNotContains('Today', array_column($items, 'label'));
        $map = ['notes' => 'notes', 'daily' => 'notes', 'inbox' => 'inbox', 'agents' => 'agents', 'settings' => 'settings',
                'import-export' => 'settings', 'companion' => null, 'login' => null];
        foreach ($map as $page => $key) {
            $this->assertSame($key, notesNavKeyForPage($page), $page);
        }
    }

    public function testCompanionNameAndContext(): void
    {
        $this->assertSame('Archivist', notesCompanionName('Ask Archivist'));
        $this->assertSame('Archivist', notesCompanionName('Archivist'));
        $this->assertSame('Sage', notesCompanionName('  ask   Sage '));
        $this->assertSame('Archivist', notesCompanionName(''));
        $this->assertSame('Ask Sage', notesCompanionLabel('Sage'));
        $this->assertSame('Ask Archivist', notesCompanionLabel(), 'config default');

        $keys = ['page', 'note_id', 'note_version', 'notebook_id', 'tag', 'daily_date', 'focused_proposal_id'];
        $empty = notesCompanionContext([]);
        $this->assertSame($keys, array_keys($empty));
        $this->assertSame(array_fill_keys($keys, null), $empty);

        $ctx = notesCompanionContext(['page' => 'daily', 'note_id' => '42', 'note_version' => 14, 'notebook_id' => 3, 'tag' => ' fts ',
            'daily_date' => '2026-12-18', 'focused_proposal_id' => 7, 'body' => 'never included']);
        $this->assertSame(['page' => 'daily', 'note_id' => 42, 'note_version' => 14, 'notebook_id' => 3, 'tag' => 'fts',
            'daily_date' => '2026-12-18', 'focused_proposal_id' => 7], $ctx);

        $bad = notesCompanionContext(['page' => 'graph', 'note_id' => -1, 'note_version' => '1e3', 'notebook_id' => 0, 'tag' => ' ',
            'daily_date' => '2026-02-30', 'focused_proposal_id' => 1.5]);
        $this->assertSame(array_fill_keys($keys, null), $bad);
        foreach (NOTES_CONTEXT_PAGES as $p) {
            $this->assertSame($p, notesCompanionContext(['page' => $p])['page']);
        }
        $attr = notesCompanionContextAttr(['page' => 'notes', 'tag' => "it's <x>"]);
        $this->assertStringNotContainsString("'", $attr);
        $this->assertStringNotContainsString('<', $attr);
        $this->assertSame("it's <x>", json_decode(html_entity_decode($attr, ENT_QUOTES), true)['tag']);
    }

    public function testInboxCounts(): void
    {
        $this->assertSame(['pending' => 0, 'captures' => 0, 'edits' => 0], notesInboxCounts($this->db));
        $agent = notesCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent'], $this->db);
        $ins = $this->db->prepare("INSERT INTO proposals (proposal_type, status, created_by_user_id, created_at, updated_at) VALUES (:t, :s, :u, 'x', 'x')");
        foreach ([['capture', 'pending'], ['capture', 'pending'], ['patch', 'pending'], ['append', 'dismissed'], ['summarize', 'pending']] as [$t, $s]) {
            $ins->execute([':t' => $t, ':s' => $s, ':u' => $agent['id']]);
        }
        $this->assertSame(['pending' => 4, 'captures' => 2, 'edits' => 2], notesInboxCounts($this->db));
        $this->assertSame(['pending' => 0, 'captures' => 0, 'edits' => 0], notesInboxCounts(new PDO('sqlite::memory:')), 'no proposals table yet');
        $this->assertSame(['pending' => 4, 'captures' => 2, 'edits' => 2], notesInboxCounts(), 'default connection');
    }

    // ------------------------------------------------------------ rendering

    public function testRenderHeaderAttributesAcrossSkins(): void
    {
        $u = $this->user();
        foreach (self::SKINS as $slug) {
            $html = $this->render(fn() => notesRenderHeader('Settings', 'settings', $u, ['skin' => $slug, 'db' => $this->db]));
            $theme = $slug === 'obsidian' ? 'dark' : 'light';
            $this->assertStringContainsString('<html lang="en" data-bs-theme="' . $theme . '" data-skin-comp="' . $slug . '">', $html);
            $this->assertMatchesRegularExpression('/<body class="note-app[^"]*" data-note-overlay="closed"/', $html);
            $this->assertStringContainsString('href="/assets/skins/' . $slug . '.css?v=1"', $html);
            $this->assertStringContainsString('href="/assets/css/notes.css?v=1"', $html);
            $this->assertStringContainsString(notesE(notesSkinMeta($slug)['fonts_href']), $html);
            foreach (array_diff(self::SKINS, [$slug]) as $other) {
                $this->assertStringNotContainsString('/assets/skins/' . $other . '.css', $html);
            }
            $nav = $slug === 'obsidian' ? 'navbar navbar-expand note-navbar' : 'navbar navbar-expand navbar-light note-navbar';
            $this->assertStringContainsString('<nav class="' . $nav . '" aria-label="Main">', $html);
            $this->assertStringContainsString('<title>Settings · Notes</title>', $html);
            $ctx = $this->contextFrom($html);
            $this->assertSame(['page', 'note_id', 'note_version', 'notebook_id', 'tag', 'daily_date', 'focused_proposal_id'], array_keys($ctx));
            $this->assertSame('settings', $ctx['page']);
        }

        // The resolved skin (admin preview) drives the attributes when no skin is forced.
        $admin = $this->admin();
        $html = $this->render(fn() => notesRenderHeader('Notes', 'notes', $admin, ['query' => ['preview_skin' => 'obsidian'], 'db' => $this->db]));
        $this->assertStringContainsString('data-bs-theme="dark" data-skin-comp="obsidian"', $html);
        $this->assertStringContainsString('<title>Notes · Notes</title>', $html);
    }

    public function testTopNavBadgeAndActiveItem(): void
    {
        $u = $this->user('dana', ['display_name' => 'Dana <D>']);
        $html = $this->render(fn() => notesRenderHeader('Today', 'daily', $u, ['db' => $this->db, 'context' => ['daily_date' => '2026-12-18', 'note_id' => 5]]));
        preg_match_all('/data-nav="([a-z]+)"/', $html, $m);
        $this->assertSame(['notes', 'inbox', 'agents', 'settings'], $m[1], 'exactly 3 items + Settings, in order');
        $this->assertStringNotContainsString('data-nav="today"', $html);
        $this->assertMatchesRegularExpression('#<a class="nav-link active" href="/admin/index.php" aria-current="page" data-nav="notes">Notes</a>#', $html);
        $this->assertSame(1, substr_count($html, 'aria-current="page"'));
        $this->assertStringContainsString('<span class="badge rounded-pill note-nav-badge" data-inbox-badge hidden></span>', $html, 'hidden at 0, never "0"');
        $this->assertStringContainsString('<span aria-hidden="true">⚙</span> Settings', $html);
        $this->assertStringContainsString('Dana &lt;D&gt;', $html);
        $this->assertStringContainsString('action="/admin/logout.php"', $html);
        $this->assertStringContainsString('<span class="note-navbar__title" aria-hidden="true">Today</span>', $html);
        $ctx = $this->contextFrom($html);
        $this->assertSame(['daily', 5, '2026-12-18'], [$ctx['page'], $ctx['note_id'], $ctx['daily_date']]);

        $html = $this->render(fn() => notesRenderHeader('Import / Export', 'import-export', $u, ['inbox_counts' => ['pending' => 4, 'captures' => 3, 'edits' => 1]]));
        $this->assertStringContainsString('<span class="badge rounded-pill note-nav-badge" data-inbox-badge aria-label="4 pending">4</span>', $html);
        $this->assertStringContainsString('class="nav-link active" href="/admin/settings.php" aria-current="page" data-nav="settings"', $html);
        $this->assertSame('import-export', $this->contextFrom($html)['page']);
        $this->assertSame('<span class="badge rounded-pill note-nav-badge" data-inbox-badge hidden></span>', notesInboxBadge(-3));
    }

    public function testLoginVariantHasNoChrome(): void
    {
        notesFlash('success', 'Bye.');
        $html = $this->render(function (): void {
            notesRenderHeader('', 'login', [], ['show_nav' => false, 'body_class' => 'note-login-page']);
            notesRenderFooter(['chrome' => false]);
        });
        $this->assertStringContainsString('<title>Sanctum Notes</title>', $html);
        $this->assertStringContainsString('class="note-app note-app--no-bottom-bar note-login-page"', $html);
        $this->assertStringNotContainsString('note-navbar', $html);
        $this->assertStringNotContainsString('id="note-drawer"', $html);
        $this->assertStringNotContainsString('id="note-bottom-bar"', $html);
        $this->assertStringContainsString('Bye.', $html);
        $this->assertNull($this->contextFrom($html)['page']);
        $this->assertStringContainsString('data-skin-comp="hey"', $html, 'site default skin on login');
    }

    public function testSettingsTabs(): void
    {
        $tabs = notesSettingsTabs();
        $this->assertSame(['Appearance', 'Share Links', 'Webhooks', 'Import / Export'], array_column($tabs, 'label'));
        $this->assertSame(['/admin/settings.php?tab=appearance', '/admin/settings.php?tab=share', '/admin/settings.php?tab=webhooks', '/admin/import-export.php'], array_column($tabs, 'href'));
        foreach (['appearance', 'share', 'webhooks', 'import-export'] as $active) {
            $html = $this->render(fn() => notesRenderSettingsTabs($active));
            $this->assertStringContainsString('<ul class="nav nav-tabs note-settings-tabs">', $html);
            $this->assertSame(4, substr_count($html, '<a class="nav-link'));
            $this->assertSame(1, substr_count($html, 'aria-current="page"'));
            $this->assertMatchesRegularExpression('/<a class="nav-link active" href="[^"]+" aria-current="page" data-tab="' . $active . '">/', $html);
        }
        $this->assertSame(0, substr_count($this->render(fn() => notesRenderSettingsTabs('nope')), 'aria-current'));
    }

    public function testFooterDrawerBottomBarAndCompanionInclude(): void
    {
        $u = $this->user();
        $render = function (string $page, array $ctx = [], array $footer = [], array $header = []): string {
            return $this->render(function () use ($page, $ctx, $footer, $header): void {
                notesRenderHeader('T', $page, $GLOBALS['__test_user'], $header + ['context' => $ctx, 'db' => $this->db]);
                notesRenderFooter($footer + ['companion_include' => $this->tmpDir . '/_ask_companion.php']);
            });
        };
        $GLOBALS['__test_user'] = $u;
        try {
            // No open note: Backlinks/History aria-disabled; drawer opens on the companion tab.
            $html = $render('settings', [], ['scripts' => ['/assets/js/x.js?a=1&b=2']]);
            $this->assertSame(1, substr_count($html, 'id="note-drawer"'));
            $this->assertStringContainsString('<div class="offcanvas offcanvas-end" tabindex="-1" id="note-drawer" data-drawer-tab="archivist"', $html);
            preg_match_all('/role="tab" id="note-drawer-tab-(\w+)" data-tab="(\w+)"[^>]*>([^<]+)</', $html, $m);
            $this->assertSame(['backlinks', 'history', 'archivist'], $m[2], 'exactly 3 tabs, in order');
            $this->assertSame(['Backlinks', 'History', 'Archivist'], $m[3]);
            $this->assertSame(2, substr_count($html, 'aria-disabled="true">'));
            $this->assertSame(3, substr_count($html, '<section role="tabpanel"'));
            $this->assertStringContainsString('data-companion-expand', $html);
            $this->assertStringContainsString('<script type="module" src="/assets/js/x.js?a=1&amp;b=2"></script>', $html);
            $this->assertStringContainsString("document.addEventListener(ev, function () { openCount++; setOverlay(); });", $html);
            $this->assertStringContainsString("fetch('/api/inbox-count.php'", $html);
            $this->assertStringContainsString('setInterval(poll, 60000)', $html);

            // Bottom bar: ‹ · Search · + · Today · Menu, plus the Menu sheet.
            preg_match_all('/<(?:a|button)[^>]* data-bb="(\w+)"/', $html, $bb);
            $this->assertSame(['back', 'search', 'new', 'today', 'menu'], $bb[1]);
            $this->assertStringContainsString('<a data-bb="back" href="/admin/index.php">', $html);
            $this->assertStringContainsString('data-pending-dot="0"', $html);
            $this->assertStringContainsString('id="note-menu-sheet"', $html);
            preg_match_all('/data-menu-nav="(\w+)"/', $html, $menu);
            $this->assertSame(['notes', 'inbox', 'agents', 'settings'], $menu[1]);
            $this->assertStringContainsString('data-menu-nav="settings">Settings', $html);
            $this->assertStringNotContainsString('note-companion-bubble', $html, 'no include file yet');
            $this->assertStringEndsWith("</body>\n</html>\n", $html);

            // With an open note the first two tabs are enabled and Backlinks is the initial tab.
            $html = $render('notes', ['note_id' => 9, 'note_version' => 2], [], ['back_disabled' => true, 'inbox_counts' => ['pending' => 2, 'captures' => 2, 'edits' => 0]]);
            $this->assertStringContainsString('id="note-drawer" data-drawer-tab="backlinks"', $html);
            $this->assertStringNotContainsString('aria-disabled="true">Backlinks', $html);
            $this->assertStringContainsString('<a data-bb="back" role="link" aria-disabled="true">', $html);
            $this->assertStringContainsString('data-pending-dot="1" aria-label="Menu, 2 pending in Inbox"', $html);

            // Today is aria-current on today's daily note only.
            $this->assertStringContainsString('<a data-bb="today" href="/admin/daily.php" aria-current="page">', $render('daily', ['daily_date' => date('Y-m-d')]));
            $this->assertStringContainsString('<a data-bb="today" href="/admin/daily.php" aria-current="page">', $render('daily'));
            $this->assertStringContainsString('<a data-bb="today" href="/admin/daily.php">', $render('daily', ['daily_date' => '2001-01-01']));

            // P5-4 drops in public/admin/_ask_companion.php: included when present, never on the companion page.
            file_put_contents($this->tmpDir . '/_ask_companion.php', '<button class="note-companion-bubble" aria-label="<?= notesE(notesCompanionLabel()) ?>"></button>' . "\n");
            $this->assertStringContainsString('<button class="note-companion-bubble" aria-label="Ask Archivist"></button>', $render('inbox'));
            $companion = $render('companion');
            $this->assertStringNotContainsString('note-companion-bubble', $companion);
            $this->assertStringNotContainsString('id="note-bottom-bar"', $companion, 'no bottom bar on the companion page');
            $this->assertStringContainsString('id="note-drawer"', $companion);
            $noChrome = $render('inbox', [], ['chrome' => false]);
            $this->assertStringNotContainsString('note-companion-bubble', $noChrome);
            $this->assertStringNotContainsString('id="note-drawer"', $noChrome);
            $noBar = $render('agents', [], [], ['bottom_bar' => false]);
            $this->assertStringNotContainsString('id="note-bottom-bar"', $noBar);
            $this->assertStringContainsString('note-app--no-bottom-bar', $noBar);
        } finally {
            unset($GLOBALS['__test_user']);
        }

        // A footer without a header still closes the document cleanly; the default include path is harmless.
        unset($GLOBALS['__notes_layout']);
        $html = $this->render(fn() => notesRenderFooter());
        $this->assertStringStartsWith("</main>\n", $html);
        $this->assertStringNotContainsString('id="note-drawer"', $html);
        $drawer = $this->render(fn() => notesRenderDrawer(false, 'Ask Sage'));
        $this->assertStringContainsString('>Sage</button>', $drawer);
        $this->assertStringContainsString('Ask Sage is not connected yet.', $drawer);
    }

    // ------------------------------------------------------------ pages

    public function testIndexRedirects(): void
    {
        [, $r] = $this->page('index.php');
        $this->assertSame('/admin/login.php', $r?->location);
        $this->signIn($this->user());
        [, $r] = $this->page('index.php');
        $this->assertSame('/admin/index.php', $r?->location);
    }

    public function testLoginPage(): void
    {
        $u = $this->user('alice');
        [$html, $r] = $this->page('admin/login.php', 'GET', ['signed_out' => '1', 'next' => '//evil']);
        $this->assertNull($r);
        $this->assertStringContainsString('<h1 class="h5 mb-3">Sign in</h1>', $html);
        $this->assertStringContainsString('You have been signed out.', $html);
        $this->assertStringContainsString('name="next" value="/admin/index.php"', $html, 'open redirect neutralised');
        $this->assertStringContainsString('name="csrf_token"', $html);
        $this->assertStringNotContainsString('id="note-drawer"', $html);

        [$html] = $this->page('admin/login.php', 'POST', [], ['username' => 'alice', 'password' => 'password-123', 'csrf_token' => 'bad']);
        $this->assertStringContainsString('Your session expired', $html);

        $csrf = notesCsrfToken();
        [$html] = $this->page('admin/login.php', 'POST', [], ['username' => '', 'password' => '', 'csrf_token' => $csrf]);
        $this->assertStringContainsString('Enter your username and password.', $html);

        [$html] = $this->page('admin/login.php', 'POST', [], ['username' => 'alice', 'password' => 'wrong-pass', 'csrf_token' => $csrf]);
        $this->assertStringContainsString('Invalid username or password.', $html);
        $this->assertStringContainsString('value="alice"', $html);
        $this->assertSame('auth.login_failed', notesListAuditLogs([], $this->db)[0]['action']);

        [, $r] = $this->page('admin/login.php', 'POST', [], ['username' => 'alice', 'password' => 'password-123', 'csrf_token' => $csrf, 'next' => '/admin/settings.php?tab=share']);
        $this->assertSame('/admin/settings.php?tab=share', $r?->location);
        $this->assertSame(303, $r?->status);
        $this->assertSame($u['id'], $_SESSION['notes_user_id']);
        $this->assertSame('auth.login', notesListAuditLogs([], $this->db)[0]['action']);

        // Already signed in: straight to next.
        [, $r] = $this->page('admin/login.php', 'GET', ['next' => '/admin/inbox.php']);
        $this->assertSame('/admin/inbox.php', $r?->location);

        // A stale agent session is dropped and the form is shown.
        $agent = notesCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent'], $this->db);
        $this->signIn($agent);
        [$html, $r] = $this->page('admin/login.php');
        $this->assertNull($r);
        $this->assertArrayNotHasKey('notes_user_id', $_SESSION);
        $this->assertStringContainsString('Sign in', $html);
    }

    public function testLoginMustChangePasswordStep(): void
    {
        $this->user('fred', ['must_change_password' => true]);
        $csrf = notesCsrfToken();
        [, $r] = $this->page('admin/login.php', 'POST', [], ['username' => 'fred', 'password' => 'password-123', 'csrf_token' => $csrf, 'next' => '/admin/settings.php']);
        $this->assertSame('/admin/login.php?step=change-password&next=' . rawurlencode('/admin/settings.php'), $r?->location);

        $csrf = notesCsrfToken(); // rotated at login
        [$html, $r] = $this->page('admin/login.php', 'GET', ['step' => 'change-password', 'next' => '/admin/settings.php']);
        $this->assertNull($r);
        $this->assertStringContainsString('Choose a new password', $html);
        $this->assertStringContainsString('Signed in as fred', $html);

        $post = ['csrf_token' => $csrf, 'next' => '/admin/settings.php'];
        [$html] = $this->page('admin/login.php', 'POST', [], $post + ['new_password' => 'brand-new-1', 'confirm_password' => 'other-pass-1']);
        $this->assertStringContainsString('The new passwords do not match.', $html);
        [$html] = $this->page('admin/login.php', 'POST', [], $post + ['new_password' => 'password-123', 'confirm_password' => 'password-123']);
        $this->assertStringContainsString('Choose a password different', $html);
        [$html] = $this->page('admin/login.php', 'POST', [], $post + ['new_password' => 'short', 'confirm_password' => 'short']);
        $this->assertStringContainsString('at least 8 characters', $html);

        [, $r] = $this->page('admin/login.php', 'POST', [], $post + ['new_password' => 'brand-new-1', 'confirm_password' => 'brand-new-1']);
        $this->assertSame('/admin/settings.php', $r?->location);
        $fred = notesVerifyPassword('fred', 'brand-new-1', $this->db);
        $this->assertNotNull($fred);
        $this->assertFalse($fred['must_change_password']);
        $this->assertSame([['type' => 'success', 'message' => 'Password changed.']], notesTakeFlashes());
    }

    public function testLogoutPage(): void
    {
        [, $r] = $this->page('admin/logout.php');
        $this->assertSame('/admin/login.php', $r?->location);

        $u = $this->user();
        $this->signIn($u);
        [$html, $r] = $this->page('admin/logout.php');
        $this->assertNull($r);
        $this->assertStringContainsString('Sign out?', $html);
        $this->assertStringContainsString('action="/admin/logout.php"', $html);

        [$html, $r] = $this->page('admin/logout.php', 'POST', [], ['csrf_token' => 'forged']);
        $this->assertNull($r);
        $this->assertStringContainsString('Your session expired', $html);
        $this->assertSame($u['id'], $_SESSION['notes_user_id'], 'forged POST does not sign out');

        [, $r] = $this->page('admin/logout.php', 'POST', [], ['csrf_token' => notesCsrfToken()]);
        $this->assertSame('/admin/login.php?signed_out=1', $r?->location);
        $this->assertSame([], $_SESSION);
        $this->assertSame('auth.logout', notesListAuditLogs([], $this->db)[0]['action']);
    }

    public function testSettingsAppearanceTab(): void
    {
        [, $r] = $this->page('admin/settings.php');
        $this->assertStringStartsWith('/admin/login.php?next=', (string)$r?->location);

        $admin = $this->admin('root', ['skin_slug' => 'ledger']);
        $this->signIn($admin);
        [, $r] = $this->page('admin/settings.php', 'GET', ['tab' => 'import-export']);
        $this->assertSame('/admin/import-export.php', $r?->location);
        $this->assertSame(302, $r?->status);

        foreach ([[], ['tab' => 'appearance'], ['tab' => 'bogus']] as $get) {
            [$html, $r] = $this->page('admin/settings.php', 'GET', $get);
            $this->assertNull($r);
            $this->assertStringContainsString('data-skin-comp="ledger"', $html);
            $this->assertMatchesRegularExpression('/class="nav-link active" href="\/admin\/settings.php\?tab=appearance" aria-current="page"/', $html);
        }
        preg_match_all('/data-skin-preview="(\w+)" style="([^"]+)"/', $html, $m);
        $this->assertSame(self::SKINS, $m[1], '4 live mini-previews');
        $this->assertStringContainsString('--note-bg-app:#0a0b0f', html_entity_decode($m[2][3]), 'previews carry their own tokens');
        $this->assertSame(4, substr_count($html, 'data-op="add"'));
        $this->assertSame(4, substr_count($html, 'data-op="del"'));
        $this->assertStringContainsString('name="skin_slug" value="ledger" checked', $html);
        $this->assertStringContainsString('id="default_skin_slug"', $html, 'admin sees the site default control');
        $this->assertSame('settings', $this->contextFrom($html)['page']);

        $csrf = notesCsrfToken();
        [, $r] = $this->page('admin/settings.php', 'POST', [], ['action' => 'save_skin', 'skin_slug' => 'obsidian', 'csrf_token' => $csrf]);
        $this->assertSame('/admin/settings.php?tab=appearance', $r?->location);
        $this->assertSame(303, $r?->status);
        $this->assertSame('obsidian', notesGetUserById($admin['id'], $this->db)['skin_slug']);
        $this->assertSame('Skin set to Obsidian Focus.', notesTakeFlashes()[0]['message']);

        $this->page('admin/settings.php', 'POST', [], ['action' => 'save_skin', 'skin_slug' => '', 'csrf_token' => $csrf]);
        $this->assertSame('Using the site default skin.', notesTakeFlashes()[0]['message']);
        $this->page('admin/settings.php', 'POST', [], ['action' => 'save_skin', 'skin_slug' => 'neon', 'csrf_token' => $csrf]);
        $this->assertSame(['type' => 'danger', 'message' => 'Unknown skin.'], notesTakeFlashes()[0]);

        $this->page('admin/settings.php', 'POST', [], ['action' => 'save_default_skin', 'default_skin_slug' => 'brutalist', 'csrf_token' => $csrf]);
        $this->assertSame('brutalist', notesGetDefaultSkin($this->db));
        $this->assertSame('Site default skin set to Brutalist Signal.', notesTakeFlashes()[0]['message']);

        [, $r] = $this->page('admin/settings.php', 'POST', [], ['action' => 'save_default_skin', 'default_skin_slug' => 'hey', 'csrf_token' => 'forged']);
        $this->assertSame('/admin/settings.php?tab=appearance', $r?->location);
        $this->assertSame('Your session expired. Please try again.', notesTakeFlashes()[0]['message']);
        $this->assertSame('brutalist', notesGetDefaultSkin($this->db));

        $this->page('admin/settings.php', 'POST', [], ['action' => 'nope', 'csrf_token' => $csrf]);
        $this->assertSame('Unknown action.', notesTakeFlashes()[0]['message']);

        // Members: own skin only, no site default control.
        $member = $this->user('mem');
        $this->signIn($member);
        [$html] = $this->page('admin/settings.php');
        $this->assertStringNotContainsString('id="default_skin_slug"', $html);
        $this->assertStringContainsString('data-skin-comp="brutalist"', $html, 'site default applies');
        $this->assertStringContainsString('value="" id="skin-default" checked', $html);
        $this->page('admin/settings.php', 'POST', [], ['action' => 'save_default_skin', 'default_skin_slug' => 'hey', 'csrf_token' => notesCsrfToken()]);
        $this->assertSame('Only administrators can change this setting.', notesTakeFlashes()[0]['message']);
        $this->assertSame('brutalist', notesGetDefaultSkin($this->db));
        [$html] = $this->page('admin/settings.php', 'GET', ['preview_skin' => 'obsidian']);
        $this->assertStringContainsString('data-skin-comp="brutalist"', $html, 'members cannot preview');
    }

    public function testSettingsShareTab(): void
    {
        $admin = $this->admin();
        $member = $this->user('mem');
        $this->signIn($admin);

        // Before any share link exists (P4-1 not shipped yet) the tab renders its empty state.
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'share']);
        $this->assertStringContainsString('data-empty="share"', $html);
        $this->assertStringContainsString('Current #0047ff · 6.28:1 on white', $html);

        $this->db->exec("INSERT INTO notebooks (owner_user_id, slug, name, created_at, updated_at) VALUES ({$admin['id']}, 'r', 'R', 'x', 'x')");
        $ins = $this->db->prepare(
            "INSERT INTO notes (notebook_id, slug, title, share_token, share_expires_at, trashed_at, created_by_user_id, updated_by_user_id, created_at, updated_at)
             VALUES (1, :s, :t, :tok, :exp, :tr, :by, :by, 'x', :u)"
        );
        $rows = [
            ['a', 'Admin <note>', 'tokA', null, null, $admin['id'], '2026-12-03'],
            ['b', '', 'tokB', '2099-01-01T00:00:00Z', null, $member['id'], '2026-12-02'],
            ['c', 'Expired', 'tokC', '2001-01-01T00:00:00Z', null, $admin['id'], '2026-12-01'],
            ['d', 'Trashed', 'tokD', null, 'x', $admin['id'], '2026-12-01'],
            ['e', 'Private', null, null, null, $admin['id'], '2026-12-01'],
        ];
        foreach ($rows as [$s, $t, $tok, $exp, $tr, $by, $u]) {
            $ins->execute([':s' => $s, ':t' => $t, ':tok' => $tok, ':exp' => $exp, ':tr' => $tr, ':by' => $by, ':u' => $u]);
        }
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'share']);
        preg_match_all('/data-share-note-id="(\d+)"/', $html, $m);
        $this->assertSame(['1', '2'], $m[1], 'active links only, newest first');
        $this->assertStringContainsString('<td>Admin &lt;note&gt;</td>', $html);
        $this->assertStringContainsString('<td>Untitled</td>', $html);
        $this->assertStringContainsString('<td>Never</td>', $html);
        $this->assertStringContainsString('<td>Jan 1, 2099</td>', $html);
        $this->assertStringContainsString('data-copy-link="/share.php?token=tokA"', $html);
        $this->assertStringContainsString('data-confirm="Revoke this share link?', $html);
        $this->assertStringContainsString('id="note-confirm-modal"', $html);
        $this->assertStringContainsString('<input type="color"', $html);

        // Optional P4-1 columns are picked up when they exist.
        $this->db->exec('ALTER TABLE notes ADD COLUMN share_allow_md INTEGER NOT NULL DEFAULT 0');
        $this->db->exec("ALTER TABLE notes ADD COLUMN share_created_at TEXT DEFAULT NULL");
        $this->db->exec("UPDATE notes SET share_allow_md = 1, share_created_at = '2026-12-05T10:00:00Z' WHERE id = 1");
        $this->db->exec("UPDATE notes SET share_created_at = 'garbage' WHERE id = 2");
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'share']);
        $this->assertStringContainsString('<td>Dec 5, 2026</td>', $html);
        $this->assertStringContainsString('<td>garbage</td>', $html);
        $this->assertStringContainsString('<td>On</td>', $html);
        $this->assertStringContainsString('<td>Off</td>', $html);

        // Accent: rejected inline below 4.5:1, accepted otherwise.
        $csrf = notesCsrfToken();
        [, $r] = $this->page('admin/settings.php', 'POST', [], ['action' => 'save_share_accent', 'share_accent' => '#ffff00', 'csrf_token' => $csrf]);
        $this->assertSame('/admin/settings.php?tab=share', $r?->location);
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'share']);
        $this->assertStringContainsString('id="share_accent_error" role="alert">Accent #ffff00 has 1.07:1 contrast', $html);
        $this->assertStringContainsString('value="#ffff00"', $html, 'the rejected value is shown back');
        $this->assertStringContainsString('aria-invalid="true"', $html);
        $this->assertSame('#0047ff', notesGetShareAccent($this->db));
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'share']);
        $this->assertStringNotContainsString('share_accent_error', $html, 'errors are shown once');

        $this->page('admin/settings.php', 'POST', [], ['action' => 'save_share_accent', 'share_accent' => '#123456', 'csrf_token' => $csrf]);
        $this->assertSame('#123456', notesGetShareAccent($this->db));
        $this->assertSame('Public page accent saved.', notesTakeFlashes()[0]['message']);

        // Members: see only their own links, cannot change the accent, can revoke their own.
        $this->signIn($member);
        $csrf = notesCsrfToken();
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'share']);
        preg_match_all('/data-share-note-id="(\d+)"/', $html, $m);
        $this->assertSame(['2'], $m[1]);
        $this->assertStringContainsString('Only administrators can change it.', $html);
        $this->page('admin/settings.php', 'POST', [], ['action' => 'save_share_accent', 'share_accent' => '#000000', 'csrf_token' => $csrf]);
        $this->assertSame('#123456', notesGetShareAccent($this->db));
        $this->assertSame('Only administrators can change this setting.', notesTakeFlashes()[0]['message']);
        $this->page('admin/settings.php', 'POST', [], ['action' => 'revoke_share', 'note_id' => '1', 'csrf_token' => $csrf]);
        $this->assertSame('That share link no longer exists.', notesTakeFlashes()[0]['message']);
        $this->assertSame('tokA', $this->db->query('SELECT share_token FROM notes WHERE id = 1')->fetchColumn());
        [, $r] = $this->page('admin/settings.php', 'POST', [], ['action' => 'revoke_share', 'note_id' => '2', 'csrf_token' => $csrf]);
        $this->assertSame('/admin/settings.php?tab=share', $r?->location);
        $this->assertNull($this->db->query('SELECT share_token FROM notes WHERE id = 2')->fetchColumn());

        // Admins can revoke any link.
        $this->signIn($admin);
        $this->page('admin/settings.php', 'POST', [], ['action' => 'revoke_share', 'note_id' => '1', 'csrf_token' => notesCsrfToken()]);
        $this->assertSame('Share link revoked.', notesTakeFlashes()[0]['message']);
        $this->assertSame('note.share_revoke', notesListAuditLogs([], $this->db)[0]['action']);
    }

    public function testSettingsWebhooksTab(): void
    {
        $admin = $this->admin();
        $this->signIn($admin);
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'webhooks']);
        $this->assertStringContainsString('data-empty="webhooks"', $html);
        foreach (['note.created', 'note.updated', 'note.deleted', 'inbox.proposal.created', 'inbox.proposal.decided'] as $ev) {
            $this->assertStringContainsString('value="' . $ev . '"', $html);
        }

        $csrf = notesCsrfToken();
        $this->page('admin/settings.php', 'POST', [], ['action' => 'create_webhook', 'url' => 'ftp://x', 'events' => ['note.created'], 'csrf_token' => $csrf]);
        $this->assertSame('Enter a full http(s) URL.', notesTakeFlashes()[0]['message']);
        $this->page('admin/settings.php', 'POST', [], ['action' => 'create_webhook', 'url' => 'https://ex.com/h', 'events' => ['bogus'], 'csrf_token' => $csrf]);
        $this->assertSame('Pick at least one event.', notesTakeFlashes()[0]['message']);

        [, $r] = $this->page('admin/settings.php', 'POST', [], ['action' => 'create_webhook', 'url' => 'https://ex.com/h', 'events' => ['note.created', 'note.deleted', 'x'], 'csrf_token' => $csrf]);
        $this->assertSame('/admin/settings.php?tab=webhooks', $r?->location);
        $hook = $this->db->query('SELECT * FROM webhooks')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('ex.com', $hook['name']);
        $this->assertSame('["note.created","note.deleted"]', $hook['events_json']);
        $this->assertMatchesRegularExpression('/^whsec_[0-9a-f]{48}$/', $hook['secret']);

        // The signing secret is shown exactly once.
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'webhooks']);
        $this->assertStringContainsString($hook['secret'], $html);
        $this->assertStringContainsString('data-webhook-id="1"', $html);
        $this->assertStringContainsString('note.created, note.deleted', $html);
        $this->assertStringContainsString('data-state="none"', $html);
        $this->assertStringContainsString('disabled title="Available once webhook dispatch is installed"', $html);
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'webhooks']);
        $this->assertStringNotContainsString($hook['secret'], $html);

        // Delivery status pill: ok and error (with tooltip).
        $this->db->exec("UPDATE webhooks SET last_delivered_at = '2026-12-18T09:00:00Z', last_status_code = 204");
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'webhooks']);
        $this->assertMatchesRegularExpression('/data-state="ok">\s*Dec 18, 2026 · 204/', $html);
        $this->db->exec("UPDATE webhooks SET last_status_code = 500, last_error = 'Server <error>'");
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'webhooks']);
        $this->assertStringContainsString('data-state="error" title="Server &lt;error&gt;" data-bs-toggle="tooltip"', $html);

        $this->page('admin/settings.php', 'POST', [], ['action' => 'toggle_webhook', 'webhook_id' => '1', 'csrf_token' => $csrf]);
        $this->assertSame('Webhook paused.', notesTakeFlashes()[0]['message']);
        $this->assertSame(0, (int)$this->db->query('SELECT is_active FROM webhooks')->fetchColumn());
        $this->page('admin/settings.php', 'POST', [], ['action' => 'toggle_webhook', 'webhook_id' => '1', 'is_active' => '1', 'csrf_token' => $csrf]);
        $this->assertSame('Webhook enabled.', notesTakeFlashes()[0]['message']);
        $this->page('admin/settings.php', 'POST', [], ['action' => 'toggle_webhook', 'webhook_id' => '99', 'csrf_token' => $csrf]);
        $this->assertSame('That webhook no longer exists.', notesTakeFlashes()[0]['message']);
        $this->page('admin/settings.php', 'POST', [], ['action' => 'test_webhook', 'webhook_id' => '1', 'csrf_token' => $csrf]);
        $this->assertSame('Test deliveries are available once webhook dispatch is installed.', notesTakeFlashes()[0]['message']);

        $this->page('admin/settings.php', 'POST', [], ['action' => 'delete_webhook', 'webhook_id' => '1', 'csrf_token' => $csrf]);
        $this->assertSame('Webhook deleted.', notesTakeFlashes()[0]['message']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM webhooks')->fetchColumn());
        $this->page('admin/settings.php', 'POST', [], ['action' => 'delete_webhook', 'webhook_id' => '1', 'csrf_token' => $csrf]);
        $this->assertSame('That webhook no longer exists.', notesTakeFlashes()[0]['message']);
        $this->assertSame('webhook.delete', notesListAuditLogs(['action' => 'webhook.delete'], $this->db)[0]['action']);

        // Members cannot see or manage webhooks.
        $this->signIn($this->user('mem'));
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'webhooks']);
        $this->assertStringContainsString('Only administrators can manage webhooks.', $html);
        $this->assertStringNotContainsString('create_webhook', $html);
        $this->page('admin/settings.php', 'POST', [], ['action' => 'create_webhook', 'url' => 'https://ex.com/h', 'events' => ['note.created'], 'csrf_token' => notesCsrfToken()]);
        $this->assertSame('Only administrators can change this setting.', notesTakeFlashes()[0]['message']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM webhooks')->fetchColumn());
    }
}
