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
        if (preg_match('/^(light|dark)(-mode)?$/', $seg, $m)) {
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

/** A px length that equals one of the choices in rem (16px -> 1rem) becomes that choice, so the editor shows its chip. */
function ve_tokens_prefer_choice(string $value, array $choices): string
{
    if (!preg_match('/^(-?[\d.]+)px$/', $value, $m)) return $value;
    foreach ($choices as $c) {
        if (preg_match('/^(-?[\d.]+)rem$/', (string) $c['value'], $r) && abs((float) $r[1] * 16 - (float) $m[1]) < 0.001) return $c['value'];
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
 *   line    unitless, % -> number       tracking  % -> em (Figma gives letter spacing in %)
 *   duration  number = ms               easing  [x1, y1, x2, y2] -> cubic-bezier()
 *   weight  number or a keyword         angle   number = deg
 *   number
 */
function ve_tokens_css(string $kind, $v): ?string
{
    switch ($kind) {
        case 'length':
        case 'rem':
            $d = ve_tokens_dimension($v);
            if (!$d) return null;
            if ($kind === 'rem' && $d[1] === 'px') return ve_tokens_num($d[0] / 16) . 'rem';
            return ve_tokens_num($d[0]) . $d[1];
        case 'line':
            if (is_numeric($v)) return ve_tokens_num((float) $v);
            $d = ve_tokens_dimension($v);
            if (!$d) return null;
            return $d[1] === '%' ? ve_tokens_num($d[0] / 100) : ve_tokens_num($d[0]) . $d[1];
        case 'tracking':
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
            $names = ['thin' => 100, 'hairline' => 100, 'extralight' => 200, 'extra-light' => 200, 'ultralight' => 200, 'light' => 300,
                'normal' => 400, 'regular' => 400, 'book' => 400, 'medium' => 500, 'semibold' => 600, 'semi-bold' => 600, 'demibold' => 600,
                'bold' => 700, 'extrabold' => 800, 'extra-bold' => 800, 'ultrabold' => 800, 'black' => 900, 'heavy' => 900];
            if (is_string($v) && isset($names[strtolower(trim($v))])) return (string) $names[strtolower(trim($v))];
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
 * at (color/accent), else the palette colour with the same light value,
 * else 'transparent' for a fully transparent colour. Null when none fits.
 */
function ve_tokens_palette_ref(array $resolved, array $ctx, array $current): ?string
{
    foreach ($resolved['via'] as $alias) {
        $t = ve_tokens_target($alias, $ctx);
        if ($t && $t[0] === 'palette') return $t[1];
    }
    $hex = ve_tokens_hex($resolved['value'], $alpha);
    if ($hex === null) return null;
    if ($alpha === 0.0) return 'transparent';
    foreach ($current as $token => $values) {
        if (strtolower((string) $values['light']) === $hex) return $token;
    }
    return null;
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
        if ($from === $to) { $plan['unchanged']++; return; }
        $plan['changes'][$key] = ['key' => $key, 'label' => $label, 'from' => $from ?? '(default)', 'to' => $to, 'path' => $path, 'set' => $set];
    };
    $warn = function (string $path, string $text) use (&$plan) { $plan['warnings'][] = "$path: $text"; };

    // A text style property: value -> stored value or null (with a warning).
    $typeValue = function (string $prop, $raw, array $resolved, string $path) use ($ctx, $values, $fonts, $warn): ?string {
        $v = match ($prop) {
            'family' => ve_tokens_font($raw, true, $fonts),
            'size'   => ve_tokens_css('rem', $raw),
            'weight' => ve_tokens_css('weight', $raw),
            'line'   => ve_tokens_css('line', $raw),
            'tracking' => ve_tokens_css('tracking', $raw),
            'color'  => ve_tokens_palette_ref($resolved, $ctx, $values['colors']),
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
            if (!$resolved) { $warn($path, 'its alias ' . json_encode($token['value']) . ' points at no token.'); continue; }
            $raw = $resolved['value'];

            // Dark mode: only palette colours have a dark value; anything else must equal the light value.
            if ($mode === 'dark' && $target[0] !== 'palette') {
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
                        $v = ve_tokens_palette_ref($resolved, $ctx, $values['colors']);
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
                    $v = ve_tokens_font($raw, false, $fonts);
                    if ($v === null) { $warn($path, 'font “' . (is_array($raw) ? ($raw[0] ?? '') : (is_scalar($raw) ? $raw : '')) . '” is not uploaded. Upload its woff2 in Site > Typography, then import again.'); break; }
                    $add("font:{$target[1]}", 'Typography › ' . ($target[1] === 'body' ? 'Body font' : 'Headings font'),
                        $theme['fonts'][$target[1]] ?? null, $v, $path, ['font', $target[1], $v]);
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
                        $v = $typeValue($prop, $value, $r, $path);
                        if ($v === null) continue;
                        $propLabel = ['family' => 'font', 'size' => 'size', 'weight' => 'weight', 'line' => 'line height', 'tracking' => 'letter spacing', 'color' => 'colour'][$prop];
                        $add("type:$style:$prop", "Typography › {$ctx['styles'][$style]} › $propLabel",
                            $theme['type'][$style][$prop] ?? null, $v, $path, ['type', $style, $prop, $v]);
                    }
                    break;

                case 'component':
                    $t = $ctx['tokens'][$target[1]];
                    $current = $components[$t['family']]['tokens'][$t['var']] ?? $t['default'];
                    if ($t['type'] === 'color') {
                        $v = ve_tokens_palette_ref($resolved, $ctx, $values['colors']);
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
