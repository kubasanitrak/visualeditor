<?php
/**
 * Logo & site name item (Phase 3, for headers and footers built from blocks):
 * the logo, site title and tagline from the header settings (Site > Header &
 * footer), linking to the home page. Edited there, or the title and tagline
 * in place.
 */
$h = ve_header_settings();
$current = ve_current_page();
$showTitle = $h['show_title'] && $h['title'] !== '';
$logo = ve_logo_html($h['logo'], $showTitle ? '' : $h['title']);
$isHome = $current && ($current['slug'] ?? '') === 'home';
?>
<div <?= $attrs ?>><a class="ve-brand__link" href="<?= e(ve_url('')) ?>"<?= $isHome ? ' aria-current="page"' : '' ?><?= !$showTitle ? ' aria-label="' . e($h['title']) . '"' : '' ?>>
    <?php if ($logo !== ''): ?><span class="ve-brand__logo" aria-hidden="true"><?= $logo ?></span><?php endif; ?>
    <?php if ($showTitle || $h['tagline'] !== ''): ?><span class="ve-brand__text">
        <?php if ($showTitle): ?><span class="ve-brand__title" data-ve-field="header.title"><?= e($h['title']) ?></span><?php endif; ?>
        <?php if ($h['tagline'] !== ''): ?><span class="ve-brand__tagline" data-ve-field="header.tagline"><?= e($h['tagline']) ?></span><?php endif; ?>
    </span><?php endif; ?>
</a></div>
