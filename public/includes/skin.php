<?php
// Sanctum Notes - skin catalog, resolver, share accent and WCAG contrast helpers.
// Contract: docs/VISUAL-SPEC.md §2.1 (resolution), §11 (--share-accent) and §13 (--note-* tokens + contrast).
// Same slugs/labels as Calendar, Tasks, CRM and Invoicing.

require_once __DIR__ . '/auth.php';

const NOTES_DEFAULT_SKIN = 'hey';
const NOTES_DEFAULT_SHARE_ACCENT = '#0047ff';
const NOTES_MIN_TEXT_CONTRAST = 4.5;
const NOTES_MIN_UI_CONTRAST = 3.0;

/**
 * Skin catalog keyed by slug (display order).
 *
 * @return array<string, array{slug:string,label:string,description:string,theme:string,navbar:string,fonts_href:string}>
 */
function notesSkinCatalog(): array
{
    $fonts = 'https://fonts.googleapis.com/css2?';
    $mono = 'family=IBM+Plex+Mono:wght@400;500;600';
    return [
        'hey' => [
            'slug' => 'hey',
            'label' => 'HEY Bold',
            'description' => 'High contrast, stamp-framed cards, electric blue accent.',
            'theme' => 'light',
            'navbar' => 'navbar-light',
            'fonts_href' => $fonts . 'family=Fraunces:opsz,wght@9..144,700;9..144,800&family=IBM+Plex+Sans:wght@400;600;700&' . $mono . '&display=swap',
        ],
        'ledger' => [
            'slug' => 'ledger',
            'label' => 'Ledger & Ink',
            'description' => 'Cream paper, editorial serif, muted inks.',
            'theme' => 'light',
            'navbar' => 'navbar-light',
            'fonts_href' => $fonts . 'family=Crimson+Pro:ital,wght@0,400;0,500;0,600;0,700;1,400&' . $mono . '&display=swap',
        ],
        'brutalist' => [
            'slug' => 'brutalist',
            'label' => 'Brutalist Signal',
            'description' => 'Concrete gray, zero radius, monospace prose, big headings.',
            'theme' => 'light',
            'navbar' => 'navbar-light',
            'fonts_href' => $fonts . 'family=Barlow+Condensed:wght@400;500;600;700&' . $mono . '&family=Teko:wght@500;600&display=swap',
        ],
        'obsidian' => [
            'slug' => 'obsidian',
            'label' => 'Obsidian Focus',
            'description' => 'OLED dark, warm cream type, gold accent.',
            'theme' => 'dark',
            'navbar' => '',
            'fonts_href' => $fonts . 'family=Crimson+Pro:wght@600;700&family=Source+Sans+3:wght@400;600&' . $mono . '&display=swap',
        ],
    ];
}

/** @return list<string> */
function notesSkinSlugs(): array
{
    return array_keys(notesSkinCatalog());
}

/** Lower-cased known slug, or null for anything unknown/empty. */
function notesSkinNormalizeSlug(mixed $slug): ?string
{
    if (!is_string($slug)) {
        return null;
    }
    $s = strtolower(trim($slug));
    return in_array($s, notesSkinSlugs(), true) ? $s : null;
}

/** Catalog entry for a slug (unknown slugs give the default skin's entry). */
function notesSkinMeta(mixed $slug): array
{
    return notesSkinCatalog()[notesSkinNormalizeSlug($slug) ?? NOTES_DEFAULT_SKIN];
}

function notesSkinLabel(mixed $slug): string
{
    return notesSkinMeta($slug)['label'];
}

/** `dark` for obsidian, `light` for the other three (§2.1). */
function notesSkinBootstrapTheme(mixed $slug): string
{
    return notesSkinMeta($slug)['theme'];
}

/** `?preview_skin=` is honoured only for active human admins (§2.1). */
function notesSkinCanPreview(?array $user): bool
{
    return $user !== null
        && ($user['role'] ?? '') === 'admin'
        && ($user['account_type'] ?? '') === 'human'
        && ($user['status'] ?? 'active') === 'active';
}

/**
 * Resolution chain: `?preview_skin=` (admins only, never persisted) -> users.skin_slug
 * -> app_settings['default_skin_slug'] -> `hey`. Unknown slugs fall through to the next step.
 *
 * @param array<string,mixed>|null $query defaults to $_GET
 */
function notesResolveSkin(?array $user = null, ?array $query = null, ?PDO $db = null): string
{
    $query = $query ?? $_GET;
    if (notesSkinCanPreview($user)) {
        $preview = notesSkinNormalizeSlug($query['preview_skin'] ?? null);
        if ($preview !== null) {
            return $preview;
        }
    }
    $own = notesSkinNormalizeSlug($user['skin_slug'] ?? null);
    if ($own !== null) {
        return $own;
    }
    return notesGetDefaultSkin($db);
}

function notesGetDefaultSkin(?PDO $db = null): string
{
    return notesSkinNormalizeSlug(notesGetSetting('default_skin_slug', null, $db)) ?? NOTES_DEFAULT_SKIN;
}

/** @throws InvalidArgumentException for an unknown slug */
function notesSetDefaultSkin(string $slug, ?PDO $db = null): string
{
    $normalized = notesSkinNormalizeSlug($slug);
    if ($normalized === null) {
        throw new InvalidArgumentException('Unknown skin.');
    }
    notesSetSetting('default_skin_slug', $normalized, $db);
    return $normalized;
}

/**
 * Save a user's own skin. Empty/null clears it (falls back to the site default).
 *
 * @throws InvalidArgumentException for an unknown slug or missing user
 */
function notesSaveUserSkin(int $userId, ?string $slug, ?PDO $db = null): ?string
{
    $normalized = null;
    if ($slug !== null && trim($slug) !== '') {
        $normalized = notesSkinNormalizeSlug($slug);
        if ($normalized === null) {
            throw new InvalidArgumentException('Unknown skin.');
        }
    }
    if (notesUpdateUser($userId, ['skin_slug' => $normalized], $db) === null) {
        throw new InvalidArgumentException('User not found.');
    }
    return $normalized;
}

function notesSkinStylesheetHref(mixed $slug): string
{
    return '/assets/skins/' . notesSkinMeta($slug)['slug'] . '.css?v=1';
}

function notesSkinCssPath(mixed $slug, ?string $skinDir = null): string
{
    return ($skinDir ?? dirname(__DIR__) . '/assets/skins') . '/' . notesSkinMeta($slug)['slug'] . '.css';
}

/**
 * `--note-*` custom properties declared in a skin stylesheet (first declaration wins).
 * The skin file is the single source of truth, so Settings previews and the contrast audit never drift.
 *
 * @return array<string,string> token name (without leading dashes) => value
 */
function notesSkinTokens(mixed $slug, ?string $skinDir = null): array
{
    $path = notesSkinCssPath($slug, $skinDir);
    $css = is_file($path) ? (string)file_get_contents($path) : '';
    return notesParseCssTokens($css, 'note');
}

/** @return array<string,string> */
function notesParseCssTokens(string $css, string $prefix = 'note'): array
{
    $css = (string)preg_replace('#/\*.*?\*/#s', '', $css);
    preg_match_all('/--(' . preg_quote($prefix, '/') . '-[a-z0-9-]+)\s*:\s*([^;}]+)/i', $css, $m, PREG_SET_ORDER);
    $out = [];
    foreach ($m as $hit) {
        $name = strtolower($hit[1]);
        if (!isset($out[$name])) {
            $out[$name] = trim($hit[2]);
        }
    }
    return $out;
}

// ------------------------------------------------------------ colour maths (WCAG 2.x, §13.4)

/** `#abc` / `#aabbcc` (any case, optional #) -> `#aabbcc`; null when invalid. */
function notesNormalizeHex(string $hex): ?string
{
    $h = ltrim(strtolower(trim($hex)), '#');
    if (preg_match('/^[0-9a-f]{3}$/', $h) === 1) {
        $h = $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2];
    }
    return preg_match('/^[0-9a-f]{6}$/', $h) === 1 ? '#' . $h : null;
}

/**
 * @return array{0:int,1:int,2:int}
 * @throws InvalidArgumentException
 */
function notesHexToRgb(string $hex): array
{
    $n = notesNormalizeHex($hex);
    if ($n === null) {
        throw new InvalidArgumentException('Invalid hex colour: ' . $hex);
    }
    return [(int)hexdec(substr($n, 1, 2)), (int)hexdec(substr($n, 3, 2)), (int)hexdec(substr($n, 5, 2))];
}

/** @param array{0:int|float,1:int|float,2:int|float} $rgb */
function notesRgbToHex(array $rgb): string
{
    return sprintf('#%02x%02x%02x', ...array_map(static fn($c) => max(0, min(255, (int)round($c))), $rgb));
}

/** WCAG 2.x relative luminance of an sRGB triplet (0..255), with the spec's 0.03928 threshold. */
function notesRelativeLuminance(array $rgb): float
{
    $lin = array_map(static function ($c): float {
        $s = $c / 255;
        return $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
    }, $rgb);
    return 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
}

/**
 * WCAG contrast ratio (1..21) between two hex colours. Order does not matter.
 *
 * @throws InvalidArgumentException for invalid hex
 */
function notesHexContrastRatio(string $hexA, string $hexB): float
{
    $a = notesRelativeLuminance(notesHexToRgb($hexA));
    $b = notesRelativeLuminance(notesHexToRgb($hexB));
    return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
}

/** CSS `color-mix(in srgb, $a $pct%, $b)` for opaque hex colours. */
function notesMixHex(string $a, float $pct, string $b): string
{
    $ra = notesHexToRgb($a);
    $rb = notesHexToRgb($b);
    $w = max(0.0, min(100.0, $pct)) / 100;
    return notesRgbToHex([$ra[0] * $w + $rb[0] * (1 - $w), $ra[1] * $w + $rb[1] * (1 - $w), $ra[2] * $w + $rb[2] * (1 - $w)]);
}

/**
 * Composite a CSS colour (`#hex` or `rgba(r,g,b,a)`) over an opaque hex background.
 *
 * @throws InvalidArgumentException for unsupported colours
 */
function notesCompositeOver(string $color, string $bgHex): string
{
    $color = trim($color);
    if (preg_match('/^rgba?\(\s*([\d.]+)\s*,\s*([\d.]+)\s*,\s*([\d.]+)\s*(?:,\s*([\d.]+)\s*)?\)$/i', $color, $m) === 1) {
        $alpha = isset($m[4]) && $m[4] !== '' ? (float)$m[4] : 1.0;
        $bg = notesHexToRgb($bgHex);
        return notesRgbToHex([
            (float)$m[1] * $alpha + $bg[0] * (1 - $alpha),
            (float)$m[2] * $alpha + $bg[1] * (1 - $alpha),
            (float)$m[3] * $alpha + $bg[2] * (1 - $alpha),
        ]);
    }
    $hex = notesNormalizeHex($color);
    if ($hex === null) {
        throw new InvalidArgumentException('Unsupported colour: ' . $color);
    }
    return $hex;
}

/** The colour of a focus-ring declaration (`0 0 0 2px #e8a838`, `3px solid #000`): its last hex. */
function notesFocusRingColor(string $ring): ?string
{
    if (preg_match_all('/#[0-9a-f]{3,6}\b/i', $ring, $m) === 0) {
        return null;
    }
    return notesNormalizeHex((string)end($m[0]));
}

/**
 * Recompute every §13.4 row for one skin from its stylesheet tokens.
 * Translucent tokens are composited over `--note-bg-surface` first.
 *
 * @param array<string,string> $t tokens from notesSkinTokens()
 * @return list<array{pair:string,fg:string,bg:string,ratio:float,min:float,ok:bool}>
 */
function notesSkinContrastRows(array $t): array
{
    $surface = notesCompositeOver($t['note-bg-surface'] ?? '', '#ffffff');
    $c = static fn(string $name): string => notesCompositeOver($t[$name] ?? '', $surface);
    $rows = [];
    $add = static function (string $pair, string $fg, string $bg, float $min) use (&$rows): void {
        $ratio = notesHexContrastRatio($fg, $bg);
        $rows[] = ['pair' => $pair, 'fg' => $fg, 'bg' => $bg, 'ratio' => round($ratio, 2), 'min' => $min, 'ok' => $ratio >= $min];
    };
    $T = NOTES_MIN_TEXT_CONTRAST;
    $U = NOTES_MIN_UI_CONTRAST;

    // Text (>= 4.5:1)
    foreach (['bg-surface', 'bg-app', 'bg-soft', 'bg-elevated'] as $bg) {
        $add("text-primary / $bg", $c('note-text-primary'), $c("note-$bg"), $T);
    }
    foreach (['bg-surface', 'bg-soft'] as $bg) {
        $add("text-secondary / $bg", $c('note-text-secondary'), $c("note-$bg"), $T);
    }
    foreach (['bg-surface', 'bg-app', 'bg-soft', 'code-bg', 'bg-elevated'] as $bg) {
        $add("text-muted / $bg", $c('note-text-muted'), $c("note-$bg"), $T);
    }
    $add('link / bg-surface', $c('note-link'), $surface, $T);
    $add('on-accent / accent', $c('note-on-accent'), $c('note-accent'), $T);
    foreach (['row-selected-bg', 'mark-bg', 'code-bg', 'diff-add-bg', 'diff-del-bg'] as $bg) {
        $add("text-primary / $bg", $c('note-text-primary'), $c("note-$bg"), $T);
    }
    foreach (['ok', 'warn', 'danger'] as $fg) {
        $add("$fg / bg-surface", $c("note-$fg"), $surface, $T);
    }
    $add('on-accent / danger', $c('note-on-accent'), $c('note-danger'), $T);
    $add('diff-add-fg / diff-add-bg', $c('note-diff-add-fg'), $c('note-diff-add-bg'), $T);
    $add('diff-del-fg / diff-del-bg', $c('note-diff-del-fg'), $c('note-diff-del-bg'), $T);

    // UI components (>= 3:1)
    foreach (['bg-surface', 'bg-input', 'bg-soft', 'bg-elevated'] as $bg) {
        $add("control-border / $bg", $c('note-control-border'), $c("note-$bg"), $U);
    }
    $ring = notesFocusRingColor(($t['note-focus-outline'] ?? '') !== '' && ($t['note-focus-outline'] ?? '') !== 'none'
        ? $t['note-focus-outline'] : ($t['note-focus-ring'] ?? ''));
    $add('focus-ring / bg-surface', $ring ?? $surface, $surface, $U);
    foreach (['accent', 'proposal-rail', 'capture-rail', 'diff-add-fg', 'diff-del-fg'] as $fg) {
        $add("$fg / bg-surface", $c("note-$fg"), $surface, $U);
    }

    // Notebook palette: dot >= 3:1, text-primary on the tint chip >= 4.5:1
    $pct = (float)rtrim($t['note-nb-fill-pct'] ?? '0', '%');
    for ($i = 1; $i <= 6; $i++) {
        $nb = $c("note-nb-$i");
        $add("nb-$i dot / bg-surface", $nb, $surface, $U);
        $add("text-primary / nb-$i tint", $c('note-text-primary'), notesMixHex($nb, $pct, $surface), $T);
    }
    return $rows;
}

/**
 * Contrast audit across every skin (and `/share.php` tokens when `share-public.css` exists).
 * Returns the failing rows only; an empty array means every pair passes (§13.4).
 *
 * @return list<array{skin:string,pair:string,ratio:float,min:float}>
 */
function notesContrastAuditFailures(?string $skinDir = null, ?string $shareCss = null): array
{
    $fails = [];
    foreach (notesSkinSlugs() as $slug) {
        try {
            $rows = notesSkinContrastRows(notesSkinTokens($slug, $skinDir));
        } catch (InvalidArgumentException $e) {
            $fails[] = ['skin' => $slug, 'pair' => 'tokens: ' . $e->getMessage(), 'ratio' => 0.0, 'min' => NOTES_MIN_TEXT_CONTRAST];
            continue;
        }
        foreach ($rows as $r) {
            if (!$r['ok']) {
                $fails[] = ['skin' => $slug, 'pair' => $r['pair'], 'ratio' => $r['ratio'], 'min' => $r['min']];
            }
        }
    }
    $shareCss = $shareCss ?? dirname(__DIR__) . '/assets/css/share-public.css';
    if (is_file($shareCss)) {
        $s = notesParseCssTokens((string)file_get_contents($shareCss), 'share');
        $pairs = [
            ['share-text', 'share-surface'], ['share-text', 'share-bg'], ['share-text', 'share-code-bg'],
            ['share-muted', 'share-surface'], ['share-muted', 'share-bg'],
            ['share-accent', 'share-surface'], ['share-accent', 'share-bg'],
        ];
        foreach ($pairs as [$fg, $bg]) {
            $a = notesNormalizeHex($s[$fg] ?? '');
            $b = notesNormalizeHex($s[$bg] ?? '');
            $ratio = $a !== null && $b !== null ? round(notesHexContrastRatio($a, $b), 2) : 0.0;
            if ($ratio < NOTES_MIN_TEXT_CONTRAST) {
                $fails[] = ['skin' => 'share', 'pair' => "$fg / $bg", 'ratio' => $ratio, 'min' => NOTES_MIN_TEXT_CONTRAST];
            }
        }
    }
    return $fails;
}

// ------------------------------------------------------------ public share accent (§9, §11)

/** Stored `app_settings['share_accent']`, falling back to `#0047ff` when missing, invalid or too light. */
function notesGetShareAccent(?PDO $db = null): string
{
    $stored = notesNormalizeHex((string)notesGetSetting('share_accent', '', $db));
    if ($stored === null || notesHexContrastRatio($stored, '#ffffff') < NOTES_MIN_TEXT_CONTRAST) {
        return NOTES_DEFAULT_SHARE_ACCENT;
    }
    return $stored;
}

/**
 * Validate a `--share-accent` candidate. Returns the normalized hex.
 *
 * @throws InvalidArgumentException for invalid hex or contrast below 4.5:1 against #ffffff
 */
function notesValidateShareAccent(string $hex): string
{
    $normalized = notesNormalizeHex($hex);
    if ($normalized === null) {
        throw new InvalidArgumentException('Accent must be a hex colour like #0047ff.');
    }
    $ratio = notesHexContrastRatio($normalized, '#ffffff');
    if ($ratio < NOTES_MIN_TEXT_CONTRAST) {
        throw new InvalidArgumentException(sprintf(
            'Accent %s has %.2f:1 contrast against white; at least 4.5:1 is required.',
            $normalized,
            floor($ratio * 100) / 100
        ));
    }
    return $normalized;
}

/** @throws InvalidArgumentException see notesValidateShareAccent() */
function notesSetShareAccent(string $hex, ?PDO $db = null): string
{
    $normalized = notesValidateShareAccent($hex);
    notesSetSetting('share_accent', $normalized, $db);
    return $normalized;
}
