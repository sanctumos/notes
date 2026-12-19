<?php
// Sanctum Notes - public, neutral, read-only share page (P4-2). Contract: docs/VISUAL-SPEC.md §11.
//
//   GET /share.php?token=<token>              rendered note (neutral typography, never the admin skin)
//   GET /share.php?token=<token>&format=md    raw Markdown download (also &download=md) when share_allow_md = 1
//
// Unknown, malformed, revoked, expired and trashed tokens all get the same 404 body (no enumeration oracle).
// The page emits no admin chrome, no note ids, no /admin/ links and no inline <script>.

declare(strict_types=1);

require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/security_headers.php';
require_once __DIR__ . '/includes/rate_limit.php';
require_once __DIR__ . '/includes/sharing.php';
require_once __DIR__ . '/includes/skin.php';
require_once __DIR__ . '/includes/markdown_render.php';

const NOTES_SHARE_RATE_MAX = 120;
const NOTES_SHARE_RATE_WINDOW = 60;
const NOTES_SHARE_ASSET_VERSION = '1';

function notesShareEsc(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Headers sent on every response (HTML, Markdown and errors). */
function notesShareSendHeaders(string $accent): void
{
    notesSendSecurityHeaders();
    // The only inline style is the validated accent on <html>; allow exactly that attribute value by hash.
    $styleHash = base64_encode(hash('sha256', '--share-accent:' . $accent, true));
    header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-hashes' 'sha256-"
        . $styleHash . "'; img-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: private, no-store');
}

/** The neutral document shell shared by the note view and every error page. */
function notesShareShell(string $accent, string $title, string $article): string
{
    $v = NOTES_SHARE_ASSET_VERSION;
    return '<!doctype html>' . "\n"
        . '<html lang="en" data-bs-theme="light" style="--share-accent:' . notesShareEsc($accent) . '">' . "\n"
        . "<head>\n"
        . '<meta charset="utf-8">' . "\n"
        . '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n"
        . '<meta name="robots" content="noindex, nofollow">' . "\n"
        . '<meta name="referrer" content="no-referrer">' . "\n"
        . '<title>' . notesShareEsc($title) . "</title>\n"
        . '<link rel="stylesheet" href="/assets/css/share-public.css?v=' . $v . '">' . "\n"
        . '<script src="/assets/js/share-public.js?v=' . $v . '" defer></script>' . "\n"
        . "</head>\n"
        . '<body class="share-page">' . "\n"
        . '<main class="share-shell">' . "\n" . $article . "\n</main>\n"
        . "</body>\n</html>\n";
}

function notesShareMessagePage(string $accent, int $status, string $heading, string $message, array $extraHeaders = []): never
{
    http_response_code($status);
    foreach ($extraHeaders as $name => $value) {
        header($name . ': ' . $value);
    }
    header('Content-Type: text/html; charset=utf-8');
    echo notesShareShell($accent, $heading, '<article class="share-card share-card--message">' . "\n"
        . '<h1 class="share-title">' . notesShareEsc($heading) . "</h1>\n"
        . '<p class="share-message">' . notesShareEsc($message) . "</p>\n</article>");
    exit();
}

function notesShareUnavailable(string $accent): never
{
    notesShareMessagePage($accent, 404, 'Note unavailable', "This link isn't available. It may have expired or been turned off.");
}

/** "December 18, 2026" from a stored UTC timestamp ('' when unparsable). */
function notesShareHumanDate(?string $utc): string
{
    try {
        return $utc ? (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->format('F j, Y') : '';
    } catch (Throwable) {
        return '';
    }
}

/** ASCII download name derived from the title: "{slug}.md". */
function notesShareFileName(string $title): string
{
    $ascii = strtolower((string)preg_replace('/[^A-Za-z0-9]+/', '-', $title));
    $ascii = trim(substr(trim($ascii, '-'), 0, 80), '-');
    return ($ascii === '' ? 'note' : $ascii) . '.md';
}

/** Raw Markdown for download: the body, preceded by "# Title" unless the body already opens with that heading. */
function notesShareMarkdownDocument(array $share): string
{
    $title = trim((string)$share['title']);
    $body = str_replace(["\r\n", "\r"], "\n", (string)$share['body_md']);
    $first = trim(explode("\n", ltrim($body), 2)[0]);
    if ($title !== '' && $first !== '# ' . $title) {
        $body = '# ' . $title . "\n\n" . ltrim($body, "\n");
    }
    return rtrim($body) . "\n";
}

// ---------------------------------------------------------------------------------------------

$accent = NOTES_DEFAULT_SHARE_ACCENT;
try {
    $pdo = notesGetDb();
    $accent = notesGetShareAccent($pdo);
} catch (Throwable) {
    $pdo = null;
}
notesShareSendHeaders($accent);

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method !== 'GET' && $method !== 'HEAD') {
    notesShareMessagePage($accent, 405, 'Method not allowed', 'This page can only be read.', ['Allow' => 'GET, HEAD']);
}
if ($pdo === null) {
    notesShareMessagePage($accent, 503, 'Temporarily unavailable', 'Please try again in a moment.');
}

try {
    notesRequireRateLimit($pdo, 'public_share:' . (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'), NOTES_SHARE_RATE_MAX, NOTES_SHARE_RATE_WINDOW);
    $token = isset($_GET['token']) && is_string($_GET['token']) ? $_GET['token'] : '';
    $share = $token === '' ? null : notesResolveShareToken($pdo, $token);
} catch (NotesRateLimitException $e) {
    notesShareMessagePage($accent, 429, 'Too many requests', 'Please wait a moment and try again.', ['Retry-After' => (string)$e->retryAfter]);
} catch (Throwable) {
    notesShareMessagePage($accent, 503, 'Temporarily unavailable', 'Please try again in a moment.');
}

if ($share === null) {
    notesShareUnavailable($accent);
}

$format = '';
foreach (['format', 'download'] as $param) {
    if (isset($_GET[$param]) && is_string($_GET[$param]) && $_GET[$param] !== '') {
        $format = strtolower($_GET[$param]);
        break;
    }
}

if ($format === 'md') {
    if (!$share['allow_md']) {
        notesShareUnavailable($accent);
    }
    $doc = notesShareMarkdownDocument($share);
    $name = notesShareFileName((string)$share['title']);
    header('Content-Type: text/markdown; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . strlen($doc));
    echo $doc;
    exit();
}

$title = trim((string)$share['title']) !== '' ? (string)$share['title'] : 'Untitled note';
$updated = notesShareHumanDate($share['updated_at'] ?? null);
$body = notesRenderMarkdown((string)$share['body_md'], ['mode' => 'public', 'share_token' => $token]);
$shareHref = '/share.php?token=' . rawurlencode($token);

$tags = '';
foreach ($share['tags'] as $tag) {
    $tags .= '<li class="share-tag">#' . notesShareEsc((string)$tag) . '</li>';
}

$article = '<article class="share-card">' . "\n"
    . '<header class="share-header">' . "\n"
    . '<h1 class="share-title">' . notesShareEsc($title) . "</h1>\n"
    . '<div class="share-meta">'
    . ($updated !== '' ? '<time datetime="' . notesShareEsc((string)$share['updated_at']) . '">Updated ' . notesShareEsc($updated) . '</time>' : '')
    . '<button type="button" class="share-copy" data-share-copy data-share-url="' . notesShareEsc($shareHref) . '" hidden>Copy link</button>'
    . '<span class="share-copy-status" role="status" aria-live="polite"></span>'
    . "</div>\n"
    . ($tags !== '' ? '<ul class="share-tags" aria-label="Tags">' . $tags . "</ul>\n" : '')
    . "</header>\n"
    . '<div class="share-prose">' . "\n" . $body . "\n</div>\n"
    . '<footer class="share-footer">'
    . ($share['allow_md'] ? '<a class="share-download" href="' . notesShareEsc($shareHref . '&format=md') . '" download>Download .md</a>' : '')
    . '<span class="share-credit">Shared with Sanctum Notes</span>'
    . "</footer>\n"
    . '</article>';

http_response_code(200);
header('Content-Type: text/html; charset=utf-8');
echo notesShareShell($accent, $title, $article);
