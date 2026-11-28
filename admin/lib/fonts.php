<?php
/**
 * Font uploads (Phase 2c): woff2 files in uploads/fonts/, listed in the
 * settings key 'fonts' (format: site/lib/fonts.php). One file per weight and
 * style; a new file with the same family, weight and style replaces the old one.
 */

const VE_FONT_MAX_BYTES = 5 << 20;

function ve_admin_fonts_put(array $fonts): void
{
    $clean = [];
    foreach ($fonts as $id => $f) {
        $clean[$id] = ['family' => $f['family'], 'fallback' => $f['fallback'], 'files' => array_values($f['files'])];
    }
    ve_admin_setting_put('fonts', $clean);
}

/** Uploaded fonts for the editor, with each file's URL. */
function ve_admin_fonts_out(): array
{
    return array_values(array_map(fn($f) => $f + [
        'urls' => array_map(fn($file) => ve_url('uploads/' . $file['file']), $f['files']),
    ], ve_fonts(ve_admin_setting('fonts') ?? [])));
}

/** Store one woff2 upload: {family, weight, style, fallback} from the form. Returns the font id. */
function ve_admin_font_upload(array $file, array $in): string
{
    $name = (string) ($file['name'] ?? 'The file');
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        ve_admin_fail(match ($file['error'] ?? UPLOAD_ERR_NO_FILE) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => "$name is too large.",
            UPLOAD_ERR_NO_FILE => 'Choose a .woff2 file.',
            default => "$name could not be uploaded (error {$file['error']}).",
        });
    }
    if (!is_uploaded_file($file['tmp_name'])) ve_admin_fail("$name is not a valid upload.");
    if ($file['size'] > VE_FONT_MAX_BYTES) ve_admin_fail("$name is too large (max 5 MB).");
    // woff2 files start with the signature "wOF2" (whatever the extension or MIME type says).
    if (@file_get_contents($file['tmp_name'], false, null, 0, 4) !== 'wOF2') {
        ve_admin_fail("$name is not a woff2 font. Convert TTF or OTF files to woff2 first.");
    }

    $family = ve_font_family_name((string) ($in['family'] ?? ''));
    if ($family === '') ve_admin_fail('Enter the font’s family name, e.g. Inter.');
    $weight = (string) ($in['weight'] ?? '400');
    if (!preg_match('/^[1-9]00( [1-9]00)?$/', $weight)) ve_admin_fail('Pick a weight.');
    $style = ($in['style'] ?? 'normal') === 'italic' ? 'italic' : 'normal';
    $fallback = in_array($in['fallback'] ?? '', VE_FONT_FALLBACKS, true) ? $in['fallback'] : 'sans';

    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $family) ?: $family)), '-') ?: 'font';
    $slug = substr($slug, 0, 40);
    $id = 'f-' . $slug;

    $dir = ve_admin_uploads_dir() . '/fonts';
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) ve_admin_fail('The uploads folder is not writable.', 500);
    $rel = 'fonts/' . $slug . '-' . str_replace(' ', '-', $weight) . '-' . $style . '-' . bin2hex(random_bytes(3)) . '.woff2';
    if (!move_uploaded_file($file['tmp_name'], ve_admin_uploads_dir() . '/' . $rel)) ve_admin_fail("$name could not be saved.", 500);
    @chmod(ve_admin_uploads_dir() . '/' . $rel, 0644);

    $fonts = ve_fonts(ve_admin_setting('fonts') ?? []);
    $font = $fonts[$id] ?? ['id' => $id, 'family' => $family, 'fallback' => $fallback, 'files' => []];
    $font['family'] = $family;
    foreach ($font['files'] as $i => $f) {
        if ($f['weight'] === $weight && $f['style'] === $style) { // replaced by the new file
            @unlink(ve_admin_uploads_dir() . '/' . $f['file']);
            unset($font['files'][$i]);
        }
    }
    $font['files'][] = ['file' => $rel, 'weight' => $weight, 'style' => $style];
    usort($font['files'], fn($a, $b) => [(int) $a['weight'], $a['style']] <=> [(int) $b['weight'], $b['style']]);
    $fonts[$id] = $font;
    ve_admin_fonts_put($fonts);
    return $id;
}

/** Change a font's fallback stack: {id, fallback}. */
function ve_admin_font_update(array $in): void
{
    $fonts = ve_fonts(ve_admin_setting('fonts') ?? []);
    $id = (string) ($in['id'] ?? '');
    if (!isset($fonts[$id])) ve_admin_fail('Unknown font.', 404);
    if (!in_array($in['fallback'] ?? '', VE_FONT_FALLBACKS, true)) ve_admin_fail('Pick a fallback.');
    $fonts[$id]['fallback'] = $in['fallback'];
    ve_admin_fonts_put($fonts);
}

/**
 * Delete one file of a font ({id, file}) or the whole family ({id}). When
 * the family is gone, the font roles and text styles that used it go back
 * to their defaults. Returns the theme when it changed, else null.
 */
function ve_admin_font_delete(array $in): ?array
{
    $fonts = ve_fonts(ve_admin_setting('fonts') ?? []);
    $id = (string) ($in['id'] ?? '');
    if (!isset($fonts[$id])) ve_admin_fail('Unknown font.', 404);

    $file = isset($in['file']) ? (string) $in['file'] : null;
    foreach ($fonts[$id]['files'] as $i => $f) {
        if ($file === null || $f['file'] === $file) {
            @unlink(ve_admin_uploads_dir() . '/' . $f['file']);
            unset($fonts[$id]['files'][$i]);
        }
    }
    if ($file !== null && $fonts[$id]['files']) {
        ve_admin_fonts_put($fonts);
        return null;
    }

    unset($fonts[$id]);
    ve_admin_fonts_put($fonts);

    $theme = ve_admin_theme();
    $changed = false;
    foreach ($theme['fonts'] as $role => $font) {
        if ($font === $id) { unset($theme['fonts'][$role]); $changed = true; }
    }
    foreach ($theme['type'] as $style => $props) {
        if (($props['family'] ?? null) === $id) {
            unset($theme['type'][$style]['family']);
            if (!$theme['type'][$style]) unset($theme['type'][$style]);
            $changed = true;
        }
    }
    if (!$changed) return null;
    ve_admin_setting_put('theme', $theme);
    return $theme;
}
