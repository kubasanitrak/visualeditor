<?php
/**
 * Menu item (Phase 3, for headers and footers built from blocks).
 * content: {menu: top | footer | social}  (the links themselves: Site > Navigation)
 * The top menu uses the installed nav variant and its menu button, so it folds
 * on small screens like the template header's; without a nav variant, and for
 * the footer menu and social links, it is a plain list. No links: an empty
 * wrapper (the editor shows a hint in it).
 */
$which = in_array($content['menu'] ?? '', ['top', 'footer', 'social'], true) ? $content['menu'] : 'top';
$current = ve_current_page();
$out = '';
if ($which === 'social') {
    $social = ve_social_links();
    if ($social) {
        $out = '<ul class="ve-menu__list ve-menu__social">';
        foreach ($social as $s) {
            $out .= '<li><a href="' . e($s['href']) . '">' . $s['icon'] . '<span class="ve-menu__label">' . e($s['label']) . '</span></a></li>';
        }
        $out .= '</ul>';
    }
} else {
    $out = $which === 'top' ? ve_render_top_nav($current, 'nav-' . (int) $item['id']) : '';
    $links = $out === '' ? ve_menu($which, $current) : [];
    if ($links) {
        $out = '<nav aria-label="' . ($which === 'top' ? 'Main' : 'Footer') . '"><ul class="ve-menu__list">';
        foreach ($links as $link) {
            $out .= '<li><a href="' . e($link['href']) . '"' . ($link['current'] ? ' aria-current="page"' : '') . '>' . e($link['label']) . '</a></li>';
        }
        $out .= '</ul></nav>';
    }
}
?>
<div <?= $attrs ?> data-ve-menu="<?= e($which) ?>"><?= $out ?></div>
