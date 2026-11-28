<?php
/**
 * Button item: a link styled as a button (Phase 2c).
 * content: {label, link: {type: page|url|anchor, ...} (menu link format), new_tab?: bool}
 * The item's classes (button style, size, alignment, width...) sit on the wrapper;
 * the look comes from the button tokens (--button-*, Site > Style > Buttons).
 * A link that leads nowhere (missing page, no address yet) renders without href.
 */
$label = trim((string) ($content['label'] ?? '')) ?: 'Button';
$href = ve_link_href(is_array($content['link'] ?? null) ? $content['link'] : []);
$newTab = !empty($content['new_tab']) && $href !== '' && !str_starts_with($href, '#');
?>
<div <?= $attrs ?>><a class="button"<?= $href !== '' ? ' href="' . e($href) . '"' : '' ?><?= $newTab ? ' target="_blank" rel="noopener"' : '' ?>><span class="button__label"><?= e($label) ?></span></a></div>
