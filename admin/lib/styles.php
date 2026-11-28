<?php
/**
 * Styling (Phase 2): everything is checked against site/styles.manifest.json.
 * Items and pages get classes from manifest groups and colours from the palette;
 * the global theme gets palette colours and option values.
 */

function ve_admin_manifest(): array
{
    static $manifest = null;
    if ($manifest === null) {
        $manifest = json_decode((string) @file_get_contents(dirname(__DIR__, 2) . '/site/styles.manifest.json'), true);
        if (!is_array($manifest)) {
            ve_admin_fail('site/styles.manifest.json is missing or not valid JSON.', 500);
        }
        $manifest += ['groups' => [], 'theme' => []];
        $manifest['theme'] += ['palette' => [], 'options' => [], 'type' => []];
        $manifest['theme']['type'] += ['styles' => [], 'fonts' => [], 'props' => []];
    }
    return $manifest;
}

/** Manifest groups offered for an item type ('page' for page settings). */
function ve_admin_groups_for(string $type): array
{
    return array_values(array_filter(ve_admin_manifest()['groups'], fn($g) => in_array($type, $g['applies'] ?? [], true)));
}

/**
 * Validate a full class list for an item type: every class must come from a group
 * that applies to the type, and exclusive groups allow one class at most.
 */
function ve_admin_validate_classes(string $type, string $classes): string
{
    $wanted = array_values(array_unique(preg_split('/\s+/', trim($classes), -1, PREG_SPLIT_NO_EMPTY) ?: []));
    $groupOf = [];
    foreach (ve_admin_groups_for($type) as $group) {
        foreach ($group['classes'] ?? [] as $c) {
            $groupOf[$c['class']] = $group;
        }
    }
    $used = [];
    foreach ($wanted as $class) {
        if (!isset($groupOf[$class])) {
            ve_admin_fail("The style “{$class}” is not available for this " . ve_admin_type_label($type) . '.');
        }
        $g = $groupOf[$class];
        if (!empty($g['exclusive']) && isset($used[$g['id']])) {
            ve_admin_fail("Pick only one option for “{$g['label']}”.");
        }
        $used[$g['id']] = true;
    }
    return implode(' ', $wanted);
}

function ve_admin_palette(): array
{
    return ve_admin_manifest()['theme']['palette'];
}

/** A colour setting: '' / null (none) or a palette token. */
function ve_admin_check_color($value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }
    $tokens = array_column(ve_admin_palette(), 'token');
    if (!is_string($value) || !in_array($value, $tokens, true)) {
        ve_admin_fail('Pick a colour from the palette.');
    }
    return $value;
}

/** Apply a style patch to an item: {classes?: "a b", settings?: {bg?, color?}}. */
function ve_admin_style_item(int $id, array $in): void
{
    $item = ve_admin_item($id);
    $set = [];
    if (array_key_exists('classes', $in)) {
        $set['classes'] = ve_admin_validate_classes($item['type'], (string) $in['classes']);
    }
    if (isset($in['settings']) && is_array($in['settings'])) {
        $settings = $item['settings'];
        foreach (['bg', 'color'] as $key) {
            if (array_key_exists($key, $in['settings'])) {
                $color = ve_admin_check_color($in['settings'][$key]);
                if ($color === null) unset($settings[$key]); else $settings[$key] = $color;
            }
        }
        $set['settings'] = ve_admin_encode($settings);
    }
    if ($set) {
        $cols = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($set)));
        q("UPDATE items SET $cols WHERE id = ?", [...array_values($set), $id]);
    }
}

/** Apply a style patch to a page: {classes?, bg?, color?, hide_header?, hide_footer?}. Returns the new settings. */
function ve_admin_style_page(int $id, array $in): array
{
    $json = q('SELECT settings FROM pages WHERE id = ?', [$id])->fetchColumn();
    if ($json === false) {
        ve_admin_fail('Page not found.', 404);
    }
    $settings = ve_json($json);
    if (array_key_exists('classes', $in)) {
        $settings['classes'] = ve_admin_validate_classes('page', (string) $in['classes']);
        unset($settings['full_width']); // replaced by the page-full class
    }
    foreach (['bg', 'color'] as $key) {
        if (array_key_exists($key, $in)) {
            $color = ve_admin_check_color($in[$key]);
            if ($color === null) unset($settings[$key]); else $settings[$key] = $color;
        }
    }
    foreach (['hide_header', 'hide_footer'] as $key) {
        if (array_key_exists($key, $in)) {
            if ($in[$key]) $settings[$key] = true; else unset($settings[$key]);
        }
    }
    q('UPDATE pages SET settings = ? WHERE id = ?', [ve_admin_encode($settings), $id]);
    return $settings;
}

/* ---------- global theme ---------- */

function ve_admin_theme(): array
{
    $json = q("SELECT `value` FROM settings WHERE `key` = 'theme'")->fetchColumn();
    $theme = $json !== false ? ve_json($json) : [];
    $theme['mode'] = ve_theme_mode($theme);
    $theme['vars'] = is_array($theme['vars'] ?? null) ? $theme['vars'] : [];
    $theme['dark'] = is_array($theme['dark'] ?? null) ? $theme['dark'] : [];
    $theme['fonts'] = is_array($theme['fonts'] ?? null) ? $theme['fonts'] : [];
    $theme['type'] = is_array($theme['type'] ?? null) ? $theme['type'] : [];
    return $theme;
}

/** Current value of every palette colour and option, defaults filled in from the manifest. */
function ve_admin_theme_values(array $theme): array
{
    // fonts / type hold only what is set; the editor reads defaults from the page's CSS.
    $out = ['mode' => $theme['mode'], 'colors' => [], 'options' => [], 'fonts' => (object) $theme['fonts'], 'type' => (object) $theme['type']];
    foreach (ve_admin_palette() as $p) {
        $var = 'color-' . $p['token'];
        $out['colors'][$p['token']] = [
            'light' => $theme['vars'][$var] ?? $p['light'],
            'dark'  => isset($p['dark']) ? ($theme['dark'][$var] ?? $p['dark']) : null,
        ];
    }
    foreach (ve_admin_manifest()['theme']['options'] as $o) {
        $value = $theme['vars'][$o['var']] ?? $o['default'] ?? null;
        // Colour options are stored as var(--color-<token>); the editor works with the token.
        if (($o['type'] ?? '') === 'color' && is_string($value) && preg_match('/^var\(--color-([a-z][a-z0-9-]*)\)$/', $value, $m)) $value = $m[1];
        $out['options'][$o['var']] = $value;
    }
    return $out;
}

/**
 * Update the theme: {mode?, colors?: {token: {light?, dark?}}, options?: {var: value}}.
 * Colours are #rrggbb; options must be one of the manifest choices.
 */
function ve_admin_update_theme(array $in): array
{
    $theme = ve_admin_theme();
    $hex = fn($v) => is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', $v);

    if (array_key_exists('mode', $in)) {
        if (!in_array($in['mode'], ['auto', 'light', 'dark'], true)) ve_admin_fail('Unknown colour mode.');
        $theme['mode'] = $in['mode'];
    }

    $palette = [];
    foreach (ve_admin_palette() as $p) $palette[$p['token']] = $p;
    foreach ((array) ($in['colors'] ?? []) as $token => $values) {
        $p = $palette[$token] ?? ve_admin_fail('Unknown palette colour.');
        $var = 'color-' . $token;
        foreach (['light', 'dark'] as $mode) {
            if (!is_array($values) || !array_key_exists($mode, $values)) continue;
            if ($mode === 'dark' && !isset($p['dark'])) ve_admin_fail("“{$p['label']}” has no dark-mode colour.");
            if (!$hex($values[$mode])) ve_admin_fail('Colours must look like #2f5bff.');
            $theme[$mode === 'light' ? 'vars' : 'dark'][$var] = strtolower($values[$mode]);
        }
        // A colour that changes with the mode always has both values, so dark mode never shows a light value.
        if (isset($p['dark'])) {
            $theme['vars'][$var] ??= $p['light'];
            $theme['dark'][$var] ??= $p['dark'];
        }
    }

    $options = [];
    foreach (ve_admin_manifest()['theme']['options'] as $o) $options[$o['var']] = $o;
    foreach ((array) ($in['options'] ?? []) as $var => $value) {
        $o = $options[$var] ?? ve_admin_fail('Unknown setting.');
        if (($o['type'] ?? '') === 'color') {
            // A palette colour or transparent; stored as CSS so the theme block needs no manifest.
            if ($value === 'transparent') { $theme['vars'][$var] = 'transparent'; continue; }
            if (!in_array($value, array_column(ve_admin_palette(), 'token'), true)) ve_admin_fail("Pick one of the palette colours for “{$o['label']}”.");
            $theme['vars'][$var] = 'var(--color-' . $value . ')';
            continue;
        }
        if (!in_array($value, array_column($o['choices'] ?? [], 'value'), true)) ve_admin_fail("Pick one of the choices for “{$o['label']}”.");
        $theme['vars'][$var] = $value;
    }

    if (isset($in['fonts']) || isset($in['type'])) ve_admin_update_type($theme, $in);

    q("INSERT INTO settings (`key`, `value`) VALUES ('theme', ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)", [
        json_encode($theme, JSON_UNESCAPED_SLASHES),
    ]);
    return $theme;
}

/** Font ids the owner may pick: the manifest's system stacks and the uploaded fonts. */
function ve_admin_font_ids(): array
{
    return [...array_column(ve_admin_manifest()['theme']['type']['fonts'], 'id'), ...array_keys(ve_fonts(ve_admin_setting('fonts') ?? []))];
}

/**
 * Typography from the editor: {fonts?: {body|display: id|null},
 * type?: {style: {prop: value|null} | null}}. null resets to the default.
 * The editor offers only the manifest choices, so only those are accepted
 * here; the token import (Phase 2c) checks with ve_type_value() instead.
 */
function ve_admin_update_type(array &$theme, array $in): void
{
    $type = ve_admin_manifest()['theme']['type'];
    $fonts = ve_admin_font_ids();

    foreach ((array) ($in['fonts'] ?? []) as $role => $font) {
        if (!in_array($role, ['body', 'display'], true)) ve_admin_fail('Unknown font role.');
        if ($font === null) { unset($theme['fonts'][$role]); continue; }
        if (!in_array($font, $fonts, true)) ve_admin_fail('Pick one of the fonts.');
        $theme['fonts'][$role] = $font;
    }

    $styles = array_column($type['styles'], 'label', 'id');
    $palette = array_column(ve_admin_palette(), 'token');
    foreach ((array) ($in['type'] ?? []) as $style => $props) {
        if (!isset($styles[$style])) ve_admin_fail('Unknown text style.');
        if ($props === null) { unset($theme['type'][$style]); continue; }
        if (!is_array($props)) ve_admin_fail('Bad text style.');
        foreach ($props as $prop => $value) {
            if (!in_array($prop, VE_TYPE_PROPS, true)) ve_admin_fail('Unknown text style setting.');
            if ($value === null) { unset($theme['type'][$style][$prop]); continue; }
            $ok = match ($prop) {
                'family' => in_array($value, ['body', 'display', ...$fonts], true),
                'color'  => in_array($value, $palette, true),
                default  => in_array($value, array_column($type['props'][$prop]['choices'] ?? [], 'value'), true),
            };
            if (!$ok) ve_admin_fail("Pick one of the choices for “{$styles[$style]}”.");
            $theme['type'][$style][$prop] = (string) $value;
        }
        if (empty($theme['type'][$style])) unset($theme['type'][$style]);
    }
}

/* ---------- component variants (Phase 2b) ---------- */

/**
 * Installed component families for the editor, each with its current state.
 * Merged from site/project.json and the installed family.json / variant.json
 * (site/lib/components.php), so a new variant shows up with no editor changes.
 */
function ve_admin_components_config(): array
{
    $out = [];
    foreach (ve_components() as $family => $f) {
        $out[] = [
            'family'   => $family,
            'label'    => $f['label'],
            'variants' => array_values($f['variants']),
            'groups'   => $f['groups'],
            'tokens'   => $f['tokens'],
            'state'    => ve_component_state($family),
        ];
    }
    return $out;
}

/**
 * One component token value, checked and normalised, or a 422 that says what
 * the token takes: a palette colour (or 'transparent'), one of the choices,
 * or any valid value of a free-value type (length, duration, easing, angle,
 * number), also outside the choices, so an import can set exact values.
 */
function ve_admin_component_token(array $t, $value): string
{
    if ($t['type'] === 'color') {
        if ($value !== 'transparent') ve_admin_check_color($value);
        return $value;
    }
    $clean = ve_token_check($t, $value);
    if ($clean !== null) return $clean;
    $show = is_scalar($value) ? (string) $value : 'this';
    ve_admin_fail(match ($t['type']) {
        'choice'   => "Pick one of the choices for “{$t['label']}”.",
        'length'   => "“{$t['label']}” needs a length like 16px, 1.5rem or 50% (not “{$show}”).",
        'duration' => "“{$t['label']}” needs a duration like 300ms or .45s (not “{$show}”).",
        'easing'   => "“{$t['label']}” needs an easing like ease-in-out or cubic-bezier(.2, .7, .2, 1) (not “{$show}”).",
        'angle'    => "“{$t['label']}” needs an angle like 90deg (not “{$show}”).",
        default    => "“{$t['label']}” needs a number (not “{$show}”).",
    });
}

/**
 * Update the owner's choices for one family:
 *   {family, variant?, classes?: "a b", tokens?: {var: value|null}}
 * Classes must come from option groups active for the (new) variant; token
 * values are checked by ve_admin_component_token(). Returns ['state' => ..., 'css' => ...].
 */
function ve_admin_update_component(array $in): array
{
    $family = (string) ($in['family'] ?? '');
    $f = ve_components()[$family] ?? ve_admin_fail('This component is not installed. Run admin/tools/setup.php.');

    // Read fresh (ve_settings() is cached per request).
    $json = q("SELECT `value` FROM settings WHERE `key` = 'components'")->fetchColumn();
    $all = $json !== false ? ve_json($json) : [];
    $stored = is_array($all[$family] ?? null) ? $all[$family] : [];

    if (array_key_exists('variant', $in)) {
        if (!isset($f['variants'][$in['variant']])) ve_admin_fail("Unknown {$f['label']} variant.");
        $stored['variant'] = $in['variant'];
    }
    $variant = ve_component_state($family, $stored)['variant'];
    $active = ve_component_active($f, $variant);

    if (array_key_exists('classes', $in)) {
        $wanted = array_values(array_unique(preg_split('/\s+/', trim((string) $in['classes']), -1, PREG_SPLIT_NO_EMPTY) ?: []));
        $groupOf = [];
        foreach ($active['groups'] as $g) {
            foreach ($g['classes'] as $c) $groupOf[$c['class']] = $g;
        }
        $used = [];
        foreach ($wanted as $class) {
            $g = $groupOf[$class] ?? ve_admin_fail("The option “{$class}” is not available for this {$f['label']}.");
            if ($g['exclusive'] && isset($used[$g['id']])) ve_admin_fail("Pick only one option for “{$g['label']}”.");
            $used[$g['id']] = true;
        }
        $stored['classes'] = implode(' ', $wanted);
    }

    if (isset($in['tokens']) && is_array($in['tokens'])) {
        $byVar = array_column($active['tokens'], null, 'var');
        $tokens = is_array($stored['tokens'] ?? null) ? $stored['tokens'] : [];
        foreach ($in['tokens'] as $var => $value) {
            $t = $byVar[$var] ?? ve_admin_fail('Unknown setting.');
            if ($value === null || $value === '') {
                unset($tokens[$var]);
                continue;
            }
            $tokens[$var] = ve_admin_component_token($t, $value);
        }
        $stored['tokens'] = $tokens;
    }

    $all[$family] = $stored;
    q("INSERT INTO settings (`key`, `value`) VALUES ('components', ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)", [
        json_encode($all, JSON_UNESCAPED_SLASHES),
    ]);
    return ['state' => ve_component_state($family, $stored), 'css' => ve_components_css($all)];
}
