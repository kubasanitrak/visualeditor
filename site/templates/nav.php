<?php
/**
 * Navigation (family default template). Checkbox hack: opens and closes
 * without JS; site/components/nav/base.js adds Escape and close-on-click.
 * @var string $id         unique id of this menu (nav-top), used for the checkbox and the panel
 * @var string $class      variant + option classes (nav--inline nav--collapse-tablet ...)
 * @var string $ariaLabel  name of the navigation landmark
 * @var string $button     rendered menu button (a <label> for the checkbox)
 * @var array  $links      [label, href, current]
 */
?>
<nav class="nav <?= e($class) ?>" data-ve-component="nav" aria-label="<?= e($ariaLabel) ?>">
    <input type="checkbox" id="<?= e($id) ?>" class="nav-switch" aria-controls="<?= e($id) ?>-menu">
    <?= $button ?>
    <div class="menu" id="<?= e($id) ?>-menu" style="--menu-items:<?= count($links) ?>">
        <ul class="nav-list">
            <?php foreach ($links as $i => $link): ?>
            <li style="--i:<?= (int) $i ?>"><a href="<?= e($link['href']) ?>"<?= $link['current'] ? ' aria-current="page"' : '' ?>><?= e($link['label']) ?></a></li>
            <?php endforeach; ?>
        </ul>
    </div>
</nav>
