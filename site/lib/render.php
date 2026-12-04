<?php
/**
 * Page renderer. Reads pages and items from the database and renders them
 * with the templates in /site/templates. Knows nothing about the admin core.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/components.php';
require_once __DIR__ . '/chrome.php';
require_once __DIR__ . '/fonts.php';

const VE_CONTAINER_TYPES = ['section', 'row', 'col'];

/* ---------- helpers ---------- */

function e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function ve_base_url(): string
{
    $configured = ve_config()['base_url'] ?? null;
    if ($configured) {
        return rtrim($configured, '/');
    }
    $dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
    // A script in a subfolder (e.g. admin/api.php) still resolves to the project root URL.
    $root = str_replace('\\', '/', (string) realpath(dirname(__DIR__, 2)));
    $scriptDir = str_replace('\\', '/', dirname((string) realpath($_SERVER['SCRIPT_FILENAME'] ?? '')));
    if ($root !== '' && str_starts_with($scriptDir, $root)) {
        $sub = substr($scriptDir, strlen($root));
        if ($sub !== '' && str_ends_with($dir, $sub)) {
            $dir = substr($dir, 0, -strlen($sub));
        }
    }
    return rtrim($dir, '/');
}

function ve_url(string $path = ''): string
{
    return ve_base_url() . '/' . ltrim($path, '/');
}

/** Keep only safe class-name characters. Classes come from the style manifest. */
function ve_classes(?string $classes): string
{
    $parts = preg_split('/\s+/', trim((string) $classes)) ?: [];
    $safe = array_filter($parts, fn($c) => preg_match('/^[a-z][a-z0-9-]*$/', $c));
    return implode(' ', array_unique($safe));
}

/** Colour setting -> CSS value. Palette tokens ("accent") become var(--color-accent). */
function ve_color(?string $value): string
{
    $value = trim((string) $value);
    if (preg_match('/^[a-z][a-z0-9-]*$/', $value)) {
        return 'var(--color-' . $value . ')';
    }
    return preg_replace('/[^#a-zA-Z0-9(),.% -]/', '', $value);
}

/** Plain CSS value from settings (no braces, semicolons or quotes). */
function ve_css_value(string $value): string
{
    return preg_replace('/[^#a-zA-Z0-9(),.% -]/', '', $value);
}

function ve_json(?string $json): array
{
    if ($json === null || $json === '') {
        return [];
    }
    $data = json_decode($json, true);
    return is_array($data) ? $data : [];
}

/* ---------- data ---------- */

/** All settings (key -> decoded JSON), read once per request; $refresh re-reads after a change. */
function ve_settings(bool $refresh = false): array
{
    static $settings = null;
    if ($settings === null || $refresh) {
        $settings = [];
        foreach (q('SELECT `key`, `value` FROM settings')->fetchAll() as $row) {
            $settings[$row['key']] = json_decode($row['value'], true);
        }
    }
    return $settings;
}

function ve_get_page(string $slug): ?array
{
    $page = q('SELECT * FROM pages WHERE slug = ? AND status = "published" LIMIT 1', [$slug])->fetch();
    if (!$page) {
        return null;
    }
    $page['settings'] = ve_json($page['settings']);
    return $page;
}

/** Current slug of a page that used to live at $oldSlug, or null. */
function ve_redirect_target(string $oldSlug): ?string
{
    try {
        $slug = q('SELECT p.slug FROM redirects r JOIN pages p ON p.id = r.page_id
                   WHERE r.old_slug = ? AND p.status = "published" LIMIT 1', [$oldSlug])->fetchColumn();
    } catch (PDOException) {
        return null; // redirects table not created yet (migration 003)
    }
    return $slug !== false && $slug !== $oldSlug ? $slug : null;
}

/** All items of a page, as a tree ordered by sort. */
function ve_get_items(int $pageId): array
{
    $rows = q('SELECT * FROM items WHERE page_id = ? ORDER BY sort, id', [$pageId])->fetchAll();
    $byParent = [];
    foreach ($rows as $row) {
        $row['content']  = ve_json($row['content']);
        $row['settings'] = ve_json($row['settings']);
        $byParent[(int) $row['parent_id']][] = $row;
    }
    $build = function (int $parentId) use (&$build, $byParent): array {
        $out = [];
        foreach ($byParent[$parentId] ?? [] as $item) {
            $item['children'] = $build((int) $item['id']);
            $out[] = $item;
        }
        return $out;
    };
    return $build(0);
}

function ve_media(?int $id): ?array
{
    static $cache = [];
    if (!$id) {
        return null;
    }
    if (!array_key_exists($id, $cache)) {
        $cache[$id] = q('SELECT * FROM media WHERE id = ?', [$id])->fetch() ?: null;
    }
    return $cache[$id];
}

function ve_media_url(?array $media): string
{
    return $media ? ve_url('uploads/' . $media['filename']) : '';
}

/* ---------- rendering ---------- */

function ve_template(string $name, array $vars = []): string
{
    $file = dirname(__DIR__) . '/templates/' . $name . '.php';
    if (!is_file($file)) {
        return '<!-- missing template: ' . e($name) . ' -->';
    }
    extract($vars, EXTR_SKIP);
    ob_start();
    include $file;
    return (string) ob_get_clean();
}

function ve_render_item(array $item): string
{
    $type = preg_replace('/[^a-z0-9_-]/', '', $item['type']);
    $children = '';
    if (in_array($type, VE_CONTAINER_TYPES, true)) {
        foreach ($item['children'] as $child) {
            $children .= ve_render_item($child);
        }
    }

    $s = $item['settings'];
    $style = [];
    $classes = (string) $item['classes'];
    if (!empty($s['bg'])) {
        $style[] = '--item-bg:' . ve_color($s['bg']);
        $classes .= ' has-bg';
    }
    if (!empty($s['color'])) {
        $style[] = '--item-color:' . ve_color($s['color']);
        $classes .= ' has-color';
    }
    if (!empty($s['width']))  $style[] = '--item-width:' . preg_replace('/[^a-z0-9.%]/', '', $s['width']);

    // A copy of a reusable component (admin feature): only marked, it renders like any item.
    $instance = !empty($item['component_id']) ? sprintf(' data-ve-instance="%d"', $item['component_id']) : '';

    return ve_template('items/' . $type, [
        'item'     => $item,
        'content'  => $item['content'],
        'children' => $children,
        // Shared attributes: the editor (when present) finds items by data-ve-id.
        'attrs'    => sprintf(
            'data-ve-id="%d" data-ve-type="%s"%s class="ve-%s %s"%s',
            $item['id'],
            e($type),
            $instance,
            e($type),
            e(ve_classes($classes)),
            $style ? ' style="' . e(implode(';', $style)) . '"' : ''
        ),
    ]);
}

/** Body class + style for a page's settings (classes from the manifest, bg/color from the palette). */
function ve_page_body(array $page): array
{
    $ps = is_array($page['settings'] ?? null) ? $page['settings'] : [];
    $classes = ve_classes(trim('ve-page ' . ($ps['classes'] ?? '') . (!empty($ps['full_width']) ? ' page-full' : '')));
    $style = [];
    if (!empty($ps['bg']))    $style[] = '--page-bg:' . ve_color($ps['bg']);
    if (!empty($ps['color'])) $style[] = '--page-color:' . ve_color($ps['color']);
    return ['class' => $classes, 'style' => implode(';', $style)];
}

/**
 * Global theme -> CSS custom properties. 'vars' apply everywhere, 'dark' only in
 * dark mode (forced, or "auto" + a dark system setting).
 */
function ve_theme_css(array $theme): string
{
    $block = function (array $vars): string {
        $out = [];
        foreach ($vars as $name => $value) {
            if (is_string($name) && preg_match('/^[a-z0-9-]+$/', $name) && is_scalar($value)) {
                $out[] = '--' . $name . ':' . ve_css_value((string) $value);
            }
        }
        return implode(';', $out);
    };
    $css = '';
    $light = $block($theme['vars'] ?? []);
    $type = ve_type_css($theme);
    if ($light !== '' || $type !== '') {
        $css .= ':root{' . implode(';', array_filter([$light, $type])) . '}';
    }
    if ($dark = $block($theme['dark'] ?? [])) {
        $css .= ':root[data-theme="dark"]{' . $dark . '}'
              . '@media (prefers-color-scheme: dark){:root[data-theme="auto"]{' . $dark . '}}';
    }
    return $css;
}

/** Text style properties (settings.theme.type): style => prop => value. */
const VE_TYPE_PROPS = ['family', 'size', 'weight', 'line', 'tracking', 'color'];

/**
 * A text style or font role value as safe CSS, or null when it is not valid
 * for that property. Used when rendering, by the editor's checks and by the
 * token import, so every path accepts the same values.
 *   family   font id: body | display (roles), sans | serif | mono, an uploaded font
 *   color    palette token
 *   size     length or clamp()/min()/max()/calc() of lengths
 *   weight   100–900
 *   line     number or length
 *   tracking normal or a length
 */
function ve_type_value(string $prop, $value): ?string
{
    if (!is_string($value) && !is_int($value) && !is_float($value)) return null;
    $v = trim((string) $value);
    $len = '-?(?:\\d+|\\d*\\.\\d+)(?:px|rem|em|vw|vh|vmin|vmax|ch|%)';
    switch ($prop) {
        case 'family':
            return preg_match('/^[a-z][a-z0-9-]*$/', $v) ? 'var(--font-' . $v . ')' : null;
        case 'color':
            return preg_match('/^[a-z][a-z0-9-]*$/', $v) ? ve_color($v) : null;
        case 'size':
            if (preg_match("/^$len$/", $v)) return $v;
            return strlen($v) <= 120 && preg_match('/^(clamp|min|max|calc)\\([0-9a-z.,%+*\\/ ()-]+\\)$/i', $v) ? $v : null;
        case 'weight':
            return preg_match('/^[1-9]00$/', $v) ? $v : null;
        case 'line':
            return $v === 'normal' || preg_match('/^(?:\\d+|\\d*\\.\\d+)$/', $v) || preg_match("/^$len$/", $v) ? $v : null;
        case 'tracking':
            return $v === 'normal' || $v === '0' || preg_match("/^$len$/", $v) ? $v : null;
    }
    return null;
}

/** Font roles and text styles of a theme as custom properties (no braces). */
function ve_type_css(array $theme): string
{
    $out = [];
    foreach (['body', 'display'] as $role) {
        $font = $theme['fonts'][$role] ?? null;
        // A role never points at itself (or body at display: display defaults to body).
        if (!is_string($font) || $font === $role || ($role === 'body' && $font === 'display')) continue;
        if ($css = ve_type_value('family', $font)) $out[] = "--font-$role:$css";
    }
    foreach ((array) ($theme['type'] ?? []) as $style => $props) {
        if (!is_string($style) || !preg_match('/^[a-z][a-z0-9-]*$/', $style) || !is_array($props)) continue;
        foreach (VE_TYPE_PROPS as $prop) {
            if (!isset($props[$prop])) continue;
            if (($css = ve_type_value($prop, $props[$prop])) !== null) $out[] = "--type-$style-$prop:$css";
        }
    }
    return implode(';', $out);
}

function ve_theme_mode(array $theme): string
{
    return in_array($theme['mode'] ?? '', ['light', 'dark', 'auto'], true) ? $theme['mode'] : 'auto';
}

/** The page being rendered (menu items mark their current link). ve_render_page() sets it. */
function ve_current_page(?array $set = null): ?array
{
    static $page = null;
    if ($set !== null) $page = $set;
    return $page;
}

/** All items of a page rendered, in order. */
function ve_render_items(int $pageId): string
{
    $out = '';
    foreach (ve_get_items($pageId) as $item) {
        $out .= ve_render_item($item);
    }
    return $out;
}

function ve_render_page(array $page): string
{
    ve_current_page($page);
    $body = ve_render_items((int) $page['id']);
    return ve_template('layout', [
        'page'     => $page,
        'body'     => $body,
        'settings' => ve_settings(),
        'og'       => ve_media($page['og_image_id'] ? (int) $page['og_image_id'] : null),
    ]);
}
