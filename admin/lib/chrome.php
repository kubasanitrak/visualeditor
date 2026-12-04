<?php
/**
 * Site chrome editing (Phase 2b): menus, social links, header and footer
 * content. Storage format: site/lib/chrome.php. Everything is validated here
 * before it is saved; the renderer checks again when it outputs.
 */

const VE_ADMIN_MENU_MAX = 30;

function ve_admin_setting(string $key): ?array
{
    $json = q('SELECT `value` FROM settings WHERE `key` = ?', [$key])->fetchColumn();
    $value = $json === false ? null : json_decode($json, true);
    return is_array($value) ? $value : null;
}

function ve_admin_setting_put(string $key, array $value): void
{
    q('INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)', [
        $key, json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
    ]);
}

/** Published pages except 404, as menu links: what the top menu shows before it is saved. */
function ve_admin_auto_menu(): array
{
    $rows = q("SELECT id FROM pages WHERE status = 'published' AND slug <> '404' ORDER BY sort, id")->fetchAll(PDO::FETCH_COLUMN);
    return array_map(fn($id) => ['type' => 'page', 'page' => (int) $id], $rows);
}

/** Saved menus, with the automatic top menu filled in when nothing is saved yet. */
function ve_admin_nav(): array
{
    $nav = ve_admin_setting('nav');
    return [
        'top'    => $nav !== null && isset($nav['top']) ? $nav['top'] : ve_admin_auto_menu(),
        'footer' => $nav['footer'] ?? [],
        'social' => $nav['social'] ?? [],
        'saved'  => $nav !== null,
    ];
}

/** Everything the Site panel's Navigation and Header & footer tabs need. */
function ve_admin_chrome_data(): array
{
    $header = ve_admin_setting('header') ?? [];
    $logo = !empty($header['logo']) ? q('SELECT * FROM media WHERE id = ?', [(int) $header['logo']])->fetch() : null;
    $site = (string) (ve_settings()['site_name'] ?? ve_config()['site_name'] ?? '');
    return [
        'nav'      => ve_admin_nav(),
        'header'   => $header + ['show_title' => true],
        'footer'   => ve_admin_setting('footer') ?? ['text' => '© {year} {site}'],
        'logo'     => $logo ? ve_admin_media_out($logo) : null,
        'site'     => $site,
        'pages'    => array_map(fn($p) => ['id' => (int) $p['id'], 'title' => $p['title'], 'slug' => $p['slug'], 'status' => $p['status']],
                         q("SELECT id, title, slug, status FROM pages WHERE slug <> '404' AND slug NOT LIKE '\\_%' ORDER BY sort, id")->fetchAll()),
        'networks' => VE_SOCIAL_NETWORKS,
        'installed'=> array_keys(ve_components()),
    ];
}

function ve_admin_plain(mixed $value, int $max, string $what, bool $multiline = false): string
{
    if (!is_string($value) && !is_numeric($value) && $value !== null) ve_admin_fail("$what must be text.");
    $text = str_replace("\r", '', (string) $value);
    $text = $multiline
        ? implode("\n", array_map('trim', explode("\n", preg_replace("/[ \t]+/", ' ', $text))))
        : preg_replace('/\s+/', ' ', $text);
    $text = trim(strip_tags($text));
    if (mb_strlen($text) > $max) ve_admin_fail("$what is too long (max $max characters).");
    return $text;
}

/** "example.com/x" or "www.example.com" -> "https://..." (an address typed without its scheme). */
function ve_admin_add_scheme(string $url): string
{
    return preg_match('#^[a-z0-9-]+(\.[a-z0-9-]+)+(/\S*)?$#i', $url) ? 'https://' . $url : $url;
}

/** One menu: a list of links (page / url / anchor). */
function ve_admin_check_menu(mixed $items, string $name): array
{
    if (!is_array($items) || !array_is_list($items)) ve_admin_fail("The $name menu must be a list of links.");
    if (count($items) > VE_ADMIN_MENU_MAX) ve_admin_fail('A menu can have at most ' . VE_ADMIN_MENU_MAX . ' links.');
    $out = [];
    foreach ($items as $n => $item) {
        $pos = 'Link ' . ($n + 1) . " in the $name menu";
        if (!is_array($item)) ve_admin_fail("$pos is not valid.");
        $label = ve_admin_plain($item['label'] ?? '', 80, "$pos: the label");
        $link = ve_admin_check_link($item, $pos);
        // A page link may use the page title; other links need a label.
        if ($label === '' && $link['type'] !== 'page') ve_admin_fail("$pos: give the link a label.");
        if ($label !== '') $link['label'] = $label;
        $out[] = $link;
    }
    return $out;
}

/**
 * One link target (menus, Button item): {type: page, page, anchor?} |
 * {type: url, url} | {type: anchor, anchor}. Returns it cleaned, without a label.
 */
function ve_admin_check_link(mixed $item, string $pos): array
{
    if (!is_array($item)) ve_admin_fail("$pos is not valid.");
    $anchor = (string) ($item['anchor'] ?? '');
    if ($anchor !== '' && !preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/', $anchor)) ve_admin_fail("$pos: an anchor is a word like “contact” (letters, digits, - and _).");
    switch ($item['type'] ?? '') {
        case 'page':
            $page = (int) ($item['page'] ?? 0);
            if (!q('SELECT id FROM pages WHERE id = ?', [$page])->fetchColumn()) ve_admin_fail("$pos: choose a page.");
            return ['type' => 'page', 'page' => $page] + ($anchor !== '' ? ['anchor' => $anchor] : []);
        case 'url':
            $url = ve_admin_add_scheme(trim((string) ($item['url'] ?? '')));
            if ($url === '' || ve_safe_href($url) === '' || str_starts_with($url, '#')) ve_admin_fail("$pos: enter a full address, e.g. https://example.com.");
            return ['type' => 'url', 'url' => mb_substr($url, 0, 2000)];
        case 'anchor':
            if ($anchor === '') ve_admin_fail("$pos: enter the anchor, e.g. contact.");
            return ['type' => 'anchor', 'anchor' => $anchor];
    }
    ve_admin_fail("$pos has an unknown type.");
}

function ve_admin_check_social(mixed $items): array
{
    if (!is_array($items) || !array_is_list($items)) ve_admin_fail('Social links must be a list.');
    if (count($items) > count(VE_SOCIAL_NETWORKS)) ve_admin_fail('Too many social links.');
    $out = [];
    foreach ($items as $n => $item) {
        $network = (string) ($item['network'] ?? '');
        if (!isset(VE_SOCIAL_NETWORKS[$network])) ve_admin_fail('Social link ' . ($n + 1) . ': choose a network.');
        $label = VE_SOCIAL_NETWORKS[$network];
        $url = trim((string) ($item['url'] ?? ''));
        if ($network === 'email') {
            $address = preg_replace('/^mailto:/i', '', $url);
            if (!filter_var($address, FILTER_VALIDATE_EMAIL)) ve_admin_fail("$label: enter an email address.");
            $url = $address;
        } else {
            $url = ve_admin_add_scheme($url);
            if (!preg_match('#^https?://[^\s/$.?\#].[^\s]*$#i', $url)) ve_admin_fail("$label: enter the full address of your profile, e.g. https://….");
        }
        $out[] = ['network' => $network, 'url' => mb_substr($url, 0, 2000)];
    }
    return $out;
}

/**
 * Update chrome content:
 *   {nav?: {top?, footer?, social?}, header?: {title?, show_title?, tagline?, logo?, menu_label?, close_label?}, footer?: {text?}}
 * Each part merges into what is stored; menus are replaced as a whole.
 */
function ve_admin_chrome_update(array $in): void
{
    if (isset($in['nav'])) {
        if (!is_array($in['nav'])) ve_admin_fail('Invalid menus.');
        $nav = ve_admin_nav();
        unset($nav['saved']);
        foreach (['top' => 'top', 'footer' => 'footer'] as $key => $name) {
            if (array_key_exists($key, $in['nav'])) $nav[$key] = ve_admin_check_menu($in['nav'][$key], $name);
        }
        if (array_key_exists('social', $in['nav'])) $nav['social'] = ve_admin_check_social($in['nav']['social']);
        ve_admin_setting_put('nav', $nav);
    }

    if (isset($in['header'])) {
        if (!is_array($in['header'])) ve_admin_fail('Invalid header.');
        $h = ve_admin_setting('header') ?? [];
        $set = $in['header'];
        if (array_key_exists('title', $set))       $h['title'] = ve_admin_plain($set['title'], 120, 'The title');
        if (array_key_exists('tagline', $set))     $h['tagline'] = ve_admin_plain($set['tagline'], 160, 'The tagline');
        if (array_key_exists('show_title', $set))  $h['show_title'] = (bool) $set['show_title'];
        if (array_key_exists('layout', $set))      $h['layout'] = ve_admin_region_layout('header', $set['layout']);
        if (array_key_exists('menu_label', $set))  $h['menu_label'] = ve_admin_plain($set['menu_label'], 30, 'The menu button text');
        if (array_key_exists('close_label', $set)) $h['close_label'] = ve_admin_plain($set['close_label'], 30, 'The close text');
        if (array_key_exists('logo', $set)) {
            if ($set['logo'] === null || $set['logo'] === '') {
                unset($h['logo']);
            } else {
                $kind = q('SELECT kind FROM media WHERE id = ?', [(int) $set['logo']])->fetchColumn();
                if ($kind !== 'image') ve_admin_fail('Choose an image for the logo.');
                $h['logo'] = (int) $set['logo'];
            }
        }
        ve_admin_setting_put('header', $h);
    }

    if (isset($in['footer'])) {
        if (!is_array($in['footer'])) ve_admin_fail('Invalid footer.');
        $f = ve_admin_setting('footer') ?? [];
        if (array_key_exists('text', $in['footer'])) $f['text'] = ve_admin_plain($in['footer']['text'], 500, 'The footer text', true);
        if (array_key_exists('layout', $in['footer'])) $f['layout'] = ve_admin_region_layout('footer', $in['footer']['layout']);
        ve_admin_setting_put('footer', $f);
    }
}

/**
 * Header or footer layout: 'template' (the installed variant) or 'custom' (built
 * from blocks). Switching to custom the first time creates its hidden page with
 * starter blocks; switching back keeps those blocks for later.
 */
function ve_admin_region_layout(string $region, mixed $layout): string
{
    if (!in_array($layout, ['template', 'custom'], true)) ve_admin_fail('Choose Template or Built from blocks.');
    if ($layout === 'custom' && !ve_region_page($region)) ve_admin_region_create($region);
    return $layout;
}

/** The hidden page of a region (status draft, slug _header / _footer), with starter blocks. */
function ve_admin_region_create(string $region): int
{
    $site = (string) (ve_settings()['site_name'] ?? ve_config()['site_name'] ?? '');
    $col = fn(array ...$kids) => ['type' => 'col', 'children' => $kids];
    $tree = $region === 'header'
        ? ['type' => 'section', 'children' => [['type' => 'row', 'classes' => 'cols-2 align-center stack-never', 'children' => [
            $col(['type' => 'brand']),
            $col(['type' => 'menu', 'content' => ['menu' => 'top'], 'classes' => 'text-right']),
          ]]]]
        : ['type' => 'section', 'children' => [['type' => 'row', 'classes' => 'cols-3 align-center', 'children' => [
            $col(['type' => 'text', 'content' => ['html' => '<p>© ' . date('Y') . ' ' . htmlspecialchars($site, ENT_QUOTES) . '</p>'], 'classes' => 'type-small']),
            $col(['type' => 'menu', 'content' => ['menu' => 'footer'], 'classes' => 'text-center']),
            $col(['type' => 'menu', 'content' => ['menu' => 'social'], 'classes' => 'text-right']),
          ]]]];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        q("INSERT INTO pages (slug, title, status, settings, sort) VALUES (?, ?, 'draft', '{}', 0)",
            [VE_REGION_PAGES[$region], $region === 'header' ? 'Header (built from blocks)' : 'Footer (built from blocks)']);
        $id = (int) $pdo->lastInsertId();
        ve_admin_insert_tree($id, null, 10, $tree);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    return $id;
}

/** Fresh header and footer HTML for a page, after a change (for the live preview). */
function ve_admin_chrome_html(int $pageId): array
{
    ve_settings(true);
    $page = q('SELECT * FROM pages WHERE id = ?', [$pageId])->fetch() ?: ['id' => 0, 'slug' => ''];
    if (isset($page['settings'])) $page['settings'] = ve_json($page['settings']);
    ve_current_page($page); // menu items mark the current page
    return ['header' => ve_render_header($page), 'footer' => ve_render_footer($page)];
}

/** A new page: add it to the top menu, or keep it out of an automatic one. */
function ve_admin_nav_new_page(int $pageId, bool $inMenu): void
{
    $saved = ve_admin_setting('nav');
    if ($saved === null) {
        if ($inMenu) return; // the automatic menu already lists every published page
        $nav = ['top' => array_values(array_filter(ve_admin_auto_menu(), fn($l) => $l['page'] !== $pageId)), 'footer' => [], 'social' => []];
    } else {
        $nav = $saved;
        if (!$inMenu) return;
        $nav['top'] = array_values($nav['top'] ?? []);
        if (count($nav['top']) >= VE_ADMIN_MENU_MAX) return;
        $nav['top'][] = ['type' => 'page', 'page' => $pageId];
    }
    ve_admin_setting_put('nav', $nav);
}
