<?php
/**
 * Design token import (Phase 2c): W3C Design Tokens (DTCG) JSON, e.g. a
 * Figma variables export, mapped onto what the site lets the owner change.
 * Used by admin/tools/import-tokens.php (later also by an admin upload).
 *
 * Token paths are matched by name (docs/howto.md, "Importing design tokens"):
 *   color/<palette token>              palette colour (light; dark from the dark mode)
 *   font/body, font/display            font roles (a system stack or an uploaded family)
 *   type/<style>/<prop>                text style: family, size, weight, line, tracking, color
 *   type/<style>                       the same as one DTCG typography token
 *   <theme option var>                 e.g. button/bg -> button-bg, radius/media -> radius-media
 *   <component token var>              e.g. header/pad-y -> header-pad-y, nav/bg, menu-button/color -> ham-color
 *   breakpoint/mobile|tablet|wide      compile-time: site/scss/core/settings/_breakpoints.scss
 * Names are case-insensitive; spaces and underscores count as dashes. A first
 * segment that matches nothing (a Figma collection name) is skipped. Groups
 * or files named light / dark are the colour modes.
 *
 * Every value goes through the same checks as the editor's
 * (ve_type_value(), ve_token_check()), so an import can never store
 * anything the site would not render.
 */

const VE_TOKENS_TYPE_PROPS = [
    'family' => 'family', 'fontfamily' => 'family', 'font-family' => 'family', 'font' => 'family',
    'size' => 'size', 'fontsize' => 'size', 'font-size' => 'size',
    'weight' => 'weight', 'fontweight' => 'weight', 'font-weight' => 'weight',
    'line' => 'line', 'lineheight' => 'line', 'line-height' => 'line',
    'tracking' => 'tracking', 'letterspacing' => 'tracking', 'letter-spacing' => 'tracking',
    'color' => 'color', 'colour' => 'color',
];

/** Other names designers use for some theme options. */
const VE_TOKENS_OPTION_ALIASES = [
    'button-radius' => 'radius-button', 'image-radius' => 'radius-media', 'media-radius' => 'radius-media',
    'input-radius' => 'radius-input', 'animation-duration' => 'anim-duration',
];

const VE_TOKENS_BREAKPOINTS = ['mobile', 'tablet', 'wide'];

function ve_tokens_breakpoints_file(): string
{
    return dirname(__DIR__, 2) . '/site/scss/core/settings/_breakpoints.scss';
}

/* ---------- reading DTCG ---------- */

/** One path segment: lowercase, spaces / underscores / dots -> dashes. */
function ve_tokens_segment(string $key): string
{
    return trim(preg_replace('/[^a-z0-9-]+/', '-', strtolower($key)), '-');
}

/**
 * Flatten one DTCG file into tokens by mode: ['light' => [path => [value, type]], 'dark' => [...]].
 * $mode is the file's mode; a group named light / dark (at any level) sets
 * the mode for what is inside it and is left out of the path.
 */
function ve_tokens_flatten(array $tree, string $mode, array $path = [], ?string $type = null, array &$out = []): array
{
    if (isset($tree['$type']) && is_string($tree['$type'])) $type = $tree['$type'];
    if (array_key_exists('$value', $tree)) {
        if ($path) $out[$mode][implode('/', $path)] = ['value' => $tree['$value'], 'type' => $type];
        return $out;
    }
    foreach ($tree as $key => $child) {
        $key = (string) $key;
        if ($key === '' || $key[0] === '$' || !is_array($child)) continue;
        $seg = ve_tokens_segment($key);
        if ($seg === '') continue;
        // A group (not a token: the palette has colours named light and dark) named light / dark is a mode.
        if (!array_key_exists('$value', $child) && preg_match('/^(light|dark)(-mode)?$/', $seg, $m)) {
            ve_tokens_flatten($child, $m[1], $path, $type, $out);
        } else {
            ve_tokens_flatten($child, $mode, [...$path, $seg], $type, $out);
        }
    }
    return $out;
}

/** The mode of a whole file: from its name or its root $extensions (Figma writes the mode name there). */
function ve_tokens_file_mode(string $filename, array $root): string
{
    if (preg_match('/dark/i', basename($filename))) return 'dark';
    $ext = json_encode($root['$extensions'] ?? []);
    return preg_match('/mode[^"]*"\s*:\s*"[^"]*dark/i', (string) $ext) ? 'dark' : 'light';
}

/** {group.token} -> group/token, or null when the value is not an alias. */
function ve_tokens_alias($value): ?string
{
    if (!is_string($value) || !preg_match('/^\{([^{}]+)\}$/', trim($value), $m)) return null;
    return implode('/', array_filter(array_map('ve_tokens_segment', explode('.', $m[1])), 'strlen'));
}

/**
 * Resolve a value through aliases: [value, type, via => alias paths followed].
 * Looks in the mode's tokens first, then in the light ones.
 */
function ve_tokens_resolve(array $tokens, string $mode, array $token, int $depth = 0): ?array
{
    $alias = ve_tokens_alias($token['value']);
    if ($alias === null) return $token + ['via' => []];
    $alias = ve_tokens_find($tokens, $mode, $alias) ?? $alias;
    $target = $tokens[$mode][$alias] ?? $tokens['light'][$alias] ?? null;
    if (!$target || $depth > 10) return null;
    $GLOBALS['ve_tokens_used'][$alias] = true; // referenced: not reported as unmatched
    $r = ve_tokens_resolve($tokens, $mode, $target, $depth + 1);
    return $r ? ['value' => $r['value'], 'type' => $token['type'] ?? $r['type'], 'via' => [$alias, ...$r['via']]] : null;
}

/**
 * The full path of an alias: itself when it exists, else the one token whose
 * path ends with it ({color.accent} -> theme/color/accent when the file wraps
 * everything in a collection). Null when there is none or more than one.
 */
function ve_tokens_find(array $tokens, string $mode, string $alias): ?string
{
    if (isset($tokens[$mode][$alias]) || isset($tokens['light'][$alias])) return $alias;
    $hits = [];
    foreach ([$mode, 'light'] as $m) {
        foreach (array_keys($tokens[$m] ?? []) as $path) {
            if (str_ends_with($path, '/' . $alias)) $hits[$path] = true;
        }
    }
    return count($hits) === 1 ? array_key_first($hits) : null;
}

/**
 * A px length that equals one of the choices in rem or em at 16px (16px -> 1rem)
 * becomes that choice, so the editor shows its chip. Figma has no em: a 1.6em
 * choice goes to Figma as 25.6 and comes back as 25.6px.
 */
function ve_tokens_prefer_choice(string $value, array $choices): string
{
    if (!preg_match('/^(-?[\d.]+)px$/', $value, $m)) return $value;
    foreach ($choices as $c) {
        if (preg_match('/^(-?[\d.]+)r?em$/', (string) $c['value'], $r) && abs((float) $r[1] * 16 - (float) $m[1]) < 0.01) return $c['value'];
    }
    return $value;
}

/* ---------- values ---------- */

function ve_tokens_num(float $n): string
{
    $s = rtrim(rtrim(sprintf('%.4F', $n), '0'), '.');
    return $s === '-0' ? '0' : $s;
}

/** A dimension as [number, unit]: 16, "16px", "1.5rem", {value: 16, unit: "px"}. A bare number is px. */
function ve_tokens_dimension($v): ?array
{
    if (is_int($v) || is_float($v)) return [(float) $v, 'px'];
    if (is_array($v) && isset($v['value']) && is_numeric($v['value'])) return [(float) $v['value'], strtolower((string) ($v['unit'] ?? 'px'))];
    if (is_string($v) && preg_match('/^\s*(-?(?:\d+(?:\.\d+)?|\.\d+))\s*([a-z%]*)\s*$/i', $v, $m)) return [(float) $m[1], strtolower($m[2]) ?: 'px'];
    return null;
}

/**
 * A raw DTCG value as a CSS string for one kind of target, or null.
 *   length  dimension as given          rem     px -> rem (text sizes, breakpoints)
 *   line    number <= 4 as is, > 4 = px, % -> number   tracking  % (or a bare number) -> em (Figma gives letter spacing in %)
 *   duration  number = ms               easing  [x1, y1, x2, y2] -> cubic-bezier()
 *   weight  number or a keyword         angle   number = deg
 *   number
 */
function ve_tokens_css(string $kind, $v): ?string
{
    // Figma has one number type: some exporters write every number variable as
    // {value, unit: "px"}, weights and line heights included. Where px is not the
    // value's own unit, read it as the bare number.
    if (!in_array($kind, ['length', 'rem'], true) && is_array($v) && isset($v['value']) && is_numeric($v['value'])
        && strtolower((string) ($v['unit'] ?? 'px')) === 'px') {
        $v = (float) $v['value'];
    }
    // ...and a cubic bezier as the string "[0.2,0.7,0.2,1]".
    if ($kind === 'easing' && is_string($v) && preg_match('/^\s*\[[^\]]*\]\s*$/', $v)) {
        $v = json_decode($v, true) ?? $v;
    }
    switch ($kind) {
        case 'length':
        case 'rem':
            $d = ve_tokens_dimension($v);
            if (!$d) return null;
            if ($kind === 'rem' && $d[1] === 'px') return ve_tokens_num($d[0] / 16) . 'rem';
            return ve_tokens_num($d[0]) . $d[1];
        case 'line':
            // A plain number up to 4 is a multiplier (1.5); above that it is px (Figma line heights).
            if (is_numeric($v)) return (float) $v > 4 ? ve_tokens_num((float) $v) . 'px' : ve_tokens_num((float) $v);
            $d = ve_tokens_dimension($v);
            if (!$d) return null;
            return $d[1] === '%' ? ve_tokens_num($d[0] / 100) : ve_tokens_num($d[0]) . $d[1];
        case 'tracking':
            if (is_int($v) || is_float($v)) $v = ['value' => $v, 'unit' => '%']; // a bare number is % (as in Figma)
            $d = ve_tokens_dimension($v);
            if (!$d) return is_string($v) && strtolower(trim($v)) === 'normal' ? 'normal' : null;
            if ($d[0] == 0) return '0';
            return $d[1] === '%' ? ve_tokens_num($d[0] / 100) . 'em' : ve_tokens_num($d[0]) . $d[1];
        case 'duration':
            if (is_int($v) || is_float($v)) return ve_tokens_num((float) $v) . 'ms';
            if (is_array($v) && isset($v['value']) && is_numeric($v['value'])) return ve_tokens_num((float) $v['value']) . strtolower((string) ($v['unit'] ?? 'ms'));
            return is_string($v) ? trim($v) : null;
        case 'easing':
            if (is_array($v) && count($v) === 4 && array_filter($v, 'is_numeric') === $v) {
                return 'cubic-bezier(' . implode(', ', array_map(fn($n) => ve_tokens_num((float) $n), $v)) . ')';
            }
            return is_string($v) ? $v : null;
        case 'weight':
            // Names as Figma writes font styles: "Semi Bold", "SemiBold", "semi-bold", "Bold Italic" (the italic is dropped).
            $names = ['thin' => 100, 'hairline' => 100, 'extralight' => 200, 'ultralight' => 200, 'light' => 300,
                'normal' => 400, 'regular' => 400, 'book' => 400, 'roman' => 400, 'medium' => 500, 'semibold' => 600, 'demibold' => 600,
                'bold' => 700, 'extrabold' => 800, 'ultrabold' => 800, 'black' => 900, 'heavy' => 900];
            if (is_string($v)) {
                $key = preg_replace('/[\s_-]+/', '', preg_replace('/\b(italic|oblique)\b/i', '', strtolower(trim($v))));
                if ($key === '') $key = 'regular'; // "Italic" alone = regular weight
                if (isset($names[$key])) return (string) $names[$key];
            }
            return is_numeric($v) ? (string) (int) round((float) $v) : null;
        case 'angle':
            return is_int($v) || is_float($v) ? ve_tokens_num((float) $v) . 'deg' : (is_string($v) ? $v : null);
        case 'number':
            return is_numeric($v) ? ve_tokens_num((float) $v) : null;
    }
    return null;
}

/** A DTCG colour as #rrggbb, or null. $alpha gets the alpha (0..1). */
function ve_tokens_hex($v, ?float &$alpha = null): ?string
{
    $alpha = 1.0;
    if (is_array($v)) {
        if (isset($v['alpha']) && is_numeric($v['alpha'])) $alpha = (float) $v['alpha'];
        if (isset($v['hex']) && is_string($v['hex'])) {
            $a = $alpha;
            $hex = ve_tokens_hex($v['hex']);
            $alpha = $a;
            return $hex;
        }
        $c = $v['components'] ?? null;
        if (($v['colorSpace'] ?? 'srgb') !== 'srgb' || !is_array($c) || count($c) !== 3 || array_filter($c, 'is_numeric') !== $c) return null;
        return '#' . implode('', array_map(fn($x) => sprintf('%02x', max(0, min(255, (int) round($x * 255)))), $c));
    }
    if (!is_string($v)) return null;
    $v = strtolower(trim($v));
    if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])([0-9a-f])?$/', $v, $m)) {
        $alpha = isset($m[4]) && $m[4] !== '' ? hexdec($m[4] . $m[4]) / 255 : 1.0;
        return "#$m[1]$m[1]$m[2]$m[2]$m[3]$m[3]";
    }
    if (preg_match('/^#([0-9a-f]{6})([0-9a-f]{2})?$/', $v, $m)) {
        $alpha = isset($m[2]) ? hexdec($m[2]) / 255 : 1.0;
        return '#' . $m[1];
    }
    return null;
}

/* ---------- where a token goes ---------- */

/** What the site can change, for matching: palette, options, text styles, component tokens. */
function ve_tokens_context(): array
{
    $m = ve_admin_manifest();
    $ctx = [
        'palette' => array_column($m['theme']['palette'], null, 'token'),
        'options' => array_column($m['theme']['options'], null, 'var'),
        'styles'  => array_column($m['theme']['type']['styles'], 'label', 'id'),
        'tokens'  => [],   // var => token + family
        'family'  => [],   // family => [var...]
    ];
    foreach (ve_components() as $family => $f) {
        foreach ($f['tokens'] as $t) {
            $ctx['tokens'][$t['var']] ??= $t + ['family' => $family, 'family_label' => $f['label']];
            $ctx['family'][$family][] = $t['var'];
        }
    }
    return $ctx;
}

/** The target of a token path: [kind, ...] or null. Tries again without the first segment (a collection name). */
function ve_tokens_target(string $path, array $ctx, bool $retry = true): ?array
{
    $s = explode('/', $path);
    $n = count($s);
    if (in_array($s[0], ['color', 'colors', 'colour', 'colours'], true) && $n === 2 && isset($ctx['palette'][$s[1]])) {
        return ['palette', $s[1]];
    }
    if (in_array($s[0], ['font', 'fonts'], true) && $n === 2 && in_array($s[1], ['body', 'display'], true)) {
        return ['font', $s[1]];
    }
    if (in_array($s[0], ['type', 'typography', 'text'], true) && $n >= 2 && isset($ctx['styles'][$s[1]])) {
        if ($n === 2) return ['type-all', $s[1]];
        if ($n === 3 && isset(VE_TOKENS_TYPE_PROPS[$s[2]])) return ['type', $s[1], VE_TOKENS_TYPE_PROPS[$s[2]]];
    }
    if (in_array($s[0], ['breakpoint', 'breakpoints'], true) && $n === 2 && in_array($s[1], VE_TOKENS_BREAKPOINTS, true)) {
        return ['breakpoint', $s[1]];
    }
    $joined = implode('-', $s);
    $joined = VE_TOKENS_OPTION_ALIASES[$joined] ?? $joined;
    if (isset($ctx['options'][$joined])) return ['option', $joined];
    if (isset($ctx['tokens'][$joined])) return ['component', $joined];
    if ($n >= 2 && isset($ctx['family'][$s[0]])) {
        // header/logo-h -> logo-h; menu-button/color -> ham-color (the one token of the family ending in -color)
        $rest = implode('-', array_slice($s, 1));
        if (in_array($rest, $ctx['family'][$s[0]], true)) return ['component', $rest];
        $ends = array_values(array_filter($ctx['family'][$s[0]], fn($var) => str_ends_with($var, '-' . $rest)));
        if (count($ends) === 1) return ['component', $ends[0]];
    }
    return $retry && $n > 1 ? ve_tokens_target(implode('/', array_slice($s, 1)), $ctx, false) : null;
}

/**
 * A palette token for a colour target: the palette colour an alias points
 * at (color/accent), else the palette colour with the same light value
 * ($palette: token => #hex, the imported palette where the file sets it),
 * else 'transparent' for a fully transparent colour. Null when none fits.
 */
function ve_tokens_palette_ref(array $resolved, array $ctx, array $palette, ?string &$note = null): ?string
{
    $note = null;
    foreach ($resolved['via'] as $alias) {
        $t = ve_tokens_target($alias, $ctx);
        if ($t && $t[0] === 'palette') return $t[1];
    }
    $hex = ve_tokens_hex($resolved['value'], $alpha);
    if ($hex === null) return null;
    if ($alpha === 0.0) return 'transparent';
    $hits = array_keys(array_filter($palette, fn($h) => $h === $hex));
    if (count($hits) > 1) {
        $note = "$hex is the colour of several palette entries (" . implode(', ', $hits) . "); used {$hits[0]}. Alias the variable to the one you mean.";
    }
    return $hits[0] ?? null;
}

/** A font id for a font name: body / display (roles, text styles only), a system stack or an uploaded family. */
function ve_tokens_font($v, bool $roles, array $fonts): ?string
{
    if (is_array($v)) $v = $v[0] ?? null;
    if (!is_string($v)) return null;
    $name = strtolower(trim(trim($v), '"\''));
    if ($roles && in_array($name, ['body', 'display'], true)) return $name;
    $generic = ['sans' => 'sans', 'sans-serif' => 'sans', 'system-ui' => 'sans', 'serif' => 'serif', 'mono' => 'mono', 'monospace' => 'mono'];
    if (isset($generic[$name])) return $generic[$name];
    foreach ($fonts as $id => $f) {
        if (strtolower($f['family']) === $name) return $id;
    }
    return null;
}

/* ---------- defaults and comparing ---------- */

/**
 * The default custom properties from the compiled site.css (its top-level
 * :root block), with var(--x) references followed: what the site shows
 * when nothing is set. Text style defaults live in SCSS (_type.scss), so
 * this is the one place PHP can read them.
 */
function ve_tokens_css_defaults(): array
{
    static $vars = null;
    if ($vars !== null) return $vars;
    $vars = [];
    $css = preg_replace('#/\*.*?\*/#s', '', (string) @file_get_contents(dirname(__DIR__, 2) . '/site/css/site.css'));
    // Plain :root blocks at the top level: the dark-mode ones are :root[data-theme] or sit right after "@media (...) {".
    preg_match_all('/(?:^|[;}])\s*:root\s*\{([^}]*)\}/', $css, $blocks);
    foreach ($blocks[1] as $block) {
        foreach (explode(';', $block) as $decl) {
            if (preg_match('/^\s*--([a-z0-9-]+)\s*:\s*(.+?)\s*$/s', $decl, $m)) $vars[$m[1]] = preg_replace('/\s+/', ' ', $m[2]);
        }
    }
    return $vars;
}

/** A default custom property with whole-value var(--x) references followed (var(--fs-h1) -> clamp(...)). */
function ve_tokens_css_default(string $name): ?string
{
    $vars = ve_tokens_css_defaults();
    for ($i = 0; $i < 10 && isset($vars[$name]); $i++) {
        if (!preg_match('/^var\(--([a-z0-9-]+)\)$/', $vars[$name], $m)) return $vars[$name];
        $name = $m[1];
    }
    return null;
}

/**
 * A text style's default in the editor's terms: family as a role (body /
 * display), colour as a palette token (null = follows its container).
 */
function ve_tokens_type_default(string $style, string $prop): ?string
{
    $raw = ve_tokens_css_defaults()["type-$style-$prop"] ?? null;
    if ($raw === null) return null;
    if ($prop === 'family') return preg_match('/^var\(--font-([a-z0-9-]+)\)$/', $raw, $m) ? $m[1] : null;
    if ($prop === 'color') return preg_match('/^var\(--color-([a-z0-9-]+)\)$/', $raw, $m) ? $m[1] : null;
    return ve_tokens_css_default("type-$style-$prop");
}

/** Font roles when nothing is set: body = system sans, display = same as body. */
const VE_TOKENS_FONT_DEFAULTS = ['body' => 'sans', 'display' => 'body'];

const VE_TOKENS_EASINGS = [
    'linear' => [0, 0, 1, 1], 'ease' => [0.25, 0.1, 0.25, 1], 'ease-in' => [0.42, 0, 1, 1],
    'ease-out' => [0, 0, 0.58, 1], 'ease-in-out' => [0.42, 0, 0.58, 1],
];

/** Whether two CSS values are the same: 16px = 1rem, .45s = 450ms, 0 = normal (letter spacing), ease = its bezier. */
function ve_tokens_same(?string $a, ?string $b): bool
{
    if ($a === $b) return true;
    if ($a === null || $b === null) return false;
    $px = fn($v) => $v === '0' ? 0.0 : (preg_match('/^(-?[\d.]+)(px|rem)$/', $v, $m) ? (float) $m[1] * ($m[2] === 'rem' ? 16 : 1) : null);
    if (($x = $px($a)) !== null && ($y = $px($b)) !== null) return abs($x - $y) < 0.01;
    $zero = fn($v) => in_array($v, ['normal', '0', '0em', '0px', '0rem'], true);
    if ($zero($a) && $zero($b)) return true;
    $ms = fn($v) => preg_match('/^([\d.]+)(ms|s)$/', $v, $m) ? (float) $m[1] * ($m[2] === 's' ? 1000 : 1) : null;
    if (($x = $ms($a)) !== null && ($y = $ms($b)) !== null) return abs($x - $y) < 0.01;
    $bez = function ($v) {
        if (isset(VE_TOKENS_EASINGS[$v])) return VE_TOKENS_EASINGS[$v];
        return preg_match('/^cubic-bezier\(([^)]+)\)$/', $v, $m) ? array_map('floatval', explode(',', $m[1])) : null;
    };
    if (($x = $bez($a)) && ($y = $bez($b)) && count($x) === 4 && count($y) === 4) {
        return max(array_map(fn($i) => abs($x[$i] - $y[$i]), [0, 1, 2, 3])) < 0.001;
    }
    return false;
}

/**
 * A text size for a style whose size is fluid (clamp(min rem, x vw, max rem)):
 * Figma holds one size, the desktop one, so the clamp's maximum becomes the
 * new size and the rest scales with it. The same size keeps the clamp as it is.
 */
function ve_tokens_fluid(string $new, ?string $current): string
{
    if (!$current || !preg_match('/^clamp\(\s*([\d.]+)rem\s*,\s*([\d.]+)vw\s*,\s*([\d.]+)rem\s*\)$/', $current, $m)
        || !preg_match('/^([\d.]+)rem$/', $new, $n) || (float) $m[3] == 0) {
        return $new;
    }
    $k = (float) $n[1] / (float) $m[3];
    if (abs($k - 1) < 0.001) return $current;
    return 'clamp(' . ve_tokens_num(round((float) $m[1] * $k, 3)) . 'rem, ' . ve_tokens_num(round((float) $m[2] * $k, 3)) . 'vw, ' . $n[1] . 'rem)';
}

/* ---------- plan and apply ---------- */

/**
 * Compare the tokens with the current settings. Returns
 *   changes   [[key, label, from, to, path, set => [kind, ...]]]  (only real changes)
 *   unchanged count
 *   ignored   [path => reason]   tokens with no matching setting
 *   warnings  [text]             matching tokens whose value could not be used
 */
function ve_tokens_plan(array $tokens): array
{
    $ctx = ve_tokens_context();
    $theme = ve_admin_theme();
    $values = ve_admin_theme_values($theme);
    $components = ve_admin_setting('components') ?? [];
    $fonts = ve_fonts(ve_admin_setting('fonts') ?? []);
    $bpFile = (string) @file_get_contents(ve_tokens_breakpoints_file());
    $plan = ['changes' => [], 'unchanged' => 0, 'ignored' => [], 'warnings' => []];
    $GLOBALS['ve_tokens_used'] = [];
    $seen = [];

    $add = function (string $key, string $label, ?string $from, string $to, string $path, array $set) use (&$plan, &$seen) {
        if (isset($seen[$key]) && $seen[$key] !== $to) {
            $plan['warnings'][] = "$path: “{$label}” is also set by {$seen[$key . '#path']}; the later value wins.";
        }
        $seen[$key] = $to;
        $seen[$key . '#path'] = $path;
        unset($plan['changes'][$key]);
        if (ve_tokens_same($from, $to)) { $plan['unchanged']++; return; }
        $plan['changes'][$key] = ['key' => $key, 'label' => $label, 'from' => $from ?? '(default)', 'to' => $to, 'path' => $path, 'set' => $set];
    };
    $warn = function (string $path, string $text) use (&$plan) { $plan['warnings'][] = "$path: $text"; };

    // Plain hex colours (an export that resolved its aliases) are matched against the palette
    // as it will be after this import: the file's light palette colours over the saved ones.
    $paletteHex = array_map(fn($c) => strtolower((string) $c['light']), $values['colors']);
    foreach ($tokens['light'] ?? [] as $path => $token) {
        $t = ve_tokens_target($path, $ctx);
        $r = $t && $t[0] === 'palette' ? ve_tokens_resolve($tokens, 'light', $token) : null;
        if ($r && ($hex = ve_tokens_hex($r['value'])) !== null) $paletteHex[$t[1]] = $hex;
    }
    $paletteRef = function (array $resolved, string $path) use ($ctx, $paletteHex, $warn): ?string {
        $token = ve_tokens_palette_ref($resolved, $ctx, $paletteHex, $note);
        if ($note) $warn($path, $note);
        return $token;
    };

    // A text style property: value -> stored value or null (with a warning).
    $typeValue = function (string $prop, $raw, array $resolved, string $path, ?string $current) use ($ctx, $fonts, $paletteRef, $warn): ?string {
        // A family that points at font/body or font/display follows that role.
        if ($prop === 'family') {
            foreach ($resolved['via'] as $alias) {
                $t = ve_tokens_target($alias, $ctx);
                if ($t && $t[0] === 'font') return $t[1];
            }
        }
        $v = match ($prop) {
            'family' => ve_tokens_font($raw, true, $fonts),
            'size'   => ($size = ve_tokens_css('rem', $raw)) === null ? null : ve_tokens_fluid($size, $current),
            'weight' => ve_tokens_css('weight', $raw),
            'line'   => ve_tokens_css('line', $raw),
            'tracking' => ve_tokens_css('tracking', $raw),
            'color'  => $paletteRef($resolved, $path),
        };
        if ($v === null || ($prop === 'color' && $v === 'transparent') || ve_type_value($prop, $v) === null) {
            $warn($path, match ($prop) {
                'family' => 'font “' . (is_array($raw) ? ($raw[0] ?? '') : (is_scalar($raw) ? $raw : '')) . '” is not uploaded. Upload its woff2 in Site > Typography, then import again.',
                'color'  => 'the colour is not one of the palette colours; point it at a color/… variable.',
                default  => "“{$prop}” value " . json_encode($raw) . ' is not usable.',
            });
            return null;
        }
        return $v;
    };

    foreach (['light', 'dark'] as $mode) {
        foreach ($tokens[$mode] ?? [] as $path => $token) {
            $target = ve_tokens_target($path, $ctx);
            if (!$target) {
                $plan['ignored'][$path] = preg_match('#(^|/)colou?rs?/[^/]+$#', $path) ? 'not a palette colour' : 'no matching setting';
                continue;
            }
            $resolved = ve_tokens_resolve($tokens, $mode, $token);
            if (!$resolved) {
                $warn($path, is_string($token['value']) && str_starts_with($token['value'], '{VariableID:')
                    ? 'its alias ' . $token['value'] . ' is a Figma variable ID, not a name: the exporter writes IDs for aliases to another collection. Keep the palette and the tokens in one collection (or use an exporter that writes names); the current value is kept.'
                    : 'its alias ' . json_encode($token['value']) . ' points at no token.');
                continue;
            }
            $raw = $resolved['value'];

            // Dark mode: only palette colours have a dark value; anything else must equal the light value.
            if ($mode === 'dark' && $target[0] !== 'palette') {
                // The same alias in both modes is fine ({color.text} resolves differently in dark mode, as it should).
                if (isset($tokens['light'][$path]) && json_encode($tokens['light'][$path]['value']) === json_encode($token['value'])) continue;
                $light = isset($tokens['light'][$path]) ? ve_tokens_resolve($tokens, 'light', $tokens['light'][$path]) : null;
                if (!$light || json_encode($light['value']) !== json_encode($raw)) {
                    $warn($path, 'only palette colours can differ in dark mode; the dark value is not used.');
                }
                continue;
            }

            switch ($target[0]) {
                case 'palette':
                    $p = $ctx['palette'][$target[1]];
                    $hex = ve_tokens_hex($raw, $alpha);
                    if ($hex === null) { $warn($path, 'not a colour: ' . json_encode($raw)); break; }
                    if ($alpha < 1) $warn($path, 'transparency is not supported in the palette; the colour is used without it.');
                    if ($mode === 'dark' && !isset($p['dark'])) {
                        // The palette says this colour is the same in both modes: say so if the file disagrees.
                        $light = isset($tokens['light'][$path]) ? ve_tokens_resolve($tokens, 'light', $tokens['light'][$path]) : null;
                        $lightHex = $light ? ve_tokens_hex($light['value']) : strtolower((string) $values['colors'][$target[1]]['light']);
                        if ($hex !== $lightHex) $warn($path, "“{$p['label']}” is the same in both modes; the dark value is not used.");
                        break;
                    }
                    $add("palette:$mode:{$target[1]}", "Palette › {$p['label']}" . (isset($p['dark']) ? " ($mode)" : ''),
                        strtolower((string) $values['colors'][$target[1]][$mode]), $hex, $path, ['palette', $target[1], $mode, $hex]);
                    break;

                case 'option':
                    $o = $ctx['options'][$target[1]];
                    $label = 'Site style › ' . (isset($o['group']) ? $o['group'] . ' › ' : '') . $o['label'];
                    $current = $values['options'][$o['var']] ?? null;
                    if (($o['type'] ?? '') === 'color') {
                        $v = $paletteRef($resolved, $path);
                        if ($v === null) { $warn($path, 'the colour is not one of the palette colours; point it at a color/… variable.'); break; }
                    } elseif (in_array($o['type'] ?? '', VE_TOKEN_TYPES, true)) {
                        $v = ve_token_value($o['type'], ve_tokens_css($o['type'], $raw) ?? '');
                        if ($v === null) { $warn($path, "“{$o['label']}” needs a {$o['type']}, got " . json_encode($raw) . '.'); break; }
                        $v = ve_tokens_prefer_choice($v, $o['choices'] ?? []);
                    } else {
                        $v = is_scalar($raw) ? (string) $raw : null;
                        if (!in_array($v, array_column($o['choices'] ?? [], 'value'), true)) { $warn($path, "“{$o['label']}” takes one of its choices only."); break; }
                    }
                    $add("option:{$o['var']}", $label, $current, $v, $path, ['option', $o['var'], $v]);
                    break;

                case 'font':
                    // font/display pointing at font/body = the same font as the body text.
                    $v = $target[1] === 'display' && in_array('font/body', array_map(fn($a) => implode('/', ve_tokens_target($a, $ctx) ?? []), $resolved['via']), true)
                        ? 'body' : ve_tokens_font($raw, false, $fonts);
                    if ($v === null) { $warn($path, 'font “' . (is_array($raw) ? ($raw[0] ?? '') : (is_scalar($raw) ? $raw : '')) . '” is not uploaded. Upload its woff2 in Site > Typography, then import again.'); break; }
                    $add("font:{$target[1]}", 'Typography › ' . ($target[1] === 'body' ? 'Body font' : 'Headings font'),
                        $theme['fonts'][$target[1]] ?? VE_TOKENS_FONT_DEFAULTS[$target[1]], $v, $path, ['font', $target[1], $v]);
                    break;

                case 'type':
                case 'type-all':
                    $style = $target[1];
                    $props = [];
                    if ($target[0] === 'type') {
                        $props[$target[2]] = [$raw, $resolved];
                    } elseif (is_array($raw)) {
                        foreach ($raw as $k => $sub) {
                            $prop = VE_TOKENS_TYPE_PROPS[ve_tokens_segment((string) $k)] ?? null;
                            if (!$prop) continue;
                            $r = ve_tokens_resolve($tokens, $mode, ['value' => $sub, 'type' => null]);
                            if ($r) $props[$prop] = [$r['value'], $r];
                        }
                    }
                    if (!$props) { $warn($path, 'not a text style (expected a typography token or type/<style>/<property>).'); break; }
                    foreach ($props as $prop => [$value, $r]) {
                        $current = $theme['type'][$style][$prop] ?? ve_tokens_type_default($style, $prop);
                        $v = $typeValue($prop, $value, $r, $path, $current);
                        if ($v === null) continue;
                        $propLabel = ['family' => 'font', 'size' => 'size', 'weight' => 'weight', 'line' => 'line height', 'tracking' => 'letter spacing', 'color' => 'colour'][$prop];
                        $add("type:$style:$prop", "Typography › {$ctx['styles'][$style]} › $propLabel",
                            $current, $v, $path, ['type', $style, $prop, $v]);
                    }
                    break;

                case 'component':
                    $t = $ctx['tokens'][$target[1]];
                    $current = $components[$t['family']]['tokens'][$t['var']] ?? $t['default'];
                    if ($t['type'] === 'color') {
                        $v = $paletteRef($resolved, $path);
                        if ($v === null) { $warn($path, 'the colour is not one of the palette colours; point it at a color/… variable.'); break; }
                    } else {
                        $css = $t['type'] === 'choice' ? (is_scalar($raw) ? (string) $raw : null) : ve_tokens_css($t['type'], $raw);
                        $v = $css === null ? null : ve_token_check($t, $css);
                        if ($v === null) {
                            $warn($path, "“{$t['label']}” needs " . ($t['type'] === 'choice'
                                ? 'one of: ' . implode(', ', array_column($t['choices'], 'value'))
                                : "a {$t['type']}") . ', got ' . json_encode($raw) . '.');
                            break;
                        }
                        $v = ve_tokens_prefer_choice($v, $t['choices'] ?? []);
                    }
                    $add("component:{$t['var']}", "{$t['family_label']} › {$t['label']}", $current, $v, $path, ['component', $t['family'], $t['var'], $v]);
                    break;

                case 'breakpoint':
                    $v = ve_token_value('length', ve_tokens_css('rem', $raw) ?? '');
                    if ($v === null || !preg_match('/^\d/', $v)) { $warn($path, 'a breakpoint needs a length like 768px or 48rem.'); break; }
                    $current = preg_match('/^\$bp-' . $target[1] . ':\s*([^;]+);/m', $bpFile, $m) ? trim($m[1]) : null;
                    if ($current === null) { $warn($path, "\$bp-{$target[1]} is not in _breakpoints.scss."); break; }
                    $add("breakpoint:{$target[1]}", "Breakpoint › {$target[1]} (needs a CSS recompile)", $current, $v, $path, ['breakpoint', $target[1], $v]);
                    break;
            }
        }
    }
    // Primitives other tokens point at are used, through those tokens.
    $plan['ignored'] = array_diff_key($plan['ignored'], $GLOBALS['ve_tokens_used'] ?? []);
    $plan['changes'] = array_values($plan['changes']);
    return $plan;
}

/** Write a plan's changes. Returns true when the CSS must be recompiled (breakpoints changed). */
function ve_tokens_apply(array $plan): bool
{
    $theme = ve_admin_theme();
    $components = ve_admin_setting('components') ?? [];
    $palette = array_column(ve_admin_palette(), null, 'token');
    $bp = [];
    $touched = ['theme' => false, 'components' => false];

    foreach ($plan['changes'] as $c) {
        $set = $c['set'];
        switch ($set[0]) {
            case 'palette':
                [, $token, $mode, $hex] = $set;
                $var = 'color-' . $token;
                $theme[$mode === 'light' ? 'vars' : 'dark'][$var] = $hex;
                // As in the editor: a colour that changes with the mode always has both values.
                if (isset($palette[$token]['dark'])) {
                    $theme['vars'][$var] ??= $palette[$token]['light'];
                    $theme['dark'][$var] ??= $palette[$token]['dark'];
                }
                $touched['theme'] = true;
                break;
            case 'option':
                $o = ve_admin_manifest()['theme']['options'];
                $type = array_column($o, 'type', 'var')[$set[1]] ?? null;
                $theme['vars'][$set[1]] = $type === 'color' && $set[2] !== 'transparent' ? 'var(--color-' . $set[2] . ')' : $set[2];
                $touched['theme'] = true;
                break;
            case 'font':
                $theme['fonts'][$set[1]] = $set[2];
                $touched['theme'] = true;
                break;
            case 'type':
                $theme['type'][$set[1]][$set[2]] = $set[3];
                $touched['theme'] = true;
                break;
            case 'component':
                $components[$set[1]] = is_array($components[$set[1]] ?? null) ? $components[$set[1]] : [];
                $components[$set[1]]['tokens'][$set[2]] = $set[3];
                $touched['components'] = true;
                break;
            case 'breakpoint':
                $bp[$set[1]] = $set[2];
                break;
        }
    }

    if ($touched['theme']) ve_admin_setting_put('theme', $theme);
    if ($touched['components']) ve_admin_setting_put('components', $components);
    if ($bp) {
        $file = ve_tokens_breakpoints_file();
        $scss = (string) file_get_contents($file);
        foreach ($bp as $name => $value) {
            $scss = preg_replace('/^(\$bp-' . $name . ':\s*)[^;]+;/m', '${1}' . $value . ';', $scss, 1);
        }
        file_put_contents($file, $scss);
    }
    return (bool) $bp;
}

/* ---------- export (starter file for Figma) ---------- */

/** A CSS length as a DTCG dimension: rem -> px (Figma works in px), em and % as they are. */
function ve_tokens_dim_out(string $v): ?array
{
    if ($v === '0') return ['value' => 0, 'unit' => 'px'];
    if (!preg_match('/^(-?[\d.]+)(px|rem|em|%)$/', $v, $m)) return null;
    $n = (float) $m[1];
    return $m[2] === 'rem' ? ['value' => round($n * 16, 3), 'unit' => 'px'] : ['value' => round($n, 4), 'unit' => $m[2]];
}

/**
 * A hex colour as a DTCG colour object (colorSpace, components, alpha, hex).
 * Figma's variables import makes a colour variable only from this form; a plain
 * hex string becomes a string variable.
 */
function ve_tokens_color_value(string $hex, float $alpha = 1.0): array
{
    $hex = ve_tokens_hex($hex) ?? '#000000';
    $c = array_map(fn($i) => round(hexdec(substr($hex, $i, 2)) / 255, 4), [1, 3, 5]);
    return ['colorSpace' => 'srgb', 'components' => $c, 'alpha' => $alpha, 'hex' => $hex];
}

/** A colour setting as an alias of the palette ({color.accent}); transparent as black with alpha 0. */
function ve_tokens_color_out(?string $token): ?array
{
    if ($token === null || $token === '') return null;
    return ['$type' => 'color', '$value' => $token === 'transparent' ? ve_tokens_color_value('#000000', 0.0) : '{color.' . $token . '}'];
}

/** One free-value or choice token as DTCG. */
function ve_tokens_value_out(string $type, string $v): ?array
{
    switch ($type) {
        case 'length':
            return ($d = ve_tokens_dim_out($v)) ? ['$type' => 'dimension', '$value' => $d] : null;
        case 'duration':
            if (!preg_match('/^([\d.]+)(ms|s)$/', $v, $m)) return null;
            return ['$type' => 'duration', '$value' => ['value' => round((float) $m[1] * ($m[2] === 's' ? 1000 : 1), 3), 'unit' => 'ms']];
        case 'easing':
            if (isset(VE_TOKENS_EASINGS[$v])) return ['$type' => 'cubicBezier', '$value' => VE_TOKENS_EASINGS[$v]];
            if (preg_match('/^cubic-bezier\(([^)]+)\)$/', $v, $m)) return ['$type' => 'cubicBezier', '$value' => array_map(fn($x) => (float) trim($x), explode(',', $m[1]))];
            return null;
        case 'angle':
            return preg_match('/^(-?[\d.]+)deg$/', $v, $m) ? ['$type' => 'number', '$value' => (float) $m[1]] : null;
        case 'number':
            return is_numeric($v) ? ['$type' => 'number', '$value' => $v + 0] : null;
    }
    return ['$type' => 'string', '$value' => $v];
}

/** The path a theme option or component token is imported from (the reverse of ve_tokens_target()). */
function ve_tokens_path_for(string $kind, string $var, ?string $family, array $ctx): string
{
    $candidates = [];
    if ($kind === 'option') {
        $alias = array_search($var, VE_TOKENS_OPTION_ALIASES, true);
        if ($alias !== false && !in_array($alias, ['image-radius', 'input-radius'], true)) $candidates[] = preg_replace('/-/', '/', $alias, 1);
        $candidates[] = preg_replace('/-/', '/', $var, 1);
    } else {
        if (str_starts_with($var, "$family-")) $candidates[] = $family . '/' . substr($var, strlen($family) + 1);
        $candidates[] = $family . '/' . preg_replace('/^[a-z0-9]+-/', '', $var);
        $candidates[] = $family . '/' . $var;
    }
    foreach ($candidates as $path) {
        $t = ve_tokens_target($path, $ctx);
        if ($t && $t[0] === $kind && $t[1] === $var) return $path;
    }
    return str_replace('-', '/', $var);
}

/** Put a token into a nested tree at a slash path. */
function ve_tokens_put(array &$tree, string $path, array $token): void
{
    $node = &$tree;
    foreach (explode('/', $path) as $seg) {
        $node[$seg] ??= [];
        $node = &$node[$seg];
    }
    $node = $token;
}

/**
 * The site's current tokens as DTCG, in the names the import reads:
 * ['light' => tree, 'dark' => the same tree with the dark palette colours].
 * Lengths in px, text sizes as the desktop size, letter spacing in %, colours
 * of buttons, text styles and components as aliases of the palette.
 */
function ve_tokens_export(): array
{
    $ctx = ve_tokens_context();
    $theme = ve_admin_theme();
    $values = ve_admin_theme_values($theme);
    $fonts = ve_fonts(ve_admin_setting('fonts') ?? []);
    $light = ['$description' => 'Visual Editor design tokens. Keep the names; change the values. Import: php admin/tools/import-tokens.php <file> --apply'];
    $darkColors = [];

    foreach ($ctx['palette'] as $token => $p) {
        ve_tokens_put($light, "color/$token", ['$type' => 'color', '$value' => ve_tokens_color_value((string) $values['colors'][$token]['light']), '$description' => $p['label']]);
        if (isset($p['dark'])) $darkColors[$token] = ve_tokens_color_value((string) $values['colors'][$token]['dark']);
    }

    $fontName = fn(string $id) => $fonts[$id]['family'] ?? ['sans' => 'sans-serif', 'serif' => 'serif', 'mono' => 'monospace'][$id] ?? 'sans-serif';
    $body = $theme['fonts']['body'] ?? VE_TOKENS_FONT_DEFAULTS['body'];
    $display = $theme['fonts']['display'] ?? VE_TOKENS_FONT_DEFAULTS['display'];
    ve_tokens_put($light, 'font/body', ['$type' => 'fontFamily', '$value' => $fontName($body)]);
    ve_tokens_put($light, 'font/display', ['$type' => 'fontFamily', '$value' => $display === 'body' ? '{font.body}' : $fontName($display)]);

    foreach ($ctx['styles'] as $style => $label) {
        $get = fn($prop) => $theme['type'][$style][$prop] ?? ve_tokens_type_default($style, $prop);
        $family = $get('family');
        if ($family) {
            ve_tokens_put($light, "type/$style/family", ['$type' => 'fontFamily',
                '$value' => in_array($family, ['body', 'display'], true) ? '{font.' . $family . '}' : $fontName($family)]);
        }
        $size = (string) $get('size');
        if (preg_match('/^clamp\(.*,\s*([^,]+)\)$/', $size, $m)) $size = trim($m[1]); // desktop size
        if ($d = ve_tokens_dim_out($size)) ve_tokens_put($light, "type/$style/size", ['$type' => 'dimension', '$value' => $d]);
        if (is_numeric($w = $get('weight'))) ve_tokens_put($light, "type/$style/weight", ['$type' => 'fontWeight', '$value' => (int) $w]);
        $line = (string) $get('line');
        if (is_numeric($line)) ve_tokens_put($light, "type/$style/line-height", ['$type' => 'number', '$value' => $line + 0]);
        elseif ($d = ve_tokens_dim_out($line)) ve_tokens_put($light, "type/$style/line-height", ['$type' => 'dimension', '$value' => $d]);
        $track = (string) $get('tracking');
        if (in_array($track, ['normal', '0'], true)) $track = '0em';
        if (preg_match('/^(-?[\d.]+)em$/', $track, $m)) {
            ve_tokens_put($light, "type/$style/letter-spacing", ['$type' => 'dimension', '$value' => ['value' => round((float) $m[1] * 100, 3), 'unit' => '%']]);
        } elseif ($d = ve_tokens_dim_out($track)) {
            ve_tokens_put($light, "type/$style/letter-spacing", ['$type' => 'dimension', '$value' => $d]);
        }
        if ($c = ve_tokens_color_out($get('color'))) ve_tokens_put($light, "type/$style/color", $c);
    }

    foreach ($ctx['options'] as $var => $o) {
        $v = $values['options'][$var] ?? null;
        if ($v === null || $v === '') continue;
        $path = ve_tokens_path_for('option', $var, null, $ctx);
        $out = ($o['type'] ?? '') === 'color' ? ve_tokens_color_out($v)
            : ($var === 'button-weight' ? ['$type' => 'fontWeight', '$value' => (int) $v] : ve_tokens_value_out($o['type'] ?? 'string', (string) $v));
        if ($out) ve_tokens_put($light, $path, $out + ['$description' => (isset($o['group']) ? $o['group'] . ': ' : '') . $o['label']]);
    }

    foreach (ve_components() as $family => $f) {
        $state = ve_component_state($family);
        foreach (ve_component_active($f, $state['variant'])['tokens'] as $t) {
            $v = $state['tokens'][$t['var']] ?? $t['default'];
            if ($v === null || $v === '') continue;
            $out = $t['type'] === 'color' ? ve_tokens_color_out($v) : ve_tokens_value_out($t['type'], $v);
            if ($out) ve_tokens_put($light, ve_tokens_path_for('component', $t['var'], $family, $ctx), $out + ['$description' => "{$f['label']}: {$t['label']}"]);
        }
    }

    $bp = (string) @file_get_contents(ve_tokens_breakpoints_file());
    foreach (VE_TOKENS_BREAKPOINTS as $name) {
        if (preg_match('/^\$bp-' . $name . ':\s*([^;]+);/m', $bp, $m) && ($d = ve_tokens_dim_out(trim($m[1])))) {
            ve_tokens_put($light, "breakpoint/$name", ['$type' => 'dimension', '$value' => $d, '$description' => 'Compile-time: recompile the CSS after importing a change']);
        }
    }
    // The dark file is the whole set (Figma's import wants every variable in every
    // mode), with the dark palette values; everything else equals the light mode.
    $dark = $light;
    $dark['$description'] = 'Visual Editor design tokens, dark mode. Only the palette colours differ from the light mode.';
    foreach ($darkColors as $token => $value) $dark['color'][$token]['$value'] = $value;
    return ['light' => $light, 'dark' => $dark];
}
