<?php
/**
 * Site chrome: header, navigation and footer around every page.
 *
 * Content lives in the settings table (no table of its own):
 *   nav    {"top": [link...], "footer": [link...], "social": [{"network": "instagram", "url": "https://..."}]}
 *          link = {"type": "page", "page": 2, "label"?: "Work", "anchor"?: "contact"}
 *               | {"type": "url", "url": "https://...", "label": "Shop"}
 *               | {"type": "anchor", "anchor": "contact", "label": "Contact"}   (on the current page)
 *          Page links point to the page id, so a slug change never breaks a menu.
 *          With no 'nav' setting yet, the top menu lists the published pages.
 *   header {"title"?, "show_title"?: bool, "tagline"?, "logo"?: media id, "menu_label"?, "close_label"?}
 *   footer {"text"?: plain text, {year} and {site} are replaced}
 * A page hides them with its settings 'hide_header' / 'hide_footer'.
 *
 * Look and behaviour come from the installed component variants
 * (site/lib/components.php). A family that is not installed is not rendered.
 * A variant may ship its own template (<family>.php in its folder); otherwise
 * site/templates/<family>.php is used.
 */

/** Social networks the footer knows: network => label. Icons: site/icons/social/<network>.svg. */
const VE_SOCIAL_NETWORKS = [
    'instagram' => 'Instagram',
    'facebook'  => 'Facebook',
    'x'         => 'X',
    'linkedin'  => 'LinkedIn',
    'youtube'   => 'YouTube',
    'vimeo'     => 'Vimeo',
    'behance'   => 'Behance',
    'dribbble'  => 'Dribbble',
    'pinterest' => 'Pinterest',
    'tiktok'    => 'TikTok',
    'github'    => 'GitHub',
    'email'     => 'Email',
    'website'   => 'Website',
];

/** An href that is safe to output: http(s), mailto, tel, site-relative or #anchor. Else ''. */
function ve_safe_href(string $url): string
{
    $url = trim($url);
    if ($url === '') return '';
    if (preg_match('#^(https?://|mailto:|tel:)#i', $url) || str_starts_with($url, '#') || (str_starts_with($url, '/') && !str_starts_with($url, '//'))) {
        return $url;
    }
    return '';
}

/** Published pages by id (for menus), loaded once. */
function ve_menu_pages(): array
{
    static $pages = null;
    if ($pages === null) {
        $pages = [];
        foreach (q("SELECT id, slug, title FROM pages WHERE status = 'published' ORDER BY sort, id")->fetchAll() as $p) {
            $pages[(int) $p['id']] = $p;
        }
    }
    return $pages;
}

function ve_page_href(array $page): string
{
    return ve_url($page['slug'] === 'home' ? '' : $page['slug']);
}

/**
 * The href of one stored link ({type: page|url|anchor, ...}, the menu link
 * format, also used by the Button item), or '' when it leads nowhere
 * (missing or unpublished page, unsafe URL).
 */
function ve_link_href(array $link): string
{
    $anchor = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($link['anchor'] ?? ''));
    switch ($link['type'] ?? '') {
        case 'page':
            $page = ve_menu_pages()[(int) ($link['page'] ?? 0)] ?? null;
            return $page ? ve_page_href($page) . ($anchor !== '' ? '#' . $anchor : '') : '';
        case 'url':
            return ve_safe_href((string) ($link['url'] ?? ''));
        case 'anchor':
            return $anchor !== '' ? '#' . $anchor : '';
    }
    return '';
}

/**
 * One menu as render-ready links: [label, href, current].
 * Links to missing or unpublished pages, and unsafe URLs, are left out.
 */
function ve_menu(string $name, ?array $current = null): array
{
    $nav = ve_settings()['nav'] ?? null;
    $items = is_array($nav) ? ($nav[$name] ?? []) : null;
    if ($items === null) {
        // No menus saved yet: the top menu lists the published pages.
        $items = $name === 'top'
            ? array_map(fn($p) => ['type' => 'page', 'page' => $p['id']], array_values(array_filter(ve_menu_pages(), fn($p) => $p['slug'] !== '404')))
            : [];
    }

    $links = [];
    foreach ((array) $items as $item) {
        if (!is_array($item)) continue;
        $label = trim((string) ($item['label'] ?? ''));
        $anchor = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($item['anchor'] ?? ''));
        switch ($item['type'] ?? '') {
            case 'page':
                $page = ve_menu_pages()[(int) ($item['page'] ?? 0)] ?? null;
                if (!$page) continue 2;
                $links[] = [
                    'label'   => $label !== '' ? $label : $page['title'],
                    'href'    => ve_page_href($page) . ($anchor !== '' ? '#' . $anchor : ''),
                    'current' => $current && (int) $current['id'] === (int) $page['id'] && $anchor === '',
                ];
                break;
            case 'url':
                $href = ve_safe_href((string) ($item['url'] ?? ''));
                if ($href === '' || $label === '') continue 2;
                $links[] = ['label' => $label, 'href' => $href, 'current' => false];
                break;
            case 'anchor':
                if ($anchor === '' || $label === '') continue 2;
                $links[] = ['label' => $label, 'href' => '#' . $anchor, 'current' => false];
                break;
        }
    }
    return $links;
}

/** Social links: [network, label, href, icon (inline SVG)]. */
function ve_social_links(): array
{
    $nav = ve_settings()['nav'] ?? [];
    $out = [];
    foreach ((array) ($nav['social'] ?? []) as $s) {
        $network = is_array($s) ? (string) ($s['network'] ?? '') : '';
        if (!isset(VE_SOCIAL_NETWORKS[$network])) continue;
        $url = trim((string) ($s['url'] ?? ''));
        if ($network === 'email' && $url !== '' && !str_starts_with(strtolower($url), 'mailto:')) {
            $url = 'mailto:' . $url;
        }
        $href = ve_safe_href($url);
        if ($href === '') continue;
        $icon = @file_get_contents(dirname(__DIR__) . "/icons/social/$network.svg");
        $out[] = ['network' => $network, 'label' => VE_SOCIAL_NETWORKS[$network], 'href' => $href, 'icon' => $icon === false ? '' : trim($icon)];
    }
    return $out;
}

/**
 * The logo as markup: an SVG upload is inlined (so it follows currentColor
 * and blend modes; SVGs are sanitised when uploaded), anything else is an <img>.
 */
function ve_logo_html(?int $mediaId, string $alt = ''): string
{
    $media = ve_media($mediaId);
    if (!$media) return '';
    if ($media['mime'] === 'image/svg+xml') {
        // Uploads sit in dated folders (2026/11/name.svg); only refuse paths that climb out.
        $file = (string) $media['filename'];
        if ($file === '' || str_contains($file, '..') || str_contains($file, "\0")) return '';
        $svg = @file_get_contents(dirname(__DIR__, 2) . '/uploads/' . ltrim($file, '/'));
        if ($svg === false) return '';
        $svg = preg_replace('/^.*?(?=<svg\b)/is', '', $svg); // drop the XML prolog / doctype
        return str_starts_with($svg, '<svg') ? $svg : '';
    }
    return '<img src="' . e(ve_media_url($media)) . '" alt="' . e($alt) . '">';
}

/** Template for a family: the installed variant's own <family>.php, else site/templates/<family>.php. */
function ve_component_template(string $family, ?array $state, array $vars): string
{
    if ($state) {
        $own = dirname(__DIR__) . '/components/' . $state['variant'] . '/' . $family . '.php';
        if (is_file($own)) {
            extract($vars, EXTR_SKIP);
            ob_start();
            include $own;
            return (string) ob_get_clean();
        }
    }
    return ve_template($family, $vars);
}

/** Header settings with defaults filled in. */
function ve_header_settings(): array
{
    $settings = ve_settings();
    $h = is_array($settings['header'] ?? null) ? $settings['header'] : [];
    $site = (string) ($settings['site_name'] ?? ve_config()['site_name'] ?? '');
    return [
        'title'       => trim((string) ($h['title'] ?? '')) !== '' ? trim((string) $h['title']) : $site,
        'show_title'  => !array_key_exists('show_title', $h) || !empty($h['show_title']),
        'tagline'     => trim((string) ($h['tagline'] ?? '')),
        'logo'        => isset($h['logo']) ? (int) $h['logo'] : null,
        'menu_label'  => trim((string) ($h['menu_label'] ?? '')) ?: 'Menu',
        'close_label' => trim((string) ($h['close_label'] ?? '')) ?: 'Close',
    ];
}

function ve_render_header(array $page): string
{
    $state = ve_component_state('header');
    if (!$state || !empty($page['settings']['hide_header'])) return '';
    $h = ve_header_settings();
    $logo = ve_logo_html($h['logo'], $h['show_title'] ? '' : $h['title']);

    $nav = '';
    $navState = ve_component_state('nav');
    $links = $navState ? ve_menu('top', $page) : [];
    if ($links) {
        $buttonState = ve_component_state('menu-button');
        $button = ve_component_template('menu-button', $buttonState, [
            'for'        => 'nav-top',
            'class'      => $buttonState['class'] ?? '',
            'label'      => $h['menu_label'],
            'closeLabel' => $h['close_label'],
            'logo'       => $logo,
        ]);
        $nav = ve_component_template('nav', $navState, [
            'id'        => 'nav-top',
            'class'     => $navState['class'],
            'ariaLabel' => 'Main',
            'button'    => $button,
            'links'     => $links,
        ]);
    }

    return ve_component_template('header', $state, [
        'class'   => $state['class'],
        'home'    => ve_url(''),
        'isHome'  => ($page['slug'] ?? '') === 'home',
        'header'  => $h,
        'logo'    => $logo,
        'nav'     => $nav,
    ]);
}

function ve_render_footer(array $page): string
{
    $state = ve_component_state('footer');
    if (!$state || !empty($page['settings']['hide_footer'])) return '';
    $settings = ve_settings();
    $f = is_array($settings['footer'] ?? null) ? $settings['footer'] : [];
    $site = (string) ($settings['site_name'] ?? ve_config()['site_name'] ?? '');
    $text = array_key_exists('text', $f) ? (string) $f['text'] : '© {year} {site}';
    $text = trim(strtr($text, ['{year}' => date('Y'), '{site}' => $site]));

    return ve_component_template('footer', $state, [
        'class'  => $state['class'],
        'links'  => ve_menu('footer', $page),
        'social' => ve_social_links(),
        'text'   => $text,
    ]);
}
