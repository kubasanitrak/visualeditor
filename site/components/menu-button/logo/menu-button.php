<?php
/**
 * menu-button/logo template. Same variables as the family default
 * (site/templates/menu-button.php):
 * @var string $for         id of the nav's checkbox
 * @var string $class       variant + option classes
 * @var string $label       "Menu"
 * @var string $closeLabel  "Close"
 * @var string $logo        logo markup (inline SVG or <img>), '' when the site has none
 */
?>
<label for="<?= e($for) ?>" class="hamburger <?= e($class) ?>" data-ve-component="menu-button" data-close="<?= e($closeLabel) ?>">
    <?php if ($logo !== ''): ?><span class="hamburger__logo" aria-hidden="true"><?= $logo ?></span><?php endif; ?>
    <span class="hamburger__label"><?= e($label) ?></span>
</label>
