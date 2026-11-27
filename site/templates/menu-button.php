<?php
/**
 * Menu button (family default template): the <label> for the nav's checkbox.
 * The label text is the checkbox's accessible name; icon variants hide it visually.
 * @var string $for         id of the nav's checkbox
 * @var string $class       variant + option classes (hamburger--x ...)
 * @var string $label       "Menu"
 * @var string $closeLabel  "Close" (shown by the text variant while open)
 * @var string $logo        logo markup, for variants that use it
 */
?>
<label for="<?= e($for) ?>" class="hamburger <?= e($class) ?>" data-ve-component="menu-button" data-close="<?= e($closeLabel) ?>">
    <span class="hamburger__icon" aria-hidden="true"></span>
    <span class="hamburger__label"><?= e($label) ?></span>
</label>
