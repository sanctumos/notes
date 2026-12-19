<?php
// Sanctum Notes - shared admin page shell (head, top nav, drawer, bottom bar, footer, auth guard, flash).
// Contract: docs/VISUAL-SPEC.md §1 (routes, Settings tabs), §2 (attributes, overlay, context, nav),
// §4.3 (bottom bar), §7 (drawer) and §12 (companion include).

require_once __DIR__ . '/security_headers.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/skin.php';

const NOTES_BOOTSTRAP_CSS = 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css';
const NOTES_BOOTSTRAP_CSS_SRI = 'sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH';
const NOTES_BOOTSTRAP_JS = 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js';
const NOTES_BOOTSTRAP_JS_SRI = 'sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz';
const NOTES_ASSET_VERSION = '1';

/** `page` values allowed in data-companion-context (§2.3). */
const NOTES_CONTEXT_PAGES = ['notes', 'daily', 'inbox', 'agents', 'settings', 'import-export', 'companion'];

/** Thrown instead of header()+exit when notesTestMode() is on. */
class NotesPageRedirect extends RuntimeException
{
    public function __construct(public string $location, public int $status = 302)
    {
        parent::__construct('Redirect ' . $status . ' ' . $location);
    }
}

function notesE(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function notesRedirect(string $location, int $status = 302): void
{
    if (notesTestMode()) {
        throw new NotesPageRedirect($location, $status);
    }
    header('Location: ' . $location, true, $status);
    exit();
}

/** Only same-origin absolute paths are allowed as post-login destinations (no open redirects). */
function notesSafeNextPath(mixed $next, string $fallback = '/admin/index.php'): string
{
    if (!is_string($next) || $next === '' || $next[0] !== '/' || str_starts_with($next, '//')
        || preg_match('/[\\\\\x00-\x1f\x7f]/', $next) === 1) {
        return $fallback;
    }
    return $next;
}

/** Security headers for HTML admin pages (never cached). */
function notesSendPageHeaders(): void
{
    if (notesTestMode() || headers_sent()) {
        return;
    }
    notesSendSecurityHeaders(true);
    header('Content-Type: text/html; charset=utf-8');
}

function notesIsAdmin(?array $user): bool
{
    return $user !== null && ($user['role'] ?? '') === 'admin' && ($user['account_type'] ?? '') === 'human';
}

/**
 * Require a logged-in human session for an /admin/* page.
 * Unauthenticated (or agent) sessions go to /admin/login.php?next=<current path>; accounts flagged
 * `must_change_password` go to the login page's change-password step first.
 */
function notesRequirePage(?PDO $db = null): array
{
    notesSendPageHeaders();
    $user = notesCurrentUser($db);
    if ($user === null || $user['account_type'] !== 'human') {
        $next = notesSafeNextPath($_SERVER['REQUEST_URI'] ?? null);
        notesRedirect('/admin/login.php?next=' . rawurlencode($next));
    }
    if (!empty($user['must_change_password'])) {
        notesRedirect('/admin/login.php?step=change-password');
    }
    return $user;
}

// ------------------------------------------------------------ flash messages

function notesFlash(string $type, string $message): void
{
    notesStartSession();
    $_SESSION['notes_flash'][] = ['type' => $type, 'message' => $message];
}

/** @return list<array{type:string,message:string}> */
function notesTakeFlashes(): array
{
    notesStartSession();
    $out = is_array($_SESSION['notes_flash'] ?? null) ? array_values($_SESSION['notes_flash']) : [];
    unset($_SESSION['notes_flash']);
    return $out;
}

function notesCsrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . notesE(notesCsrfToken()) . '">';
}

// ------------------------------------------------------------ companion name (§12)

/** Bare companion name (`Archivist` by default). A configured `Ask X` value is reduced to `X`. */
function notesCompanionName(?string $configured = null): string
{
    $name = trim($configured ?? (string)NOTES_COMPANION_NAME);
    $name = trim((string)preg_replace('/^ask\s+/i', '', $name));
    return $name === '' ? 'Archivist' : $name;
}

/** Visible label / aria-label: `Ask {name}`. */
function notesCompanionLabel(?string $configured = null): string
{
    return 'Ask ' . notesCompanionName($configured);
}

// ------------------------------------------------------------ nav + context

/** @return list<array{key:string,label:string,href:string}> Exactly 3 items + Settings, in order (§2.4). No Today. */
function notesNavItems(): array
{
    return [
        ['key' => 'notes', 'label' => 'Notes', 'href' => '/admin/index.php'],
        ['key' => 'inbox', 'label' => 'Inbox', 'href' => '/admin/inbox.php'],
        ['key' => 'agents', 'label' => 'Agents', 'href' => '/admin/agents.php'],
        ['key' => 'settings', 'label' => 'Settings', 'href' => '/admin/settings.php'],
    ];
}

/** Which top-nav item is active for a page: Notes covers daily, Settings covers import-export. */
function notesNavKeyForPage(string $page): ?string
{
    return match ($page) {
        'notes', 'daily' => 'notes',
        'inbox' => 'inbox',
        'agents' => 'agents',
        'settings', 'import-export' => 'settings',
        default => null,
    };
}

/**
 * Normalised companion context with exactly the §2.3 keys (absent concepts are null, never omitted).
 *
 * @param array<string,mixed> $ctx
 * @return array{page:?string,note_id:?int,note_version:?int,notebook_id:?int,tag:?string,daily_date:?string,focused_proposal_id:?int}
 */
function notesCompanionContext(array $ctx): array
{
    $id = static fn($v) => (is_int($v) && $v > 0) || (is_string($v) && preg_match('/^[1-9]\d*$/', $v) === 1) ? (int)$v : null;
    $date = $ctx['daily_date'] ?? null;
    $validDate = is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) === 1
        && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    $tag = $ctx['tag'] ?? null;
    return [
        'page' => in_array($ctx['page'] ?? null, NOTES_CONTEXT_PAGES, true) ? $ctx['page'] : null,
        'note_id' => $id($ctx['note_id'] ?? null),
        'note_version' => $id($ctx['note_version'] ?? null),
        'notebook_id' => $id($ctx['notebook_id'] ?? null),
        'tag' => is_string($tag) && trim($tag) !== '' ? trim($tag) : null,
        'daily_date' => $validDate ? $date : null,
        'focused_proposal_id' => $id($ctx['focused_proposal_id'] ?? null),
    ];
}

/** The attribute-safe JSON for `main#note-main[data-companion-context]` (§2.3). */
function notesCompanionContextAttr(array $ctx): string
{
    return htmlspecialchars((string)json_encode(notesCompanionContext($ctx), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
}

/**
 * Pending Inbox counts, the same shape as `GET /api/inbox-count.php` (§2.4).
 * Works before any proposal exists (returns zeros) and never throws for a missing table.
 *
 * @return array{pending:int,captures:int,edits:int}
 */
function notesInboxCounts(?PDO $db = null): array
{
    try {
        $db = $db ?? notesGetDb();
        $row = $db->query(
            "SELECT COUNT(*) AS pending,
                    COALESCE(SUM(CASE WHEN proposal_type = 'capture' THEN 1 ELSE 0 END), 0) AS captures
             FROM proposals WHERE status = 'pending'"
        )->fetch(PDO::FETCH_ASSOC) ?: [];
    } catch (PDOException) {
        $row = [];
    }
    $pending = (int)($row['pending'] ?? 0);
    $captures = (int)($row['captures'] ?? 0);
    return ['pending' => $pending, 'captures' => $captures, 'edits' => $pending - $captures];
}

// ------------------------------------------------------------ render

/**
 * Emit the document head, top navbar and open `<main id="note-main">`.
 *
 * Options: skin (forced slug), context (array, §2.3), db (PDO), query (array, defaults to $_GET),
 * show_nav (bool, default true when there is a user), body_class (string), inbox_counts (array),
 * bottom_bar (bool, default: shown with the nav, except on the companion page),
 * back_href (string) / back_disabled (bool) for the bottom bar's `‹ Back`.
 */
function notesRenderHeader(string $pageTitle, string $page, array $user, array $options = []): void
{
    $db = $options['db'] ?? null;
    $hasUser = isset($user['id']);
    $skin = notesSkinNormalizeSlug($options['skin'] ?? null)
        ?? notesResolveSkin($hasUser ? $user : null, $options['query'] ?? null, $db);
    $meta = notesSkinMeta($skin);
    $showNav = ($options['show_nav'] ?? true) && $hasUser;
    $bottomBar = ($options['bottom_bar'] ?? true) && $showNav && $page !== 'companion';
    $ctx = notesCompanionContext(($options['context'] ?? []) + ['page' => $page]);
    $counts = $showNav ? ($options['inbox_counts'] ?? notesInboxCounts($db)) : ['pending' => 0, 'captures' => 0, 'edits' => 0];
    $title = trim($pageTitle) === '' ? 'Sanctum Notes' : $pageTitle . ' · Notes';
    $bodyClass = trim('note-app ' . ($bottomBar ? '' : 'note-app--no-bottom-bar ') . (string)($options['body_class'] ?? ''));

    $GLOBALS['__notes_layout'] = [
        'page' => $page, 'title' => $pageTitle, 'user' => $hasUser ? $user : null, 'skin' => $skin,
        'context' => $ctx, 'counts' => $counts, 'show_nav' => $showNav, 'bottom_bar' => $bottomBar,
        'back_href' => (string)($options['back_href'] ?? '/admin/index.php'),
        'back_disabled' => (bool)($options['back_disabled'] ?? false),
    ];

    echo "<!DOCTYPE html>\n";
    echo '<html lang="en" data-bs-theme="' . notesE($meta['theme']) . '" data-skin-comp="' . notesE($skin) . "\">\n<head>\n";
    echo "<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1, viewport-fit=cover\">\n";
    echo '<meta name="csrf-token" content="' . notesE(notesCsrfToken()) . "\">\n";
    echo '<title>' . notesE($title) . "</title>\n";
    echo '<link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 viewBox=%270 0 32 32%27%3E%3Crect width=%2732%27 height=%2732%27 rx=%276%27 fill=%27%230047ff%27/%3E%3Cpath d=%27M16 6l10 10-10 10L6 16z%27 fill=%27%23fff%27/%3E%3C/svg%3E">' . "\n";
    echo '<link rel="stylesheet" href="' . NOTES_BOOTSTRAP_CSS . '" integrity="' . NOTES_BOOTSTRAP_CSS_SRI . "\" crossorigin=\"anonymous\">\n";
    // Fonts load only for the active skin (§13.5.7).
    echo "<link rel=\"preconnect\" href=\"https://fonts.googleapis.com\">\n";
    echo "<link rel=\"preconnect\" href=\"https://fonts.gstatic.com\" crossorigin>\n";
    echo '<link rel="stylesheet" href="' . notesE($meta['fonts_href']) . "\">\n";
    echo '<link rel="stylesheet" href="/assets/css/notes.css?v=' . NOTES_ASSET_VERSION . "\">\n";
    echo '<link rel="stylesheet" href="' . notesE(notesSkinStylesheetHref($skin)) . "\">\n";
    echo "</head>\n";
    echo '<body class="' . notesE($bodyClass) . '" data-note-overlay="closed" data-note-page="' . notesE($page) . "\">\n";
    echo "<a class=\"visually-hidden-focusable note-skip-link\" href=\"#note-main\">Skip to content</a>\n";

    if ($showNav) {
        notesRenderNavbar($page, $pageTitle, $user, $skin, $counts);
    }
    notesRenderFlashes();
    echo '<main id="note-main" class="note-main" data-companion-context=\'' . notesCompanionContextAttr($ctx) . "'>\n";
}

/** Inbox pending badge: hidden at 0 and never renders "0" (§2.4). */
function notesInboxBadge(int $pending): string
{
    $pending = max(0, $pending);
    return '<span class="badge rounded-pill note-nav-badge" data-inbox-badge'
        . ($pending > 0 ? ' aria-label="' . $pending . ' pending"' : ' hidden') . '>'
        . ($pending > 0 ? $pending : '') . '</span>';
}

/**
 * `[◆ Notes]  Notes · Inbox (n) · Agents          ⚙ Settings` (Option B, §2.4).
 * Below 768px only the brand glyph and page title show (48px); navigation moves to the bottom bar.
 *
 * @param array{pending:int} $counts
 */
function notesRenderNavbar(string $page, string $pageTitle, array $user, string $skin, array $counts): void
{
    $active = notesNavKeyForPage($page);
    $pending = max(0, (int)($counts['pending'] ?? 0));
    $navTone = notesSkinMeta($skin)['navbar'];
    $items = notesNavItems();
    $settings = array_pop($items);
    $link = static function (array $item, string $prefix = '', string $suffix = '') use ($active): string {
        $on = $item['key'] === $active;
        return '<a class="nav-link' . ($on ? ' active' : '') . '" href="' . $item['href'] . '"'
            . ($on ? ' aria-current="page"' : '') . ' data-nav="' . $item['key'] . '">'
            . $prefix . notesE($item['label']) . $suffix . '</a>';
    };

    echo '<nav class="navbar navbar-expand ' . trim($navTone . ' note-navbar') . '" aria-label="Main">' . "\n";
    echo "<div class=\"container-fluid\">\n";
    echo "<a class=\"navbar-brand note-brand\" href=\"/admin/index.php\"><span class=\"note-brand__mark\" aria-hidden=\"true\">◆</span> Notes</a>\n";
    echo '<span class="note-navbar__title" aria-hidden="true">' . notesE($pageTitle) . "</span>\n";
    echo "<div class=\"note-navbar__nav\">\n<ul class=\"navbar-nav me-auto\">\n";
    foreach ($items as $item) {
        $badge = $item['key'] === 'inbox' ? ' ' . notesInboxBadge($pending) : '';
        echo '<li class="nav-item">' . $link($item, '', $badge) . "</li>\n";
    }
    echo "</ul>\n<ul class=\"navbar-nav ms-auto align-items-center\">\n";
    echo '<li class="nav-item">' . $link($settings, '<span aria-hidden="true">⚙</span> ') . "</li>\n";
    echo "<li class=\"nav-item dropdown\">\n";
    echo '<a class="nav-link dropdown-toggle note-user-menu note-ellipsis" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false" style="max-width:14rem">'
        . notesE($user['display_name'] ?? $user['username'] ?? 'Account') . "</a>\n";
    echo "<ul class=\"dropdown-menu dropdown-menu-end\">\n";
    echo '<li><span class="dropdown-item-text note-user-menu__meta">' . notesE($user['email'] ?? '') . "</span></li>\n";
    echo '<li><a class="dropdown-item" href="/admin/settings.php?tab=appearance">Skin: ' . notesE(notesSkinLabel($skin)) . "</a></li>\n";
    echo "<li><hr class=\"dropdown-divider\"></li>\n";
    echo '<li><form method="post" action="/admin/logout.php" class="m-0">' . notesCsrfField()
        . "<button type=\"submit\" class=\"dropdown-item\">Sign out</button></form></li>\n";
    echo "</ul>\n</li>\n</ul>\n</div>\n</div>\n</nav>\n";
}

function notesRenderFlashes(): void
{
    $flashes = notesTakeFlashes();
    if ($flashes === []) {
        return;
    }
    echo "<div class=\"note-page note-flashes\">\n";
    foreach ($flashes as $f) {
        $type = in_array($f['type'], ['success', 'danger', 'warning', 'info'], true) ? $f['type'] : 'info';
        echo '<div class="alert alert-' . $type . ' note-alert" role="' . ($type === 'danger' ? 'alert' : 'status') . '">'
            . notesE($f['message']) . "</div>\n";
    }
    echo "</div>\n";
}

/**
 * The Settings tab bar shared by settings.php and import-export.php (§1). Real links, not JS tabs;
 * the active tab carries aria-current="page".
 *
 * @return list<array{key:string,label:string,href:string}>
 */
function notesSettingsTabs(): array
{
    return [
        ['key' => 'appearance', 'label' => 'Appearance', 'href' => '/admin/settings.php?tab=appearance'],
        ['key' => 'share', 'label' => 'Share Links', 'href' => '/admin/settings.php?tab=share'],
        ['key' => 'webhooks', 'label' => 'Webhooks', 'href' => '/admin/settings.php?tab=webhooks'],
        ['key' => 'import-export', 'label' => 'Import / Export', 'href' => '/admin/import-export.php'],
    ];
}

function notesRenderSettingsTabs(string $active): void
{
    echo "<nav aria-label=\"Settings\"><ul class=\"nav nav-tabs note-settings-tabs\">\n";
    foreach (notesSettingsTabs() as $tab) {
        $on = $tab['key'] === $active;
        echo '<li class="nav-item"><a class="nav-link' . ($on ? ' active' : '') . '" href="' . notesE($tab['href']) . '"'
            . ($on ? ' aria-current="page"' : '') . ' data-tab="' . notesE($tab['key']) . '">' . notesE($tab['label']) . "</a></li>\n";
    }
    echo "</ul></nav>\n";
}

/**
 * Mobile bottom bar `‹ · Search · + · Today · Menu` (§4.3); hidden ≥ 768px by CSS.
 * Workspace pages (P5-2) drive `‹ Back` through back_href/back_disabled and take over Search/New in JS.
 */
function notesRenderBottomBar(string $page, int $pending, string $backHref = '/admin/index.php', bool $backDisabled = false, ?string $todayDate = null): void
{
    $todayCurrent = $page === 'daily' && ($todayDate === null || $todayDate === date('Y-m-d'));
    $item = static fn(string $icon, string $label): string => '<span class="note-bb__icon" aria-hidden="true">' . $icon
        . '</span><span class="note-bb__label">' . $label . '</span>';
    echo "<nav id=\"note-bottom-bar\" aria-label=\"Quick actions\">\n";
    echo $backDisabled
        ? '<a data-bb="back" role="link" aria-disabled="true">' . $item('‹', 'Back') . "</a>\n"
        : '<a data-bb="back" href="' . notesE($backHref) . '">' . $item('‹', 'Back') . "</a>\n";
    echo '<button type="button" data-bb="search" data-fallback-href="/admin/index.php">' . $item('⌕', 'Search') . "</button>\n";
    echo '<a data-bb="new" href="/admin/index.php?new=1&amp;mode=write">' . $item('＋', 'New') . "</a>\n";
    echo '<a data-bb="today" href="/admin/daily.php"' . ($todayCurrent ? ' aria-current="page"' : '') . '>' . $item('☀', 'Today') . "</a>\n";
    echo '<button type="button" data-bb="menu" data-bs-toggle="offcanvas" data-bs-target="#note-menu-sheet" aria-controls="note-menu-sheet"'
        . ' data-pending-dot="' . ($pending > 0 ? '1' : '0') . '"' . ($pending > 0 ? ' aria-label="Menu, ' . $pending . ' pending in Inbox"' : '') . '>'
        . $item('☰', 'Menu') . "</button>\n";
    echo "</nav>\n";
}

/** The bottom bar's `Menu` sheet: `Notes · Inbox (n) · Agents · Settings`, then the skin name and Sign out. */
function notesRenderMenuSheet(string $page, int $pending, string $skin): void
{
    $active = notesNavKeyForPage($page);
    echo "<div class=\"offcanvas offcanvas-bottom\" tabindex=\"-1\" id=\"note-menu-sheet\" aria-labelledby=\"note-menu-sheet-title\">\n";
    echo "<div class=\"offcanvas-header\"><h2 class=\"offcanvas-title h6\" id=\"note-menu-sheet-title\">Menu</h2>"
        . "<button type=\"button\" class=\"btn-close\" data-bs-dismiss=\"offcanvas\" aria-label=\"Close\"></button></div>\n";
    echo "<div class=\"offcanvas-body pt-0\">\n<ul class=\"nav flex-column\">\n";
    foreach (notesNavItems() as $item) {
        $on = $item['key'] === $active;
        $badge = $item['key'] === 'inbox' ? ' ' . notesInboxBadge($pending) : '';
        echo '<li class="nav-item"><a class="nav-link" href="' . $item['href'] . '"' . ($on ? ' aria-current="page"' : '')
            . ' data-menu-nav="' . $item['key'] . '">' . notesE($item['label']) . $badge . "</a></li>\n";
    }
    echo "</ul>\n<hr>\n";
    echo '<p class="note-muted mb-2">Skin: <a href="/admin/settings.php?tab=appearance">' . notesE(notesSkinLabel($skin)) . "</a></p>\n";
    echo '<form method="post" action="/admin/logout.php" class="m-0">' . notesCsrfField()
        . "<button type=\"submit\" class=\"btn btn-outline-secondary w-100\">Sign out</button></form>\n";
    echo "</div>\n</div>\n";
}

/**
 * The single shared drawer `#note-drawer` with exactly 3 tabs: Backlinks · History · {companion} (§7).
 * Without an open note, Backlinks and History are aria-disabled and the drawer opens on the companion tab.
 */
function notesRenderDrawer(bool $hasNote, ?string $companionName = null): void
{
    $name = notesCompanionName($companionName);
    $initial = $hasNote ? 'backlinks' : 'archivist';
    $tabs = [
        'backlinks' => ['Backlinks', 'No notes link here yet. Type <code>[[</code> in any note to link to it.'],
        'history' => ['History', 'Open a note to see its versions.'],
        'archivist' => [$name, notesE(notesCompanionLabel($companionName)) . ' is not connected yet.'],
    ];
    echo '<div class="offcanvas offcanvas-end" tabindex="-1" id="note-drawer" data-drawer-tab="' . $initial . '" aria-labelledby="note-drawer-title">' . "\n";
    echo "<div class=\"offcanvas-header\">\n<h2 class=\"visually-hidden\" id=\"note-drawer-title\">Note drawer</h2>\n";
    echo "<div class=\"note-drawer__tabs\" role=\"tablist\" aria-label=\"Drawer\">\n";
    foreach ($tabs as $key => [$label]) {
        $selected = $key === $initial;
        $disabled = !$hasNote && $key !== 'archivist';
        echo '<button type="button" role="tab" id="note-drawer-tab-' . $key . '" data-tab="' . $key . '" aria-controls="note-drawer-panel-' . $key . '"'
            . ' aria-selected="' . ($selected ? 'true' : 'false') . '" tabindex="' . ($selected ? '0' : '-1') . '"'
            . ($disabled ? ' aria-disabled="true"' : '') . '>' . notesE($label) . "</button>\n";
    }
    echo "</div>\n";
    echo "<a class=\"btn btn-sm btn-link note-drawer__expand\" href=\"/admin/companion.php\" data-companion-expand><span aria-hidden=\"true\">⤢</span> Expand</a>\n";
    echo "<button type=\"button\" class=\"btn-close\" data-bs-dismiss=\"offcanvas\" aria-label=\"Close\"></button>\n</div>\n";
    echo "<div class=\"offcanvas-body\">\n";
    foreach ($tabs as $key => [, $empty]) {
        echo '<section role="tabpanel" id="note-drawer-panel-' . $key . '" aria-labelledby="note-drawer-tab-' . $key . '" data-panel="' . $key . '"'
            . ($key === $initial ? '' : ' hidden') . '><p class="note-drawer__empty">' . $empty . "</p></section>\n";
    }
    echo "</div>\n</div>\n";
}

/**
 * Close `<main>`, then render the bottom bar + Menu sheet, the shared drawer, toasts, scripts and
 * (when the file exists) the P5-4 companion include `public/admin/_ask_companion.php`.
 *
 * Options: chrome (bool, default true), scripts (list of module URLs), companion_include (path override for tests).
 */
function notesRenderFooter(array $options = []): void
{
    $state = $GLOBALS['__notes_layout'] ?? [];
    $chrome = ($options['chrome'] ?? true) && !empty($state['show_nav']);
    $counts = $state['counts'] ?? ['pending' => 0];
    $page = (string)($state['page'] ?? '');
    echo "</main>\n";
    echo "<div id=\"note-toasts\" class=\"note-toast-stack\" aria-live=\"polite\" aria-atomic=\"true\"></div>\n";
    if ($chrome) {
        if (!empty($state['bottom_bar'])) {
            notesRenderBottomBar(
                $page,
                (int)$counts['pending'],
                (string)$state['back_href'],
                (bool)$state['back_disabled'],
                $state['context']['daily_date'] ?? null
            );
        }
        notesRenderMenuSheet($page, (int)$counts['pending'], (string)($state['skin'] ?? NOTES_DEFAULT_SKIN));
        notesRenderDrawer(($state['context']['note_id'] ?? null) !== null);
    }
    echo '<script src="' . NOTES_BOOTSTRAP_JS . '" integrity="' . NOTES_BOOTSTRAP_JS_SRI . "\" crossorigin=\"anonymous\"></script>\n";
    echo "<script>\n" . notesShellScript() . "</script>\n";
    foreach ((array)($options['scripts'] ?? []) as $src) {
        echo '<script type="module" src="' . notesE($src) . "\"></script>\n";
    }
    $companion = $options['companion_include'] ?? dirname(__DIR__) . '/admin/_ask_companion.php';
    if ($chrome && $page !== 'companion' && is_string($companion) && file_exists($companion)) {
        include $companion;
    }
    echo "</body>\n</html>\n";
}

/**
 * Shell behaviour (vanilla JS, no build step):
 * - overlay state: an open-count over Bootstrap show/hidden offcanvas+modal events toggles
 *   body[data-note-overlay="open|closed"] (§2.2);
 * - drawer tabs (exactly 3) + `window.NotesShell.openDrawer(tab)`; `⤢ Expand` carries the context;
 * - Inbox badge + Menu dot polled every 60s from GET /api/inbox-count.php (§2.4);
 * - bottom bar: Search opens #cmdk-modal when present, and the bar hides while the keyboard is up (§4.3).
 */
function notesShellScript(): string
{
    return <<<'JS'
(function () {
  'use strict';
  var body = document.body;
  var openCount = 0;
  function setOverlay() { body.setAttribute('data-note-overlay', openCount > 0 ? 'open' : 'closed'); }
  ['show.bs.offcanvas', 'show.bs.modal'].forEach(function (ev) {
    document.addEventListener(ev, function () { openCount++; setOverlay(); });
  });
  ['hidden.bs.offcanvas', 'hidden.bs.modal'].forEach(function (ev) {
    document.addEventListener(ev, function () { openCount = Math.max(0, openCount - 1); setOverlay(); });
  });

  var drawer = document.getElementById('note-drawer');
  function context() {
    var main = document.getElementById('note-main');
    try { return JSON.parse(main ? main.getAttribute('data-companion-context') : '{}') || {}; } catch (e) { return {}; }
  }
  function selectTab(name) {
    if (!drawer) { return false; }
    var tab = drawer.querySelector('[role="tab"][data-tab="' + name + '"]');
    if (!tab || tab.getAttribute('aria-disabled') === 'true') { return false; }
    drawer.querySelectorAll('[role="tab"]').forEach(function (t) {
      var on = t === tab;
      t.setAttribute('aria-selected', on ? 'true' : 'false');
      t.tabIndex = on ? 0 : -1;
    });
    drawer.querySelectorAll('[role="tabpanel"]').forEach(function (p) { p.hidden = p.getAttribute('data-panel') !== name; });
    drawer.setAttribute('data-drawer-tab', name);
    try { localStorage.setItem('note.drawerTab', name); } catch (e) {}
    return true;
  }
  if (drawer) {
    drawer.addEventListener('click', function (e) {
      var tab = e.target.closest('[role="tab"]');
      if (tab) { selectTab(tab.getAttribute('data-tab')); }
      var expand = e.target.closest('[data-companion-expand]');
      if (expand) { expand.href = '/admin/companion.php?ctx=' + encodeURIComponent(JSON.stringify(context())); }
    });
    drawer.addEventListener('keydown', function (e) {
      if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') { return; }
      var tabs = Array.prototype.slice.call(drawer.querySelectorAll('[role="tab"]:not([aria-disabled="true"])'));
      var i = tabs.indexOf(document.activeElement);
      if (i < 0) { return; }
      var next = tabs[(i + (e.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
      selectTab(next.getAttribute('data-tab')); next.focus(); e.preventDefault();
    });
  }
  window.NotesShell = {
    context: context,
    setContext: function (patch) {
      var main = document.getElementById('note-main');
      if (main) { main.setAttribute('data-companion-context', JSON.stringify(Object.assign(context(), patch || {}))); }
    },
    openDrawer: function (tab) {
      if (!drawer || !window.bootstrap) { return; }
      var last = null;
      try { last = localStorage.getItem('note.drawerTab'); } catch (e) {}
      if (!selectTab(tab || last || 'backlinks')) { selectTab('archivist'); }
      window.bootstrap.Offcanvas.getOrCreateInstance(drawer).show();
    }
  };

  function applyCount(pending) {
    pending = Math.max(0, parseInt(pending, 10) || 0);
    document.querySelectorAll('[data-inbox-badge]').forEach(function (b) {
      b.textContent = pending > 0 ? String(pending) : '';
      b.hidden = pending === 0;
      if (pending > 0) { b.setAttribute('aria-label', pending + ' pending'); } else { b.removeAttribute('aria-label'); }
    });
    document.querySelectorAll('[data-bb="menu"]').forEach(function (m) { m.setAttribute('data-pending-dot', pending > 0 ? '1' : '0'); });
  }
  function poll() {
    if (!document.querySelector('[data-inbox-badge]') || !window.fetch) { return; }
    fetch('/api/inbox-count.php', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (j) { if (j) { applyCount(j.pending !== undefined ? j.pending : (j.data || {}).pending); } })
      .catch(function () {});
  }
  setInterval(poll, 60000);

  var bar = document.getElementById('note-bottom-bar');
  if (bar) {
    var search = bar.querySelector('[data-bb="search"]');
    if (search) {
      search.addEventListener('click', function () {
        var modal = document.getElementById('cmdk-modal');
        if (modal && window.bootstrap) { window.bootstrap.Modal.getOrCreateInstance(modal).show(); }
        else { window.location.href = search.getAttribute('data-fallback-href'); }
      });
    }
    if (window.visualViewport) {
      window.visualViewport.addEventListener('resize', function () {
        var typing = document.activeElement && /^(TEXTAREA|INPUT)$/.test(document.activeElement.tagName);
        bar.setAttribute('data-keyboard', typing && window.visualViewport.height < window.innerHeight * 0.75 ? '1' : '0');
      });
    }
  }
})();
JS;
}
