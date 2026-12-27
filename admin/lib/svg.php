<?php
/**
 * SVG uploads (logos): every SVG is rewritten through an allowlist before it
 * is stored, because the site inlines it into the page.
 *
 * Kept: shapes, groups, gradients, clip paths, masks, text, <use> of local ids.
 * Removed: scripts, <foreignObject>, <style>, <image>, <a>, any element not in
 * the list (with its content), event handlers (on*), references that leave the
 * file (href / url() not starting with #), DOCTYPE and entities.
 * <style> goes too: its rules would leak into the whole page once inlined.
 * Export logos with presentation attributes (Figma's default; in Illustrator
 * choose "Presentation Attributes").
 */

const VE_SVG_ELEMENTS = [
    'svg', 'g', 'defs', 'symbol', 'use', 'title', 'desc',
    'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
    'text', 'tspan', 'textpath',
    'lineargradient', 'radialgradient', 'stop', 'clippath', 'mask', 'pattern',
];

/** Does this upload look like an SVG file? (finfo reports SVG in several ways.) */
function ve_admin_is_svg(string $path, string $name, string $mime): bool
{
    if ($mime === 'image/svg+xml') return true;
    if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'svg') return false;
    if (!in_array($mime, ['text/xml', 'application/xml', 'text/plain', 'text/html', 'image/svg'], true)) return false;
    $head = (string) @file_get_contents($path, false, null, 0, 2048);
    return (bool) preg_match('/<svg\b/i', $head);
}

/**
 * Sanitise an SVG file in place. Returns [width, height] from its size or
 * viewBox (null when unknown). Throws via ve_admin_fail() when it is not a usable SVG.
 */
function ve_admin_sanitize_svg(string $path, string $name): array
{
    $xml = (string) file_get_contents($path);
    // A plain DOCTYPE (older Illustrator exports) is dropped; entities or an internal subset are refused.
    if (preg_match('/<!ENTITY|<!DOCTYPE[^>]*\[/i', $xml)) {
        ve_admin_fail("$name: SVG files with entities are not accepted. Export it again without them.");
    }
    $xml = preg_replace('/<!DOCTYPE[^>]*>/i', '', $xml);

    $doc = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $root = $ok ? $doc->documentElement : null;
    if (!$root || strtolower($root->localName) !== 'svg') {
        ve_admin_fail("$name is not a valid SVG file.");
    }

    ve_admin_svg_clean($root);

    $root->setAttribute('xmlns', 'http://www.w3.org/2000/svg');
    $out = $doc->saveXML($root);
    if ($out === false || file_put_contents($path, $out . "\n") === false) {
        ve_admin_fail("$name could not be saved.", 500);
    }

    $num = fn($v) => preg_match('/^\s*([\d.]+)\s*(px)?\s*$/', (string) $v, $m) ? (int) round((float) $m[1]) : null;
    $w = $num($root->getAttribute('width'));
    $h = $num($root->getAttribute('height'));
    if ((!$w || !$h) && preg_match('/^\s*[-\d.]+[\s,]+[-\d.]+[\s,]+([\d.]+)[\s,]+([\d.]+)\s*$/', $root->getAttribute('viewBox'), $m)) {
        $w = (int) round((float) $m[1]);
        $h = (int) round((float) $m[2]);
    }
    return [$w ?: null, $h ?: null];
}

function ve_admin_svg_clean(DOMElement $el): void
{
    // Attributes first.
    foreach (iterator_to_array($el->attributes) as $attr) {
        $name = strtolower($attr->nodeName);
        $local = strtolower($attr->localName ?? $name);
        $value = (string) $attr->value;
        $drop = str_starts_with($local, 'on')
            || preg_match('/(javascript|vbscript|data)\s*:/i', $value)
            || preg_match('/url\s*\(\s*[\'"]?\s*(?!#)/i', $value)
            || ($local === 'style' && str_contains($value, '\\')) // CSS escapes could hide a url()
            || preg_match('/expression\s*\(|@import|behavior\s*:/i', $value)
            || ($local === 'href' && !str_starts_with(trim($value), '#'));
        if ($drop) {
            $el->removeAttributeNode($attr);
        }
    }

    foreach (iterator_to_array($el->childNodes) as $child) {
        if ($child instanceof DOMElement) {
            if (!in_array(strtolower($child->localName), VE_SVG_ELEMENTS, true)) {
                $el->removeChild($child);
                continue;
            }
            ve_admin_svg_clean($child);
        } elseif ($child instanceof DOMProcessingInstruction || $child instanceof DOMComment || $child instanceof DOMCdataSection) {
            $el->removeChild($child);
        }
    }
}
