<?php
/**
 * Self-hosted fonts (Phase 2c): woff2 files the owner uploads in
 * Site > Typography. No external font services.
 *
 * Settings key 'fonts':
 *   {"f-inter": {"family": "Inter", "fallback": "sans",
 *                "files": [{"file": "fonts/inter-400-normal-3fa2c1.woff2", "weight": "400", "style": "normal"},
 *                          {"file": "fonts/inter-100-900-italic-9b1e04.woff2", "weight": "100 900", "style": "italic"}]}}
 *   id       'f-' + the family name as a slug; the font pickers store this id
 *   fallback the system stack used while loading and for missing glyphs: sans | serif | mono
 *   weight   one weight (400) or a range for a variable font (100 900)
 *
 * Rendered as @font-face rules plus one custom property per family,
 * --font-<id>: "Family", var(--font-<fallback>), so a text style or font
 * role points at it exactly like at a system stack (ve_type_value('family')).
 */

const VE_FONT_FALLBACKS = ['sans', 'serif', 'mono'];

/** Uploaded fonts, cleaned: only well-formed entries and files that exist. */
function ve_fonts(?array $stored = null): array
{
    $stored ??= ve_settings()['fonts'] ?? [];
    $out = [];
    foreach ((array) $stored as $id => $f) {
        if (!is_string($id) || !preg_match('/^f-[a-z0-9-]+$/', $id) || !is_array($f)) continue;
        $family = ve_font_family_name((string) ($f['family'] ?? ''));
        if ($family === '') continue;
        $files = [];
        foreach ((array) ($f['files'] ?? []) as $file) {
            if (!is_array($file)) continue;
            $path = (string) ($file['file'] ?? '');
            $weight = (string) ($file['weight'] ?? '400');
            $style = ($file['style'] ?? '') === 'italic' ? 'italic' : 'normal';
            if (!preg_match('#^fonts/[a-z0-9-]+\.woff2$#', $path) || !preg_match('/^[1-9]00( [1-9]00)?$/', $weight)) continue;
            $files[] = ['file' => $path, 'weight' => $weight, 'style' => $style];
        }
        $out[$id] = [
            'id'       => $id,
            'family'   => $family,
            'fallback' => in_array($f['fallback'] ?? '', VE_FONT_FALLBACKS, true) ? $f['fallback'] : 'sans',
            'files'    => $files,
        ];
    }
    return $out;
}

/** A family name safe to put in quotes in CSS: letters, digits, spaces, - and _. */
function ve_font_family_name(string $name): string
{
    return trim(substr(preg_replace('/\s+/', ' ', preg_replace('/[^\p{L}\p{N} _-]/u', '', $name)), 0, 60));
}

/** @font-face rules and the --font-<id> properties for every uploaded font. */
function ve_fonts_css(?array $stored = null): string
{
    $faces = [];
    $vars = [];
    foreach (ve_fonts($stored) as $id => $f) {
        $name = '"' . $f['family'] . '"';
        foreach ($f['files'] as $file) {
            $faces[] = '@font-face{font-family:' . $name
                . ';src:url(' . ve_url('uploads/' . $file['file']) . ') format("woff2")'
                . ';font-weight:' . $file['weight'] . ';font-style:' . $file['style'] . ';font-display:swap}';
        }
        $vars[] = '--font-' . $id . ':' . $name . ',var(--font-' . $f['fallback'] . ')';
    }
    return implode('', $faces) . ($vars ? ':root{' . implode(';', $vars) . '}' : '');
}
