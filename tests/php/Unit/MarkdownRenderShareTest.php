<?php
declare(strict_types=1);

namespace SanctumNotes\Tests\Unit;

use DOMDocument;
use DOMElement;
use GuzzleHttp\Client;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use SanctumNotes\Tests\TestCase;
use Symfony\Component\Process\Process;

/**
 * P4-2: public/includes/markdown_render.php (safe renderer) and public/share.php (neutral public reader).
 */
final class MarkdownRenderShareTest extends TestCase
{
    private const TOKEN = 'abcdefABCDEF0123456789_-share01';
    private const TOKEN_NO_MD = 'nomdNOMD0123456789abcdefghijklmn';
    private const TOKEN_EXPIRED = 'expiredEXPIRED0123456789abcdefgh';
    private const TOKEN_TRASHED = 'trashedTRASHED0123456789abcdefgh';
    private const TOKEN_REVOKED = 'revokedREVOKED0123456789abcdefgh';
    private const TOKEN_MISSING = 'missingMISSING0123456789abcdefgh';

    private static ?Process $server = null;
    private static string $base = '';
    private static string $dir = '';
    private static string $dbPath = '';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/markdown_render.php';
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            self::$server->stop(1);
            self::$server = null;
        }
        if (self::$dir !== '') {
            foreach (glob(self::$dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir(self::$dir);
            self::$dir = '';
        }
        parent::tearDownAfterClass();
    }

    private static function md(string $md, array $opts = []): string
    {
        return notesRenderMarkdown($md, $opts);
    }

    // =========================================================================================
    // Safety invariant: every element / attribute / URL in the output is on the allow-list.
    // =========================================================================================

    private const ALLOWED = [
        'p' => [], 'br' => [], 'hr' => [], 'strong' => [], 'em' => [], 'del' => [], 'code' => ['class'],
        'pre' => ['class', 'data-lang'], 'blockquote' => [], 'ul' => ['class'], 'ol' => ['start', 'class'],
        'li' => ['class'], 'input' => ['type', 'class', 'disabled', 'checked', 'aria-label'],
        'h1' => ['id'], 'h2' => ['id'], 'h3' => ['id'], 'h4' => ['id'], 'h5' => ['id'], 'h6' => ['id'],
        'a' => ['href', 'rel', 'title', 'class', 'data-wikilink', 'data-tag'],
        'img' => ['src', 'alt', 'title', 'loading', 'decoding'],
        'span' => ['class'], 'div' => ['class'], 'table' => [], 'thead' => [], 'tbody' => [], 'tr' => [],
        'th' => ['class'], 'td' => ['class'], 'nav' => ['class', 'aria-label'],
    ];

    private function assertSafeHtml(string $html): void
    {
        foreach (['<script', '<iframe', '<svg', '<object', '<embed', '<style', '<details', '<math', '<form'] as $bad) {
            $this->assertStringNotContainsStringIgnoringCase($bad, $html);
        }
        $noValues = (string)preg_replace('/"[^"]*"/', '""', $html); // escaped text inside attribute values is inert
        $this->assertDoesNotMatchRegularExpression('/<[^>]+\son[a-z]+\s*=/i', $noValues, 'event handler attribute');
        $this->assertDoesNotMatchRegularExpression('/(?:href|src)\s*=\s*["\']?\s*(?:javascript|vbscript|data|file):/i', $html);
        $this->assertStringNotContainsString("\x1A", $html);
        $this->assertStringNotContainsString("\x1B", $html);

        $doc = new DOMDocument();
        $ok = $doc->loadHTML('<!doctype html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING);
        $this->assertTrue($ok);
        foreach ($doc->getElementsByTagName('body')->item(0)->getElementsByTagName('*') as $el) {
            /** @var DOMElement $el */
            $tag = strtolower($el->tagName);
            $this->assertArrayHasKey($tag, self::ALLOWED, "unexpected <$tag> in: $html");
            foreach ($el->attributes as $attr) {
                $name = strtolower($attr->name);
                $this->assertContains($name, self::ALLOWED[$tag], 'unexpected ' . $tag . '[' . $name . '] in: ' . $html);
                if ($name === 'href' || $name === 'src') {
                    $v = strtolower(preg_replace('/[\s\x00-\x1f]+/', '', $attr->value));
                    $this->assertMatchesRegularExpression('~^(?:https?://|mailto:|#|/(?!/)|\./|\.\./|[a-z0-9_%.\-][^:]*(?:[/?#]|$))~', $v, "unsafe URL $v");
                    $this->assertDoesNotMatchRegularExpression('/^(?:javascript|vbscript|data|file):/', $v);
                }
            }
        }
    }

    /** @return array<string,array{0:string}> */
    public static function xssPayloads(): array
    {
        $p = [
            'script tag' => '<script>alert(1)</script>',
            'script mixed case' => '<ScRiPt src=//evil.js></sCrIpT>',
            'split script' => '<scr<script>ipt>alert(1)</script>',
            'img onerror' => '<img src=x onerror=alert(1)>',
            'svg onload' => '<svg onload=alert(1)><circle/></svg>',
            'iframe' => '<iframe src="javascript:alert(1)"></iframe>',
            'raw anchor' => '<a href="javascript:alert(1)">x</a>',
            'details ontoggle' => "para\n\n<details open ontoggle=alert(1)>",
            'style tag' => '<style>body{display:none}</style>',
            'link javascript' => '[x](javascript:alert(1))',
            'link javascript case' => '[x](JaVaScRiPt:alert(document.cookie))',
            'link javascript tab' => "[x](java\tscript:alert(1))",
            'link javascript leading space' => '[x]( javascript:alert(1))',
            'link javascript angle' => '[x](<javascript:alert(1)>)',
            'link vbscript' => '[x](vbscript:msgbox(1))',
            'link data html' => '[x](data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==)',
            'link data html plain' => '[x](data:text/html,<script>alert(1)</script>)',
            'link file' => '[x](file:///etc/passwd)',
            'link entity scheme' => '[x](&#106;avascript:alert(1))',
            'link colon entity' => '[x](javascript&colon;alert(1))',
            'link protocol relative' => '[x](//evil.example/x)',
            'link backslashes' => '[x](\\\\evil.example)',
            'link attr breakout' => '[x](https://ok.example/"onmouseover="alert(1))',
            'link title breakout' => '[x](https://ok.example "a\" onmouseover=\"alert(1)")',
            'link html label' => '[<b onclick=alert(1)>x</b>](https://ok.example)',
            'image javascript' => '![x](javascript:alert(1))',
            'image data svg' => '![x](data:image/svg+xml;base64,PHN2ZyBvbmxvYWQ9YWxlcnQoMSk+)',
            'image mailto' => '![x](mailto:a@b.c)',
            'image alt html' => '![<img src=x onerror=alert(1)>](https://ok.example/a.png)',
            'image title breakout' => '![x](https://ok.example/a.png "\" onerror=\"alert(1)")',
            'autolink javascript' => '<javascript:alert(1)>',
            'autolink quote' => '<https://ok.example/"onmouseover="alert(1)>',
            'bare url breakout' => 'https://ok.example/"><script>alert(1)</script>',
            'inline code' => '`<script>alert(1)</script>`',
            'fenced code' => "```html\n<script>alert(1)</script>\n<img src=x onerror=alert(1)>\n```",
            'fence info breakout' => "~~~\"><script>alert(1)</script>\nx\n~~~",
            'unclosed fence' => "```\n<svg onload=alert(1)>",
            'table cells' => "| <script>alert(1)</script> | <img src=x onerror=alert(1)> |\n|---|---|\n| [x](javascript:alert(1)) | `<svg onload=1>` |",
            'wikilink html' => '[[<script>alert(1)</script>|<img src=x onerror=alert(1)>]]',
            'wikilink quote' => '[["><svg onload=alert(1)>]]',
            'tag html' => '#<script>alert(1)</script> #a"onclick=1',
            'heading html' => '# <img src=x onerror=alert(1)> title',
            'blockquote html' => "> <script>alert(1)</script>\n> <iframe>",
            'list html' => "- <script>alert(1)</script>\n- [ ] <img src=x onerror=1>",
            'emphasis html' => '**<script>**alert(1)**</script>**',
            'null byte' => "<scr\x00ipt>alert(1)</script>",
            'placeholder bytes' => "\x1A0\x1B \x1A99\x1B <script>",
            'invalid utf8' => "\xC0\xBCscript\xC0\xBEalert(1)\xC0\xBC/script\xC0\xBE",
            'line separator url' => "[x](java\u{2028}script:alert(1))",
            'nested link label' => '[a [b](javascript:alert(1)) c](https://ok.example)',
            'reference style' => "[x][1]\n\n[1]: javascript:alert(1)",
        ];
        $out = [];
        foreach ($p as $name => $md) {
            $out[$name] = [$md];
        }
        return $out;
    }

    #[DataProvider('xssPayloads')]
    public function testXssPayloadsAreNeutralisedInEveryMode(string $md): void
    {
        foreach (['public', 'admin', 'bogus'] as $mode) {
            $html = self::md($md, ['mode' => $mode, 'share_token' => self::TOKEN, 'resolved_map' => ['x' => 3]]);
            $this->assertSafeHtml($html);
            // TOC + id prefix path as well.
            $this->assertSafeHtml(self::md($md, ['mode' => $mode, 'collect_toc' => true, 'id_prefix' => 'h-']));
        }
    }

    public function testRawHtmlIsVisibleAsTextNeverAsMarkup(): void
    {
        $html = self::md('Hi <b>bold</b> & <script>alert("x")</script>');
        $this->assertSame('<p>Hi &lt;b&gt;bold&lt;/b&gt; &amp; &lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;</p>', $html);
        $this->assertSame('<p>&lt;img src=x onerror=alert(1)&gt;</p>', self::md('<img src=x onerror=alert(1)>'));
    }

    public function testRejectedLinksKeepTheirTextOnly(): void
    {
        $this->assertSame('<p>click</p>', self::md('[click](javascript:alert(1))'));
        $this->assertSame('<p>alt text</p>', self::md('![alt *text*](javascript:alert(1))'));
        $this->assertSame('<p>a <code>b</code></p>', self::md('[a `b`](vbscript:x)'));
    }

    public function testWikiLinkHrefCallbackIsSanitised(): void
    {
        $html = self::md('[[Evil]]', ['mode' => 'admin', 'wikilink_href' => static fn(): string => 'javascript:alert(1)']);
        $this->assertStringContainsString('href="#"', $html);
        $this->assertSafeHtml($html);
    }

    // =========================================================================================
    // URL sanitizer
    // =========================================================================================

    /** @return array<string,array{0:string,1:bool,2:?string,3:?string}> */
    public static function urlCases(): array
    {
        return [
            'https' => ['https://example.com/a?b=1#c', false, null, 'https://example.com/a?b=1#c'],
            'http upper' => ['HTTP://Example.com', false, null, 'HTTP://Example.com'],
            'https image' => ['https://example.com/a.png', true, null, 'https://example.com/a.png'],
            'mailto link' => ['mailto:me@example.com', false, null, 'mailto:me@example.com'],
            'mailto image' => ['mailto:me@example.com', true, null, null],
            'mailto empty' => ['mailto:', false, null, null],
            'anchor' => ['#section-2', false, null, '#section-2'],
            'relative' => ['notes/other.md', false, null, 'notes/other.md'],
            'dot relative' => ['./a/b', false, null, './a/b'],
            'root relative' => ['/docs/x', false, null, '/docs/x'],
            'query only' => ['?q=1', false, null, '?q=1'],
            'spaces encoded' => ['my file.png', true, null, 'my%20file.png'],
            'angle brackets' => ['<https://example.com/a b>', false, null, 'https://example.com/a%20b'],
            'trimmed' => ["  https://example.com  ", false, null, 'https://example.com'],
            'tab newline stripped' => ["https://exa\tmple.com/\n", false, null, 'https://example.com/'],
            'javascript' => ['javascript:alert(1)', false, null, null],
            'javascript tab' => ["jav\tascript:alert(1)", false, null, null],
            'javascript newline' => ["java\nscript:alert(1)", false, null, null],
            'vbscript' => ['VBScript:x', false, null, null],
            'data html' => ['data:text/html,hi', false, null, null],
            'data image' => ['data:image/png;base64,AAAA', true, null, null],
            'file' => ['file:///etc/passwd', false, null, null],
            'ftp' => ['ftp://example.com', false, null, null],
            'unknown scheme' => ['foo:bar', false, null, null],
            'colon before slash' => ['1x:alert/1', false, null, null],
            'protocol relative' => ['//evil.example', false, null, null],
            'backslash relative' => ['\\\\evil.example', false, null, null],
            'slash backslash' => ['/\\evil.example', false, null, null],
            'backslash in path' => ['a\\b', false, null, null],
            'http no host' => ['http://', false, null, null],
            'http userinfo trick' => ['https://@evil', false, null, null],
            'empty' => ['', false, null, null],
            'empty angle' => ['<>', false, null, null],
            'control char' => ["https://example.com/\x01", false, null, null],
            'del char' => ["/a\x7F", false, null, null],
            'line separator' => ["https://example.com/\u{2028}", false, null, null],
            'invalid utf8' => ["/a\xC0\xAF", false, null, null],
            'too long' => ['https://example.com/' . str_repeat('a', 2100), false, null, null],
            'entity javascript' => ['&#106;avascript:alert(1)', false, null, null],
            'entity colon' => ['javascript&colon;alert(1)', false, null, null],
            'entity tab' => ['java&Tab;script:alert(1)', false, null, null],
            'entity amp decoded' => ['/a?x=1&amp;y=2', false, null, '/a?x=1&y=2'],
            'asset no token' => ['/api/get-asset.php?id=12', true, null, '/api/get-asset.php?id=12'],
            'asset with token' => ['/api/get-asset.php?id=12', true, 'tok_-123', '/api/get-asset.php?id=12&token=tok_-123'],
            'asset replaces stale token' => ['/api/get-asset.php?id=7&token=old', true, 'NEWtoken', '/api/get-asset.php?id=7&token=NEWtoken'],
            'asset strips stale token without new' => ['/api/get-asset.php?id=7&token=old', false, null, '/api/get-asset.php?id=7'],
            'asset fragment' => ['/api/get-asset.php?id=7#x', false, 'T', '/api/get-asset.php?id=7&token=T'],
            'asset bad token ignored' => ['/api/get-asset.php?id=7', true, 'bad token"<', '/api/get-asset.php?id=7'],
            'asset non numeric untouched' => ['/api/get-asset.php?id=abc', true, 'T', '/api/get-asset.php?id=abc'],
        ];
    }

    #[DataProvider('urlCases')]
    public function testSanitizeMarkdownUrl(string $url, bool $isImage, ?string $token, ?string $expected): void
    {
        $this->assertSame($expected, notesSanitizeMarkdownUrl($url, $isImage, $token));
    }

    // =========================================================================================
    // Markdown elements
    // =========================================================================================

    public function testEmptyInput(): void
    {
        $this->assertSame('', self::md(''));
        $this->assertSame('', self::md("  \n\t\n"));
        $this->assertSame([], notesExtractMarkdownToc(''));
    }

    public function testHeadingsWithStableUniqueSlugs(): void
    {
        $html = self::md("# Hello World\n## Hello World\n### Café & Crème!\n#### ¿?\n##### Closing ##\n###### Six\n####### seven\n#nospace");
        $this->assertStringContainsString('<h1 id="hello-world">Hello World</h1>', $html);
        $this->assertStringContainsString('<h2 id="hello-world-1">Hello World</h2>', $html);
        $this->assertStringContainsString('<h3 id="café-crème">Café &amp; Crème!</h3>', $html);
        $this->assertStringContainsString('<h4 id="section">¿?</h4>', $html);
        $this->assertStringContainsString('<h5 id="closing">Closing</h5>', $html);
        $this->assertStringContainsString('<h6 id="six">Six</h6>', $html);
        $this->assertStringContainsString('<p>####### seven<br>', $html);
        $this->assertStringContainsString('<span class="note-tag-pill">#nospace</span>', $html);
        $this->assertStringContainsString('<h2 id="section">', self::md('##'));
        $long = self::md('# ' . str_repeat('word ', 40));
        $this->assertMatchesRegularExpression('/id="(word-){15}word[a-z-]*"/', $long);
        $this->assertLessThanOrEqual(80 + 9, strlen((string)preg_replace('/^.*id="([^"]+)".*$/s', '$1', $long)));
    }

    public function testSetextHeadings(): void
    {
        $this->assertSame('<h1 id="title-line">Title line</h1>', self::md("Title line\n==="));
        $this->assertSame('<h2 id="sub-two-lines">Sub two lines</h2>', self::md("Sub\ntwo lines\n---"));
    }

    public function testInlineFormattingInHeadingsAndPlainTextSlug(): void
    {
        $html = self::md('## The *quick* `code` [link](https://x.example) #tag');
        $this->assertStringContainsString('<h2 id="the-quick-code-link-tag">The <em>quick</em> <code>code</code> <a href="https://x.example" rel="noopener noreferrer">link</a> <span class="note-tag-pill">#tag</span></h2>', $html);
    }

    public function testTocExtractionAndCollectToc(): void
    {
        $md = "# Intro\ntext\n## Intro\n> ### Quoted\n- #### In list\n\n```\n# not a heading\n```";
        $toc = notesExtractMarkdownToc($md);
        $this->assertSame([
            ['level' => 1, 'text' => 'Intro', 'id' => 'intro'],
            ['level' => 2, 'text' => 'Intro', 'id' => 'intro-1'],
            ['level' => 3, 'text' => 'Quoted', 'id' => 'quoted'],
            ['level' => 4, 'text' => 'In list', 'id' => 'in-list'],
        ], $toc);
        $html = self::md($md, ['collect_toc' => true]);
        $this->assertStringStartsWith('<nav class="note-toc" aria-label="Table of contents"><ol><li class="note-toc-l1"><a href="#intro">Intro</a></li>', $html);
        foreach ($toc as $h) {
            $this->assertStringContainsString('id="' . $h['id'] . '"', $html);
        }
        $this->assertStringNotContainsString('note-toc', self::md('just text', ['collect_toc' => true]));
        $prefixed = notesExtractMarkdownToc('# A', ['id_prefix' => 'h-']);
        $this->assertSame('h-a', $prefixed[0]['id']);
    }

    public function testIdPrefixAppliesToHeadingsAndAnchors(): void
    {
        $html = self::md("# Top\n[up](#top) [ext](https://x.example/#top) [bare](#)", ['id_prefix' => 'h-']);
        $this->assertStringContainsString('<h1 id="h-top">', $html);
        $this->assertStringContainsString('href="#h-top"', $html);
        $this->assertStringContainsString('href="https://x.example/#top"', $html);
        $this->assertStringContainsString('<a href="#">bare</a>', $html);
        // Invalid prefixes are ignored.
        $this->assertStringContainsString('<h1 id="top">', self::md('# Top', ['id_prefix' => '"><x']));
    }

    public function testParagraphsAndLineBreaks(): void
    {
        $this->assertSame("<p>one<br>\ntwo</p>\n<p>three</p>", self::md("one\ntwo\n\n\nthree"));
        $this->assertSame("<p>one\ntwo</p>", self::md("one\ntwo", ['breaks' => false]));
        $this->assertSame("<p>hard<br>\nbreak<br>\nslash\nsoft</p>", self::md("hard  \nbreak\\\nslash\nsoft", ['breaks' => false]));
        $this->assertSame("<p>a<br>\nb</p>", self::md("a\r\nb"));
        $this->assertSame("<p>a<br>\nb</p>", self::md("a\rb"));
        $this->assertSame('<p>trailing</p>', self::md("trailing   \n"));
    }

    public function testEmphasis(): void
    {
        $cases = [
            '**bold** __bold__' => '<strong>bold</strong> <strong>bold</strong>',
            '*it* _it_' => '<em>it</em> <em>it</em>',
            '***both***' => '<em><strong>both</strong></em>',
            '~~gone~~' => '<del>gone</del>',
            '~one~ ~~~three~~~' => '~one~ ~~~three~~~',
            'snake_case_name and 2*3*4' => 'snake_case_name and 2<em>3</em>4',
            '*a **b** c*' => '<em>a <strong>b</strong> c</em>',
            '**a *b** c*' => '<em><em>a <em>b</em></em> c</em>',
            'x * not em *' => 'x * not em *',
            '**unclosed' => '**unclosed',
            'a * b * c' => 'a * b * c',
            '_(punct)_ x' => '<em>(punct)</em> x',
            '*foo**bar*' => '<em>foo**bar</em>',
            'intra**word**s' => 'intra<strong>word</strong>s',
            '__init__.py' => '<strong>init</strong>.py',
            '**`code` bold**' => '<strong><code>code</code> bold</strong>',
            '**[l](https://a.example)**' => '<strong><a href="https://a.example" rel="noopener noreferrer">l</a></strong>',
            '\*escaped\* \_x\_ \~\~y\~\~' => '*escaped* _x_ ~~y~~',
            'é*a*é' => 'é<em>a</em>é',
            '*a _b* c_' => '<em>a _b</em> c_',
            '_a *b_ c*' => '<em>a *b</em> c*',
        ];
        foreach ($cases as $md => $inner) {
            $this->assertSame('<p>' . $inner . '</p>', self::md($md), "for: $md");
        }
    }

    public function testInlineCode(): void
    {
        $this->assertSame('<p><code>a &lt;b&gt; **c** [[d]] #e https://f.example</code></p>', self::md('`a <b> **c** [[d]] #e https://f.example`'));
        $this->assertSame('<p><code>has `tick`</code></p>', self::md('`` has `tick` ``'));
        $this->assertSame('<p><code>multi line</code></p>', self::md("`multi\nline`"));
        $this->assertSame('<p><code>  </code></p>', self::md('`  `'));
        $this->assertSame('<p>`unclosed</p>', self::md('`unclosed'));
        $this->assertSame('<p>`not code`</p>', self::md('\`not code\`'));
        $this->assertSame('<p><code>a\</code>b</p>', self::md('`a\`b'));
    }

    public function testFencedCodeBlocks(): void
    {
        $html = self::md("```php\n<?php echo \"<b>\"; // **no** [[no]] #no https://no.example\n\n  indented\n```\nafter");
        $this->assertSame(
            "<pre class=\"md-code\" data-lang=\"php\"><code class=\"language-php\">&lt;?php echo &quot;&lt;b&gt;&quot;; // **no** [[no]] #no https://no.example\n\n  indented\n</code></pre>\n<p>after</p>",
            $html
        );
        $this->assertSame("<pre class=\"md-code\"><code>x\n</code></pre>", self::md("~~~\nx\n~~~"));
        $this->assertSame("<pre class=\"md-code\"><code>```\ninner\n</code></pre>", self::md("````\n```\ninner\n````"));
        $this->assertSame('<pre class="md-code"><code></code></pre>', self::md("```\n```"));
        $this->assertSame("<pre class=\"md-code\"><code>open\n</code></pre>", self::md("```\nopen"));
        $this->assertStringContainsString('class="language-c++"', self::md("``` c++ extra words\nx\n```"));
        $this->assertStringContainsString('class="language-scripthtml"', self::md("```\"><script>html\nx\n```"));
        $this->assertStringContainsString("<code>a\n</code>", self::md("  ```\n  a\n  ```"));
        // Backtick fence info strings may not contain backticks: this is inline code instead.
        $this->assertSame('<p><code>not a fence</code> x</p>', self::md('``` not a fence ``` x'));
        // A fence interrupts a paragraph.
        $this->assertSame("<p>para</p>\n<pre class=\"md-code\"><code>c\n</code></pre>", self::md("para\n```\nc\n```"));
        // Tabs in code are preserved.
        $this->assertStringContainsString("<code>\tx\n</code>", self::md("```\n\tx\n```"));
    }

    public function testBlockquotes(): void
    {
        $this->assertSame("<blockquote>\n<p>one<br>\ntwo</p>\n</blockquote>", self::md("> one\n> two"));
        $this->assertSame("<blockquote>\n<p>lazy<br>\ncontinuation</p>\n</blockquote>", self::md("> lazy\ncontinuation"));
        $this->assertSame(
            "<blockquote>\n<p>outer</p>\n<blockquote>\n<p>inner <strong>b</strong></p>\n</blockquote>\n</blockquote>",
            self::md("> outer\n>\n> > inner **b**")
        );
        $this->assertSame("<blockquote>\n<h2 id=\"h\">h</h2>\n<ul>\n<li>x</li>\n</ul>\n</blockquote>\n<p>after</p>", self::md(">## h\n> - x\n\nafter"));
        $this->assertSame("<blockquote>\n<p>q</p>\n</blockquote>\n<h1 id=\"h\">h</h1>", self::md("> q\n# h"));
        $this->assertSame("<p>para</p>\n<blockquote>\n<p>q</p>\n</blockquote>", self::md("para\n> q"));
        // Deep nesting is capped instead of recursing without bound.
        $deep = self::md(str_repeat('>', 500) . ' deep');
        $this->assertSame(NOTES_MD_MAX_NESTING, substr_count($deep, '<blockquote>'));
        $this->assertStringContainsString('deep', $deep);
        $this->assertSafeHtml($deep);
    }

    public function testUnorderedAndOrderedLists(): void
    {
        $this->assertSame("<ul>\n<li>a</li>\n<li>b</li>\n<li>c</li>\n</ul>", self::md("- a\n- b\n- c"));
        $this->assertSame("<ul>\n<li>star</li>\n</ul>\n<ul>\n<li>plus</li>\n</ul>", self::md("* star\n+ plus"));
        $this->assertSame("<ol>\n<li>one</li>\n<li>two</li>\n</ol>", self::md("1. one\n2. two"));
        $this->assertSame("<ol start=\"3\">\n<li>three</li>\n</ol>", self::md('3) three'));
        $this->assertSame("<ol start=\"0\">\n<li>zero</li>\n</ol>", self::md('0. zero'));
        $this->assertSame(
            "<ul>\n<li>parent\n<ul>\n<li>child <em>x</em>\n<ol>\n<li>grand</li>\n</ol></li>\n</ul></li>\n<li>sibling</li>\n</ul>",
            self::md("- parent\n  - child *x*\n    1. grand\n- sibling")
        );
        // Loose list (blank line between items) wraps items in <p>.
        $this->assertSame("<ul>\n<li><p>a</p></li>\n<li><p>b</p></li>\n</ul>", self::md("- a\n\n- b"));
        // Blank line between two blocks of the same item also makes it loose.
        $this->assertSame("<ul>\n<li><p>a</p>\n<p>more</p></li>\n</ul>", self::md("- a\n\n  more"));
        // Lazy continuation line.
        $this->assertSame("<ul>\n<li>lazy<br>\ncontinued</li>\n</ul>", self::md("- lazy\ncontinued"));
        // Paragraph interruption: bullets and "1." interrupt, "2." does not.
        $this->assertSame("<p>para</p>\n<ul>\n<li>x</li>\n</ul>", self::md("para\n- x"));
        $this->assertSame("<p>para<br>\n2. x</p>", self::md("para\n2. x"));
        $this->assertSame("<p>para</p>\n<ol>\n<li>x</li>\n</ol>", self::md("para\n1. x"));
        // Empty items, tab indentation, wide marker spacing.
        $this->assertSame("<ul>\n<li></li>\n<li>x</li>\n</ul>", self::md("-\n- x"));
        $this->assertSame("<ul>\n<li>a\n<ul>\n<li>tabbed</li>\n</ul></li>\n</ul>", self::md("- a\n\t- tabbed"));
        $this->assertSame("<ul>\n<li>wide</li>\n</ul>", self::md('-      wide'));
        $this->assertSame("<ul>\n<li>a</li>\n</ul>\n<p>after</p>", self::md("- a\n\n\nafter"));
        // A different marker type ends the list.
        $this->assertSame("<ol>\n<li>a</li>\n</ol>\n<ol start=\"2\">\n<li>b</li>\n</ol>", self::md("1. a\n2) b"));
        // Code inside a list item.
        $this->assertStringContainsString("<li>code:\n<pre class=\"md-code\"><code>x\n</code></pre></li>", self::md("- code:\n  ```\n  x\n  ```"));
        // Deep list nesting is capped.
        $deep = '';
        for ($i = 0; $i < 40; $i++) {
            $deep .= str_repeat('  ', $i) . "- level $i\n";
        }
        $out = self::md($deep);
        $this->assertSafeHtml($out);
        $this->assertStringContainsString('level 39', $out);
        $this->assertLessThanOrEqual(NOTES_MD_MAX_NESTING, substr_count($out, '<ul>'));
    }

    public function testTaskLists(): void
    {
        $html = self::md("- [ ] open\n- [x] done\n- [X] DONE\n- plain\n- [y] not a task");
        $this->assertSame(
            "<ul class=\"contains-task-list\">\n"
            . "<li class=\"task-list-item\"><input type=\"checkbox\" class=\"task-list-item-checkbox\" disabled aria-label=\"Open task\"> open</li>\n"
            . "<li class=\"task-list-item\"><input type=\"checkbox\" class=\"task-list-item-checkbox\" disabled checked aria-label=\"Completed task\"> done</li>\n"
            . "<li class=\"task-list-item\"><input type=\"checkbox\" class=\"task-list-item-checkbox\" disabled checked aria-label=\"Completed task\"> DONE</li>\n"
            . "<li>plain</li>\n<li>[y] not a task</li>\n</ul>",
            $html
        );
        $this->assertSame(
            "<ul class=\"contains-task-list\">\n<li class=\"task-list-item\"><input type=\"checkbox\" class=\"task-list-item-checkbox\" disabled aria-label=\"Open task\"></li>\n</ul>",
            self::md('- [ ]')
        );
        $loose = self::md("- [x] a\n\n- [ ] b");
        $this->assertStringContainsString('<li class="task-list-item"><p><input type="checkbox" class="task-list-item-checkbox" disabled checked aria-label="Completed task"> a</p></li>', $loose);
        $this->assertStringContainsString("<li class=\"task-list-item\"><input type=\"checkbox\" class=\"task-list-item-checkbox\" disabled aria-label=\"Open task\">\n<h2 id=\"x\">x</h2></li>", self::md("- [ ] ## x"));
        $this->assertStringContainsString('<ol class="contains-task-list">', self::md('1. [x] ordered task'));
    }

    public function testTables(): void
    {
        $html = self::md("| Left | Center | Right | None |\n|:---|:---:|---:|---|\n| *a* | `b\\|c` | 3 | x \\| y |\n| short |\n\nafter");
        $this->assertSame(
            "<div class=\"md-table-wrap\"><table><thead><tr><th class=\"md-align-left\">Left</th><th class=\"md-align-center\">Center</th><th class=\"md-align-right\">Right</th><th>None</th></tr></thead>\n"
            . "<tbody>\n"
            . "<tr><td class=\"md-align-left\"><em>a</em></td><td class=\"md-align-center\"><code>b|c</code></td><td class=\"md-align-right\">3</td><td>x | y</td></tr>\n"
            . "<tr><td class=\"md-align-left\">short</td><td class=\"md-align-center\"></td><td class=\"md-align-right\"></td><td></td></tr>\n"
            . "</tbody></table></div>\n<p>after</p>",
            $html
        );
        // Header only; no outer pipes; extra cells are dropped.
        $this->assertSame("<div class=\"md-table-wrap\"><table><thead><tr><th>a</th><th>b</th></tr></thead>\n</table></div>", self::md("a | b\n--|--"));
        $this->assertStringContainsString('<tr><td>1</td><td>2</td></tr>', self::md("a | b\n--|--\n1 | 2 | 3"));
        // Column-count mismatch or missing pipe: not a table.
        $this->assertStringNotContainsString('<table>', self::md("| a | b |\n|---|\n| 1 | 2 |"));
        $this->assertStringNotContainsString('<table>', self::md("a | b\n---"));
        // A line without a pipe, or a heading, ends the table.
        $this->assertStringContainsString("</table></div>\n<p>plain line</p>", self::md("|a|\n|-|\n|1|\nplain line"));
        $this->assertStringContainsString("</table></div>\n<h1 id=\"h-x\">h | x</h1>", self::md("|a|\n|-|\n# h | x"));
        // A table interrupts a paragraph.
        $this->assertStringStartsWith("<p>intro</p>\n<div class=\"md-table-wrap\">", self::md("intro\n| a |\n|---|"));
    }

    public function testHorizontalRules(): void
    {
        $this->assertSame("<p>a</p>\n<hr>\n<p>b</p>", self::md("a\n\n---\n\nb"));
        $this->assertSame('<hr>', self::md('***'));
        $this->assertSame('<hr>', self::md('_ _ _'));
        $this->assertSame("<p>a</p>\n<hr>", self::md("a\n* * *"));
    }

    public function testLinksAndImages(): void
    {
        $this->assertSame(
            '<p><a href="https://example.com/a_(b)" rel="noopener noreferrer" title="T &quot;q&quot;">Ex <strong>b</strong></a></p>',
            self::md('[Ex **b**](https://example.com/a_(b) \'T "q"\')')
        );
        $this->assertSame('<p><a href="/notes/x">rel</a> <a href="#top">top</a> <a href="mailto:me@example.com">mail</a></p>', self::md('[rel](/notes/x) [top](#top) [mail](mailto:me@example.com)'));
        $this->assertSame('<p><a href="https://example.com/a%20b" rel="noopener noreferrer">angle</a></p>', self::md('[angle](<https://example.com/a b>)'));
        $this->assertSame('<p>empty</p>', self::md('[empty]()'));
        $this->assertSame(
            '<p><img src="https://example.com/a.png" alt="Alt bold" loading="lazy" decoding="async" title="Title"></p>',
            self::md('![Alt **bold**](https://example.com/a.png "Title")')
        );
        $this->assertSame(
            '<p><a href="https://example.com/" rel="noopener noreferrer"><img src="/img.png" alt="i" loading="lazy" decoding="async"></a></p>',
            self::md('[![i](/img.png)](https://example.com/)')
        );
        // Asset URLs get the share token; links too.
        $html = self::md('![p](/api/get-asset.php?id=42) [f](/api/get-asset.php?id=43&token=stale)', ['share_token' => 'TOK123']);
        $this->assertStringContainsString('src="/api/get-asset.php?id=42&amp;token=TOK123"', $html);
        $this->assertStringContainsString('href="/api/get-asset.php?id=43&amp;token=TOK123"', $html);
        $this->assertStringContainsString('src="/api/get-asset.php?id=42"', self::md('![p](/api/get-asset.php?id=42)', ['share_token' => '']));
        // No anchors nested inside anchors.
        $nested = self::md('[a [b](https://b.example) c](https://a.example)');
        $this->assertSame(1, substr_count($nested, '<a '));
        // Autolinks and bare URLs.
        $this->assertSame('<p><a href="https://x.example/p?q=1" rel="noopener noreferrer">https://x.example/p?q=1</a></p>', self::md('<https://x.example/p?q=1>'));
        $this->assertSame('<p><a href="mailto:a@b.example">mailto:a@b.example</a></p>', self::md('<mailto:a@b.example>'));
        $this->assertSame(
            '<p>See <a href="https://x.example/a_(b)" rel="noopener noreferrer">https://x.example/a_(b)</a>, and (<a href="https://y.example" rel="noopener noreferrer">https://y.example</a>).</p>',
            self::md('See https://x.example/a_(b), and (https://y.example).')
        );
        $this->assertSame('<p>&lt;not a link&gt;</p>', self::md('<not a link>'));
    }

    public function testWikiLinksPublicNeverLeak(): void
    {
        $md = 'See [[Secret Plan]] and [[Target|the alias]] and ![[embed.png]] and [[ |bad]]';
        $html = self::md($md, ['mode' => 'public', 'resolved_map' => ['secret plan' => 99, 'target' => 1234]]);
        $this->assertSame(
            '<p>See <span class="share-wikilink">Secret Plan</span> and <span class="share-wikilink">the alias</span> and '
            . '<span class="share-wikilink">embed.png</span> and [[ |bad]]</p>',
            $html
        );
        foreach (['/admin', 'note=', '99', '1234', 'href', 'data-wikilink'] as $leak) {
            $this->assertStringNotContainsString($leak, $html);
        }
        // Default mode and unknown modes are public too.
        $this->assertSame($html, self::md($md, ['resolved_map' => ['secret plan' => 99]]));
        $this->assertSame($html, self::md($md, ['mode' => 'ADMIN']));
    }

    public function testWikiLinksAdminMode(): void
    {
        $html = self::md('[[Known]] [[known|Alias]] [[Missing]] [[ViaArray]] [[ViaTrue]] [[Zero]]', ['mode' => 'admin', 'resolved_map' => [
            'Known' => 7, 'missing' => null, 'viaarray' => ['id' => 9], 'viatrue' => true, 'zero' => 0,
        ]]);
        $this->assertStringContainsString('<a class="note-wikilink" data-wikilink="Known" href="/admin/index.php?note=7">Known</a>', $html);
        $this->assertStringContainsString('<a class="note-wikilink" data-wikilink="known" href="/admin/index.php?note=7">Alias</a>', $html);
        $this->assertStringContainsString('<a class="note-wikilink is-unresolved" data-wikilink="Missing" href="/admin/index.php?wikilink=Missing">Missing</a>', $html);
        $this->assertStringContainsString('href="/admin/index.php?note=9">ViaArray</a>', $html);
        $this->assertStringContainsString('<a class="note-wikilink" data-wikilink="ViaTrue" href="/admin/index.php?wikilink=ViaTrue">', $html);
        $this->assertStringContainsString('<a class="note-wikilink is-unresolved" data-wikilink="Zero"', $html);
        // Without a resolved map nothing is flagged unresolved.
        $this->assertSame(
            '<p><a class="note-wikilink" data-wikilink="A &amp; B" href="/admin/index.php?wikilink=A%20%26%20B">A &amp; B</a></p>',
            self::md('[[A & B]]', ['mode' => 'admin'])
        );
        // Custom href builder.
        $custom = self::md('[[Known]] [[Nope]]', ['mode' => 'admin', 'resolved_map' => ['known' => 5], 'wikilink_href' => static fn(string $t, ?int $id): string => $id ? "/n/$id" : '/new?t=' . rawurlencode($t)]);
        $this->assertStringContainsString('href="/n/5"', $custom);
        $this->assertStringContainsString('href="/new?t=Nope"', $custom);
        // Inside a link label a wiki link is plain text (no nested anchors).
        $this->assertSame(
            '<p>[<a class="note-wikilink" data-wikilink="W" href="/admin/index.php?wikilink=W">W</a>](/x)</p>',
            self::md('[[[W]]](/x)', ['mode' => 'admin'])
        );
        $this->assertSame(1, substr_count(self::md('[<https://a.example>](/x)', ['mode' => 'admin']), '<a '));
        // Wiki links inside code stay literal.
        $this->assertSame('<p><code>[[Known]]</code></p>', self::md('`[[Known]]`', ['mode' => 'admin']));
    }

    public function testTags(): void
    {
        $html = self::md('Tags #work #Project/Alpha-beta- #ünïcode x#notatag #fff #0047ff #123 #a1b2c3d4 &#tag \#escaped (#paren)');
        $this->assertSame(
            '<p>Tags <span class="note-tag-pill">#work</span> <span class="note-tag-pill">#Project/Alpha-beta</span>- '
            . '<span class="note-tag-pill">#ünïcode</span> x#notatag #fff #0047ff #123 #a1b2c3d4 &amp;#tag #escaped '
            . '(<span class="note-tag-pill">#paren</span>)</p>',
            $html
        );
        $this->assertStringNotContainsString('note-tag-pill', self::md('#' . str_repeat('a', 101)));
        $this->assertStringNotContainsString('note-tag-pill', self::md("`#code` https://x.example/#frag [l](/p#anchor) [[Note#Heading]]\n```\n#fenced\n```"));
        $admin = self::md('#Work/Sub', ['mode' => 'admin']);
        $this->assertSame('<p><a class="note-tag-pill" data-tag="work/sub" href="/admin/index.php?tag=work%2Fsub">#Work/Sub</a></p>', $admin);
        // In a link label (admin) the tag is a span, never a nested anchor.
        $this->assertSame('<p><a href="/x"><span class="note-tag-pill">#t</span></a></p>', self::md('[#t](/x)', ['mode' => 'admin']));
    }

    public function testBackslashEscapes(): void
    {
        $this->assertSame('<p>[not](link) *x* # #notag `tick` \\ \\a</p>', self::md('\\[not\\](link) \\*x\\* \\# \\#notag \\`tick\\` \\\\ \\a'));
    }

    public function testNormalisationOfHostileBytes(): void
    {
        $this->assertSame('<p>abc</p>', self::md("a\x00b\x07c"));
        $this->assertSame('<p>0 99</p>', self::md("\x1A0\x1B \x1A99\x1B"));
        $out = self::md("ok \xC3\x28 bad");
        $this->assertTrue(mb_check_encoding($out, 'UTF-8'));
        $this->assertStringContainsString('ok', $out);
    }

    public function testComplexDocumentIsWellFormed(): void
    {
        $md = <<<'MD'
        # Project *Alpha*

        Intro with **bold**, _em_, ~~del~~, `code`, a [link](https://example.com) and [[Other Note|alias]] #tag.

        > Quote with a list:
        > - one
        > - [x] two

        1. First
           - nested [ ] not task
        2. Second

        | a | b |
        |---|:-:|
        | 1 | 2 |

        ```js
        const x = "<b>";
        ```

        ---
        ![pic](/api/get-asset.php?id=3)
        MD;
        $html = self::md($md, ['share_token' => 'TOKEN_abc', 'collect_toc' => true]);
        $this->assertSafeHtml($html);
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadXML('<root>' . str_replace(['<br>', '<hr>'], ['<br/>', '<hr/>'], (string)preg_replace('/<(input|img)([^>]*)>/', '<$1$2/>', str_replace([' disabled', ' checked'], [' disabled="disabled"', ' checked="checked"'], $html))) . '</root>');
        $this->assertSame([], array_map(static fn($e) => $e->message, libxml_get_errors()), 'output must be well-formed');
        libxml_clear_errors();
        libxml_use_internal_errors(false);
        $this->assertStringContainsString('src="/api/get-asset.php?id=3&amp;token=TOKEN_abc"', $html);
    }

    // =========================================================================================
    // /share.php over HTTP (PHP built-in server)
    // =========================================================================================

    private static function bootServer(): void
    {
        if (self::$server !== null) {
            return;
        }
        require_once __DIR__ . '/../../../public/includes/sharing.php';
        self::$dir = sys_get_temp_dir() . '/sanctum-notes-share-' . bin2hex(random_bytes(6));
        mkdir(self::$dir, 0775, true);
        self::$dbPath = self::$dir . '/share.db';
        $db = notesOpenDb(self::$dbPath);
        notesEnsureShareColumns($db);
        $t = '2026-12-18T10:00:00Z';
        $db->exec("INSERT INTO users (username, email, password_hash, created_at, updated_at) VALUES ('owner', 'o@example.com', 'x', '$t', '$t')");
        $db->exec("INSERT INTO notebooks (owner_user_id, slug, name, created_at, updated_at) VALUES (1, 'private-notebook', 'Private Notebook', '$t', '$t')");
        $body = "Intro with **bold** and [[Secret Target|Alias Text]] and #public-tag.\n\n"
            . "<script>alert('xss')</script>\n\n"
            . "[bad](javascript:alert(1)) ![pic](/api/get-asset.php?id=1)\n\n"
            . "## Section\n\n- [x] done\n- [ ] open\n\n"
            . "| col | col2 |\n|---|---|\n| " . str_repeat('wide ', 30) . "| v |\n\n"
            . "```\n" . str_repeat('long_code_line_', 40) . "\n```\n\n"
            . 'https://example.com/' . str_repeat('verylongpath', 20) . "\n";
        $ins = $db->prepare(
            'INSERT INTO notes (notebook_id, slug, title, body_md, share_token, share_expires_at, share_allow_md, trashed_at,
                created_by_user_id, updated_by_user_id, created_at, updated_at)
             VALUES (1, :slug, :title, :body, :tok, :exp, :md, :trash, 1, 1, :t, :t)'
        );
        $rows = [
            ['ok', 'Quarterly Plan: <Draft> & Notes', $body, self::TOKEN, null, 1, null],
            ['nomd', 'No download', 'Body only.', self::TOKEN_NO_MD, null, 0, null],
            ['expired', 'Expired', 'x', self::TOKEN_EXPIRED, '2000-01-01T00:00:00Z', 1, null],
            ['trashed', 'Trashed', 'x', self::TOKEN_TRASHED, null, 1, $t],
            ['revoked', 'Revoked', 'x', null, null, 1, null],
            ['titled', 'Already', "# Already\n\nbody", 'titledTITLED0123456789abcdefghij', null, 1, null],
            ['empty', '', '', 'emptyEMPTY0123456789abcdefghijkl', '2999-01-01T00:00:00Z', 1, null],
        ];
        foreach ($rows as [$slug, $title, $b, $tok, $exp, $md, $trash]) {
            $ins->execute([':slug' => $slug, ':title' => $title, ':body' => $b, ':tok' => $tok, ':exp' => $exp, ':md' => $md, ':trash' => $trash, ':t' => $t]);
        }
        $db->exec("INSERT INTO note_tags (note_id, tag, normalized_tag, created_at) VALUES (1, 'public-tag', 'public-tag', '$t')");
        $db = null;

        $port = random_int(40001, 60000);
        self::$base = "http://127.0.0.1:$port";
        self::$server = new Process([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', __DIR__ . '/../../../public'], null, ['NOTES_DB_PATH' => self::$dbPath]);
        self::$server->start();
        $probe = new Client(['base_uri' => self::$base, 'http_errors' => false, 'timeout' => 5]);
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            try {
                $probe->get('/api/health.php');
                return;
            } catch (\Throwable) {
                usleep(100000);
            }
        }
        self::fail('PHP built-in server did not start');
    }

    private function share(array $query = [], string $method = 'GET'): ResponseInterface
    {
        self::bootServer();
        $c = new Client(['base_uri' => self::$base, 'http_errors' => false, 'timeout' => 10, 'allow_redirects' => false]);
        return $c->request($method, '/share.php', ['query' => $query]);
    }

    private function db(): PDO
    {
        self::bootServer();
        return notesOpenDb(self::$dbPath);
    }

    private function assertCommonHeaders(ResponseInterface $r): void
    {
        $this->assertSame('noindex, nofollow', $r->getHeaderLine('X-Robots-Tag'));
        $this->assertSame('no-referrer', $r->getHeaderLine('Referrer-Policy'));
        $this->assertSame('private, no-store', $r->getHeaderLine('Cache-Control'));
        $this->assertSame('nosniff', $r->getHeaderLine('X-Content-Type-Options'));
        $this->assertSame('DENY', $r->getHeaderLine('X-Frame-Options'));
        $csp = $r->getHeaderLine('Content-Security-Policy');
        $this->assertStringContainsString("default-src 'none'", $csp);
        $this->assertStringContainsString("script-src 'self'", $csp);
        $this->assertStringContainsString("img-src 'self'", $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        $this->assertStringNotContainsString('unsafe-inline', $csp);
    }

    private function assertNeutralShell(string $html): void
    {
        $this->assertMatchesRegularExpression('/<html lang="en" data-bs-theme="light" style="--share-accent:#[0-9a-f]{6}">/', $html);
        $this->assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $html);
        $this->assertStringContainsString('<link rel="stylesheet" href="/assets/css/share-public.css?v=1">', $html);
        $this->assertStringContainsString('<script src="/assets/js/share-public.js?v=1" defer></script>', $html);
        foreach (['data-skin-comp', 'assets/skins/', 'fonts.googleapis', 'fonts.gstatic', '/admin/', 'note-companion-bubble', 'note-rail', 'navbar', 'login', 'notes.css', 'cdn.'] as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase($forbidden, $html);
        }
        // No inline scripts: every <script> has a same-origin src and no body.
        preg_match_all('/<script\b[^>]*>(.*?)<\/script>/is', $html, $m, PREG_SET_ORDER);
        $this->assertCount(1, $m);
        $this->assertSame('', trim($m[0][1]));
        $this->assertSame(1, substr_count($html, 'style='), 'only the accent style attribute');
    }

    public function testShareValidTokenRendersNeutralPage(): void
    {
        $r = $this->share(['token' => self::TOKEN]);
        $this->assertSame(200, $r->getStatusCode());
        $this->assertSame('text/html; charset=utf-8', $r->getHeaderLine('Content-Type'));
        $this->assertCommonHeaders($r);
        $html = (string)$r->getBody();
        $this->assertNeutralShell($html);
        $this->assertStringContainsString('<title>Quarterly Plan: &lt;Draft&gt; &amp; Notes</title>', $html);
        $this->assertStringContainsString('<h1 class="share-title">Quarterly Plan: &lt;Draft&gt; &amp; Notes</h1>', $html);
        $this->assertStringContainsString('<time datetime="2026-12-18T10:00:00Z">Updated December 18, 2026</time>', $html);
        $this->assertStringContainsString('<li class="share-tag">#public-tag</li>', $html);
        $this->assertStringContainsString('<strong>bold</strong>', $html);
        $this->assertStringContainsString('<span class="share-wikilink">Alias Text</span>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(&#039;xss&#039;)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString("<script>alert", $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringContainsString('src="/api/get-asset.php?id=1&amp;token=' . self::TOKEN . '"', $html);
        $this->assertStringContainsString('<input type="checkbox" class="task-list-item-checkbox" disabled checked aria-label="Completed task">', $html);
        $this->assertStringContainsString('<a class="share-download" href="/share.php?token=' . self::TOKEN . '&amp;format=md" download>Download .md</a>', $html);
        $this->assertStringContainsString('<span class="share-credit">Shared with Sanctum Notes</span>', $html);
        $this->assertStringContainsString('data-share-copy data-share-url="/share.php?token=' . self::TOKEN . '" hidden>Copy link</button>', $html);
        // Private data never appears: no note id links, notebook name, owner or other titles.
        foreach (['Private Notebook', 'private-notebook', 'owner', 'o@example.com', 'Secret Target', 'note=', 'No download', 'Expired'] as $private) {
            $this->assertStringNotContainsString($private, $html);
        }
        // CSP hash matches the emitted accent declaration exactly.
        preg_match('/style="([^"]+)"/', $html, $sm);
        $this->assertStringContainsString("'sha256-" . base64_encode(hash('sha256', $sm[1], true)) . "'", $r->getHeaderLine('Content-Security-Policy'));
        $this->assertSame('--share-accent:#0047ff', $sm[1]);
    }

    public function testShareMissingRevokedExpiredTrashedAndMalformedAreIdentical404s(): void
    {
        $bodies = [];
        foreach ([
            'missing' => ['token' => self::TOKEN_MISSING],
            'revoked' => ['token' => self::TOKEN_REVOKED],
            'expired' => ['token' => self::TOKEN_EXPIRED],
            'trashed' => ['token' => self::TOKEN_TRASHED],
            'malformed' => ['token' => '<script>alert(1)</script>'],
            'short' => ['token' => 'abc'],
            'empty' => ['token' => ''],
            'absent' => [],
            'array' => ['token' => ['x']],
            'md on missing' => ['token' => self::TOKEN_MISSING, 'format' => 'md'],
        ] as $case => $q) {
            $r = $this->share($q);
            $this->assertSame(404, $r->getStatusCode(), $case);
            $this->assertSame('text/html; charset=utf-8', $r->getHeaderLine('Content-Type'), $case);
            $this->assertCommonHeaders($r);
            $bodies[$case] = (string)$r->getBody();
        }
        $this->assertCount(1, array_unique($bodies), 'every unavailable case must return the identical body');
        $html = reset($bodies);
        $this->assertNeutralShell($html);
        $this->assertStringContainsString('<h1 class="share-title">Note unavailable</h1>', $html);
        $this->assertStringContainsString('This link isn&#039;t available. It may have expired or been turned off.', $html);
        $this->assertStringNotContainsString('<a ', $html);
        $this->assertStringNotContainsString('script>alert', $html);
    }

    public function testShareMarkdownDownload(): void
    {
        foreach ([['format' => 'md'], ['download' => 'md'], ['format' => 'MD']] as $q) {
            $r = $this->share(['token' => self::TOKEN] + $q);
            $this->assertSame(200, $r->getStatusCode());
            $this->assertSame('text/markdown; charset=utf-8', $r->getHeaderLine('Content-Type'));
            $this->assertSame('attachment; filename="quarterly-plan-draft-notes.md"', $r->getHeaderLine('Content-Disposition'));
            $this->assertCommonHeaders($r);
            $md = (string)$r->getBody();
            $this->assertStringStartsWith("# Quarterly Plan: <Draft> & Notes\n\nIntro with **bold** and [[Secret Target|Alias Text]]", $md);
            $this->assertSame((string)strlen($md), $r->getHeaderLine('Content-Length'));
            $this->assertStringEndsWith("\n", $md);
            $this->assertStringNotContainsString('id:', $md); // no front matter with private ids
        }
        // Title already present as H1: not duplicated.
        $r = $this->share(['token' => 'titledTITLED0123456789abcdefghij', 'format' => 'md']);
        $this->assertSame("# Already\n\nbody\n", (string)$r->getBody());
        $this->assertSame('attachment; filename="already.md"', $r->getHeaderLine('Content-Disposition'));
        // Untitled note.
        $r = $this->share(['token' => 'emptyEMPTY0123456789abcdefghijkl', 'format' => 'md']);
        $this->assertSame("\n", (string)$r->getBody());
        $this->assertSame('attachment; filename="note.md"', $r->getHeaderLine('Content-Disposition'));
    }

    public function testShareMarkdownDownloadDisallowedIs404AndHidesLink(): void
    {
        $page = $this->share(['token' => self::TOKEN_NO_MD]);
        $this->assertSame(200, $page->getStatusCode());
        $this->assertStringNotContainsString('Download .md', (string)$page->getBody());
        $this->assertStringNotContainsString('share-download', (string)$page->getBody());
        $this->assertStringNotContainsString('share-tags', (string)$page->getBody());

        $unavailable = (string)$this->share(['token' => self::TOKEN_MISSING])->getBody();
        foreach (['format', 'download'] as $param) {
            $r = $this->share(['token' => self::TOKEN_NO_MD, $param => 'md']);
            $this->assertSame(404, $r->getStatusCode());
            $this->assertSame('text/html; charset=utf-8', $r->getHeaderLine('Content-Type'));
            $this->assertSame('', $r->getHeaderLine('Content-Disposition'));
            $this->assertSame($unavailable, (string)$r->getBody());
        }
        // Unknown formats just render the page.
        $this->assertSame(200, $this->share(['token' => self::TOKEN_NO_MD, 'format' => 'pdf'])->getStatusCode());
    }

    public function testShareUntitledNoteFallsBack(): void
    {
        $html = (string)$this->share(['token' => 'emptyEMPTY0123456789abcdefghijkl'])->getBody();
        $this->assertStringContainsString('<h1 class="share-title">Untitled note</h1>', $html);
        $this->assertStringContainsString("<div class=\"share-prose\">\n\n</div>", $html);
    }

    public function testShareAccentSettingIsValidatedAndInjectedSafely(): void
    {
        $db = $this->db();
        $cases = [
            '#7A0000' => '#7a0000',                          // valid dark red (>= 4.5:1)
            '#ffff00' => '#0047ff',                          // too light: fallback
            'red;}</style><script>alert(1)</script>' => '#0047ff',
            '"><script>' => '#0047ff',
            '#0a0' => '#0047ff',                             // #00aa00 is < 4.5:1
            '#036' => '#003366',                             // short hex normalised
        ];
        try {
            foreach ($cases as $stored => $expected) {
                notesSetSetting('share_accent', $stored, $db);
                foreach ([['token' => self::TOKEN], ['token' => self::TOKEN_MISSING]] as $q) {
                    $r = $this->share($q);
                    $html = (string)$r->getBody();
                    $this->assertStringContainsString('<html lang="en" data-bs-theme="light" style="--share-accent:' . $expected . '">', $html, $stored);
                    $this->assertStringContainsString("'sha256-" . base64_encode(hash('sha256', '--share-accent:' . $expected, true)) . "'", $r->getHeaderLine('Content-Security-Policy'));
                    $this->assertStringNotContainsString('alert(1)', $html);
                }
            }
        } finally {
            $db->exec("DELETE FROM app_settings WHERE key = 'share_accent'");
        }
    }

    public function testShareRateLimitedAndMethodGuard(): void
    {
        $db = $this->db();
        $r = $this->share(['token' => self::TOKEN], 'POST');
        $this->assertSame(405, $r->getStatusCode());
        $this->assertSame('GET, HEAD', $r->getHeaderLine('Allow'));
        $this->assertCommonHeaders($r);

        $head = $this->share(['token' => self::TOKEN], 'HEAD');
        $this->assertSame(200, $head->getStatusCode());

        $now = time();
        $ins = $db->prepare('INSERT INTO rate_limits (bucket_key, hit_at) VALUES (:k, :t)');
        $db->beginTransaction();
        for ($i = 0; $i < 130; $i++) {
            $ins->execute([':k' => 'public_share:127.0.0.1', ':t' => $now]);
        }
        $db->commit();
        try {
            $r = $this->share(['token' => self::TOKEN]);
            $this->assertSame(429, $r->getStatusCode());
            $this->assertGreaterThanOrEqual(1, (int)$r->getHeaderLine('Retry-After'));
            $this->assertCommonHeaders($r);
            $body = (string)$r->getBody();
            $this->assertStringContainsString('Too many requests', $body);
            $this->assertStringNotContainsString('Quarterly', $body);
        } finally {
            $db->exec("DELETE FROM rate_limits WHERE bucket_key = 'public_share:127.0.0.1'");
        }
        $this->assertSame(200, $this->share(['token' => self::TOKEN])->getStatusCode());
    }

    public function testShareDatabaseFailureIsNeutral503(): void
    {
        self::bootServer();
        $port = random_int(40001, 60000);
        // NOTES_DB_PATH pointing at a directory: the connection cannot be opened.
        $server = new Process([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', __DIR__ . '/../../../public'], null, ['NOTES_DB_PATH' => self::$dir]);
        $server->start();
        try {
            $c = new Client(['base_uri' => "http://127.0.0.1:$port", 'http_errors' => false, 'timeout' => 5]);
            $r = null;
            $deadline = microtime(true) + 5;
            while ($r === null && microtime(true) < $deadline) {
                try {
                    $r = $c->get('/share.php', ['query' => ['token' => self::TOKEN]]);
                } catch (\Throwable) {
                    usleep(100000);
                }
            }
            $this->assertNotNull($r);
            $this->assertSame(503, $r->getStatusCode());
            $this->assertCommonHeaders($r);
            $html = (string)$r->getBody();
            $this->assertStringContainsString('style="--share-accent:#0047ff"', $html);
            $this->assertStringContainsString('Temporarily unavailable', $html);
            $this->assertStringNotContainsString(self::$dir, $html);
            $this->assertStringNotContainsStringIgnoringCase('exception', $html);
        } finally {
            $server->stop(1);
        }
    }

    public function testShareStaticAssetsAreSelfContained(): void
    {
        $root = __DIR__ . '/../../../public';
        $css = (string)file_get_contents($root . '/assets/css/share-public.css');
        $js = (string)file_get_contents($root . '/assets/js/share-public.js');
        foreach ([$css, $js] as $src) {
            $this->assertDoesNotMatchRegularExpression('~(?:https?:)?//[a-z0-9.-]+\.[a-z]{2,}~i', $src, 'no external URLs / CDNs');
            $this->assertStringNotContainsString('@import', $src);
        }
        $this->assertStringNotContainsString('data-skin-comp', $css);
        $this->assertStringNotContainsString('--note-', $css);
        $this->assertStringContainsString('@media print', $css);
        $this->assertStringContainsString('@page', $css);
        $this->assertStringContainsString('a[href^="http"]::after', $css);
        $this->assertStringContainsString('max-width: 68ch', $css);
        // Every --share-* token from §11 is declared with the locked value.
        require_once __DIR__ . '/../../../public/includes/skin.php';
        $tokens = notesParseCssTokens($css, 'share');
        $expected = [
            'share-accent' => '#0047ff', 'share-bg' => '#f6f7f9', 'share-surface' => '#ffffff', 'share-text' => '#111418',
            'share-muted' => '#5b6470', 'share-border' => '#e3e6ea', 'share-code-bg' => '#f3f4f6', 'share-radius' => '12px',
        ];
        foreach ($expected as $k => $v) {
            $this->assertSame($v, $tokens[$k] ?? null, $k);
        }
        // §13.4 /share.php contrast rows.
        foreach ([['share-text', 'share-surface'], ['share-text', 'share-bg'], ['share-text', 'share-code-bg'], ['share-muted', 'share-surface'],
            ['share-muted', 'share-bg'], ['share-accent', 'share-surface'], ['share-accent', 'share-bg']] as [$fg, $bg]) {
            $this->assertGreaterThanOrEqual(4.5, notesHexContrastRatio($tokens[$fg], $tokens[$bg]), "$fg / $bg");
        }
        $this->assertStringNotContainsString('innerHTML', $js);
        $this->assertStringNotContainsString('eval(', $js);
    }

    public function testShareHeadlessChromeHasNoHorizontalOverflow(): void
    {
        $python = '/root/projects/sanctum-tasks/.venv/bin/python';
        $chrome = '/usr/bin/google-chrome';
        if (!is_executable($python) || !is_executable($chrome)) {
            $this->markTestSkipped('headless Chrome / Playwright venv not available');
        }
        self::bootServer();
        $script = sys_get_temp_dir() . '/notes-share-overflow-' . bin2hex(random_bytes(4)) . '.py';
        file_put_contents($script, <<<'PY'
        import json, sys
        from playwright.sync_api import sync_playwright
        url, chrome = sys.argv[1], sys.argv[2]
        out = []
        with sync_playwright() as p:
            b = p.chromium.launch(executable_path=chrome, args=['--no-sandbox'])
            for w, h in [(390, 844), (1280, 800)]:
                pg = b.new_page(viewport={'width': w, 'height': h})
                csp = []
                pg.on('console', lambda m: csp.append(m.text) if 'Content Security Policy' in m.text else None)
                pg.goto(url, wait_until='networkidle')
                out.append({
                    'w': w,
                    'overflow': pg.evaluate('document.documentElement.scrollWidth - document.documentElement.clientWidth'),
                    'accent': pg.evaluate("getComputedStyle(document.documentElement).getPropertyValue('--share-accent').trim()"),
                    'bg': pg.evaluate("getComputedStyle(document.body).backgroundColor"),
                    'csp': csp,
                })
                pg.close()
            b.close()
        print(json.dumps(out))
        PY);
        try {
            $p = new Process([$python, $script, self::$base . '/share.php?token=' . self::TOKEN, $chrome]);
            $p->setTimeout(120);
            $p->run();
            if (!$p->isSuccessful() && str_contains($p->getErrorOutput(), 'No module named')) {
                $this->markTestSkipped('playwright not installed');
            }
            $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());
            $res = json_decode(trim($p->getOutput()), true);
            $this->assertCount(2, $res);
            foreach ($res as $row) {
                $this->assertSame(0, $row['overflow'], 'horizontal overflow at ' . $row['w'] . 'px');
                $this->assertSame('#0047ff', $row['accent']);
                $this->assertSame('rgb(246, 247, 249)', $row['bg']);
                $this->assertSame([], $row['csp'], 'no CSP violations');
            }
        } finally {
            @unlink($script);
        }
        $this->assertFileDoesNotExist($script);
    }
}

