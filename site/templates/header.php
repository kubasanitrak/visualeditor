<?php
/**
 * Header (family default template). Variables:
 * @var string $class   variant + option classes (header--sticky header--split ...)
 * @var string $home    URL of the home page
 * @var bool   $isHome  the current page is the home page
 * @var array  $header  title, show_title, tagline, logo (media id), menu_label, close_label
 * @var string $logo    logo markup (inline SVG or <img>), '' when there is none
 * @var string $nav     rendered navigation, '' when the top menu is empty
 */
$showTitle = $header['show_title'] && $header['title'] !== '';
?>
<header class="header <?= e($class) ?>" data-ve-component="header">
    <a class="header__brand" href="<?= e($home) ?>"<?= $isHome ? ' aria-current="page"' : '' ?><?= !$showTitle ? ' aria-label="' . e($header['title']) . '"' : '' ?>>
        <?php if ($logo !== ''): ?><span class="header__logo" aria-hidden="true"><?= $logo ?></span><?php endif; ?>
        <?php if ($showTitle): ?><span class="header__title" data-ve-field="header.title"><?= e($header['title']) ?></span><?php endif; ?>
        <?php if ($header['tagline'] !== ''): ?><span class="header__tagline" data-ve-field="header.tagline"><?= e($header['tagline']) ?></span><?php endif; ?>
    </a>
    <?= $nav ?>
</header>
