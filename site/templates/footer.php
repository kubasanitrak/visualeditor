<?php
/**
 * Footer (family default template). Empty slots are left out.
 * @var string $class   variant + option classes
 * @var array  $links   footer menu: [label, href, current]
 * @var array  $social  [network, label, href, icon (inline SVG)]
 * @var string $text    footer text (plain text, {year}/{site} already replaced)
 */
?>
<footer class="footer <?= e($class) ?>" data-ve-component="footer">
    <?php if ($links): ?>
    <nav class="footer__nav" aria-label="Footer">
        <ul class="footer__list">
            <?php foreach ($links as $link): ?>
            <li><a href="<?= e($link['href']) ?>"<?= $link['current'] ? ' aria-current="page"' : '' ?>><?= e($link['label']) ?></a></li>
            <?php endforeach; ?>
        </ul>
    </nav>
    <?php endif; ?>
    <?php if ($social): ?>
    <ul class="footer__social">
        <?php foreach ($social as $s): ?>
        <li><a href="<?= e($s['href']) ?>"><?= $s['icon'] ?><span class="footer__social-label"><?= e($s['label']) ?></span></a></li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <?php if ($text !== ''): ?>
    <div class="footer__text" data-ve-field="footer.text"><?= nl2br(e($text)) ?></div>
    <?php endif; ?>
</footer>
