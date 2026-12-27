<?php
/**
 * Editor JSON API. Every call needs a logged-in owner; every POST needs the
 * CSRF token in the X-VE-CSRF header.
 *
 *   GET  ?action=components            component presets
 *   GET  ?action=media.list            media tray
 *   POST ?action=media.upload          multipart files[]
 *   POST ?action=media.delete          {id}
 *   POST ?action=item.update           {id, content: {...}}   -> {html}
 *   POST ?action=item.add              {page_id, ref_id, component} -> {id, html, parent_id, after_id}
 *   POST ?action=item.duplicate        {id}                   -> {id, html, parent_id, after_id}
 *   POST ?action=item.delete           {id}
 *   POST ?action=item.move             {id, parent_id, index}
 *   (item.update|add|duplicate|delete|move|style also return synced: [{id, html}] when the change
 *    was inside a copy of a reusable component: the other copies on the same page, re-rendered)
 *   GET  ?action=component.list       reusable components [{id, name, type, uses}]
 *   POST ?action=component.save        {id (item), name} -> {component, html}   the item becomes its first copy
 *   POST ?action=component.place       {page_id, ref_id, component_id} -> {id, html, parent_id, after_id}
 *   POST ?action=component.rename      {id, name}
 *   POST ?action=component.delete      {id}     copies stay as plain items
 *   POST ?action=item.unlink           {id}     -> {html}
 *   GET  ?action=page.get&id=          page meta
 *   POST ?action=page.update           {id, title?, slug?, meta_description?, og_image_id?}
 *   GET  ?action=item.get&id=          item data for the style panel
 *   POST ?action=item.style            {id, classes?, settings?: {bg?, color?}} -> {html, item}
 *   POST ?action=page.style            {id, classes?, bg?, color?} -> {body: {class, style}}
 *   GET  ?action=style.config          manifest groups, palette, options + current theme + installed components
 *   POST ?action=fonts.upload          multipart file + family, weight, style, fallback -> {id, fonts, fonts_css}
 *   POST ?action=fonts.update          {id, fallback} -> {fonts, fonts_css}
 *   POST ?action=fonts.delete          {id, file?} -> {fonts, fonts_css, css?, theme?}
 *   POST ?action=theme.update          {mode?, colors?: {token: {light?, dark?}}, options?: {var: value},
 *                                       fonts?: {body|display: id|null}, type?: {style: {prop: value|null}|null}} -> {css, mode}
 *   POST ?action=components.update     {family, variant?, classes?, tokens?: {var: value|null}, page?} -> {state, css, chrome}
 *   GET  ?action=chrome.get            menus, social links, header and footer content + pages to link to
 *   POST ?action=chrome.update         {nav?: {top?, footer?, social?}, header?: {...}, footer?: {text?}, page?} -> {data, chrome}
 *   GET  ?action=page.list             all pages
 *   POST ?action=page.create           {title}  -> page (slug made from the title)
 *   POST ?action=page.delete           {id}     (not home / 404)
 */

require dirname(__DIR__) . '/site/lib/render.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/items.php';
require __DIR__ . '/lib/reusable.php';
require __DIR__ . '/lib/media.php';
require __DIR__ . '/lib/styles.php';
require __DIR__ . '/lib/chrome.php';
require __DIR__ . '/lib/fonts.php';
require __DIR__ . '/lib/backup.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function ve_api_out(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];
$action = (string) ($_GET['action'] ?? '');

if (!ve_admin_user()) {
    ve_api_out(['error' => 'You are logged out. Reload the page and log in again.'], 401);
}
if ($method === 'POST' && !ve_admin_csrf_ok($_SERVER['HTTP_X_VE_CSRF'] ?? null)) {
    ve_api_out(['error' => 'Security token expired. Reload the page.'], 403);
}
session_write_close();

$in = [];
if ($method === 'POST' && str_starts_with((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
    $in = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($in)) {
        ve_api_out(['error' => 'Invalid request.'], 400);
    }
}
$id = (int) ($in['id'] ?? $_GET['id'] ?? 0);

// Every POST changes something: before the first one of the day, save the database as it is.
if ($method === 'POST') {
    ve_backup_daily();
}

// The page the editor shows (util.js sends it): re-rendered menu items mark its link as current.
if ($shownId = (int) ($_SERVER['HTTP_X_VE_PAGE'] ?? 0)) {
    $shown = q('SELECT * FROM pages WHERE id = ?', [$shownId])->fetch();
    if ($shown) ve_current_page(['settings' => ve_json($shown['settings'])] + $shown);
}

/**
 * After a change at these items: sync the reusable component copies they belong to,
 * and return the other copies on page $pageId (and in a header/footer built from blocks) re-rendered (['synced' => [{id, html}]]).
 */
function ve_api_sync(int $pageId, ?int ...$itemIds): array
{
    // Copies on $pageId and in the header and footer built from blocks (kept on their own pages, shown
    // on every page). The editor skips any it does not show.
    $shown = array_filter([$pageId, (int) ($_SERVER['HTTP_X_VE_PAGE'] ?? 0), ve_region_page('header'), ve_region_page('footer')]);
    $copies = array_filter(ve_admin_component_sync(...$itemIds), fn($c) => in_array($c['page_id'], $shown, true));
    return $copies ? ['synced' => array_values(array_map(fn($c) => ['id' => $c['id'], 'html' => ve_admin_render($c['id'])], $copies))] : [];
}

/** Output for a newly inserted item: where the editor should put it in the DOM. */
function ve_api_placed(int $newId): array
{
    $item = ve_admin_item($newId);
    return [
        'id'        => $newId,
        'html'      => ve_admin_render($newId),
        'parent_id' => $item['parent_id'] ? (int) $item['parent_id'] : null,
        'after_id'  => ve_admin_prev_sibling($newId),
    ];
}

/** Item data for the style panel. */
function ve_api_item(int $id): array
{
    $item = ve_admin_item($id);
    $media = null;
    if (!empty($item['content']['media_id'])) {
        $m = q('SELECT * FROM media WHERE id = ?', [(int) $item['content']['media_id']])->fetch();
        $media = $m ? ve_admin_media_out($m) : null;
    }
    return [
        'id'       => (int) $item['id'],
        'type'     => $item['type'],
        'classes'  => $item['classes'],
        'settings' => (object) $item['settings'],
        'content'  => (object) $item['content'],
        'media'    => $media,
    ];
}

function ve_api_page(int $id): array
{
    $page = q('SELECT id, slug, title, meta_description, og_image_id, status FROM pages WHERE id = ?', [$id])->fetch();
    if (!$page) {
        ve_admin_fail('Page not found.', 404);
    }
    $og = $page['og_image_id'] ? q('SELECT * FROM media WHERE id = ?', [(int) $page['og_image_id']])->fetch() : null;
    return [
        'id'               => (int) $page['id'],
        'slug'             => $page['slug'],
        'title'            => $page['title'],
        'meta_description' => $page['meta_description'],
        'slug_locked'      => in_array($page['slug'], ['home', '404'], true),
        'url'              => ve_url($page['slug'] === 'home' ? '' : $page['slug']),
        'og'               => $og ? ve_admin_media_out($og) : null,
        'settings'         => (object) ve_json(q('SELECT settings FROM pages WHERE id = ?', [$id])->fetchColumn() ?: null),
    ];
}

function ve_api_page_update(int $id, array $in): array
{
    $page = ve_api_page($id);
    $set = [];

    if (array_key_exists('title', $in)) {
        $title = mb_substr(trim(strip_tags((string) $in['title'])), 0, 255);
        if ($title === '') ve_admin_fail('The title cannot be empty.');
        $set['title'] = $title;
    }
    if (array_key_exists('meta_description', $in)) {
        $set['meta_description'] = mb_substr(trim(strip_tags((string) $in['meta_description'])), 0, 500);
    }
    if (array_key_exists('slug', $in)) {
        $slug = strtolower(trim((string) $in['slug'], " /\t\n"));
        if ($slug !== $page['slug']) {
            if ($page['slug_locked']) ve_admin_fail('The address of this page cannot change.');
            ve_api_check_slug($slug, $id);
            $set['slug'] = $slug;
        }
    }
    if (array_key_exists('og_image_id', $in)) {
        $og = $in['og_image_id'] ? (int) $in['og_image_id'] : null;
        if ($og && q('SELECT kind FROM media WHERE id = ?', [$og])->fetchColumn() !== 'image') {
            ve_admin_fail('The share image must be an image.');
        }
        $set['og_image_id'] = $og;
    }

    if ($set) {
        $cols = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($set)));
        q("UPDATE pages SET $cols WHERE id = ?", [...array_values($set), $id]);
        if (isset($set['slug'])) {
            // The old address keeps working; the new one belongs to this page now.
            q('DELETE FROM redirects WHERE old_slug = ?', [$set['slug']]);
            q('REPLACE INTO redirects (old_slug, page_id) VALUES (?, ?)', [$page['slug'], $id]);
        }
    }
    return ve_api_page($id);
}

const VE_API_RESERVED = ['admin', 'site', 'uploads', 'config', 'docs', 'home', '404', 'index.php'];

function ve_api_check_slug(string $slug, int $exceptId = 0): void
{
    if (!preg_match('/^[a-z0-9][a-z0-9\/-]*$/', $slug) || str_contains($slug, '//') || str_ends_with($slug, '/') || strlen($slug) > 191) {
        ve_admin_fail('Use lowercase letters, numbers and dashes, e.g. my-project.');
    }
    if (in_array(explode('/', $slug)[0], VE_API_RESERVED, true)) {
        ve_admin_fail("“{$slug}” is reserved. Choose another address.");
    }
    if (q('SELECT id FROM pages WHERE slug = ? AND id <> ?', [$slug, $exceptId])->fetchColumn()) {
        ve_admin_fail('Another page already uses this address.');
    }
}

/** "Moje Práce!" -> "moje-prace" */
function ve_api_slugify(string $text): string
{
    if (class_exists('Transliterator') && ($t = Transliterator::create('Any-Latin; Latin-ASCII'))) {
        $text = (string) $t->transliterate($text);
    } elseif (function_exists('iconv')) {
        $text = (string) @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
    }
    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($text)), '-');
    return substr($slug, 0, 80) ?: 'page';
}

function ve_api_page_list(): array
{
    return array_map(fn($p) => [
        'id'     => (int) $p['id'],
        'title'  => $p['title'],
        'slug'   => $p['slug'],
        'url'    => ve_url($p['slug'] === 'home' ? '' : $p['slug']),
        'locked' => in_array($p['slug'], ['home', '404'], true),
    ], q("SELECT id, title, slug FROM pages WHERE slug NOT LIKE '\\_%' ORDER BY slug = 'home' DESC, slug = '404', sort, title")->fetchAll());
}

/** New page with an empty section and the title as its heading. */
function ve_api_page_create(array $in): array
{
    $title = mb_substr(trim(strip_tags((string) ($in['title'] ?? ''))), 0, 255);
    if ($title === '') ve_admin_fail('Give the page a title.');

    $base = ve_api_slugify($title);
    if (in_array($base, VE_API_RESERVED, true)) $base .= '-page';
    $slug = $base;
    for ($n = 2; q('SELECT id FROM pages WHERE slug = ?', [$slug])->fetchColumn(); $n++) {
        $slug = $base . '-' . $n;
    }
    ve_api_check_slug($slug);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $sort = (int) q('SELECT COALESCE(MAX(sort), 0) + 10 FROM pages')->fetchColumn();
        q('INSERT INTO pages (slug, title, settings, sort) VALUES (?, ?, ?, ?)', [$slug, $title, '{}', $sort]);
        $id = (int) $pdo->lastInsertId();
        q('DELETE FROM redirects WHERE old_slug = ?', [$slug]);
        ve_admin_insert_tree($id, null, 10, [
            'type' => 'section',
            'children' => [['type' => 'heading', 'content' => ['text' => $title, 'level' => 1], 'classes' => 'type-h1']],
        ]);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    return ve_api_page($id);
}

function ve_api_page_delete(int $id): void
{
    $page = ve_api_page($id);
    if ($page['slug_locked']) ve_admin_fail('This page cannot be deleted.');
    q('DELETE FROM pages WHERE id = ?', [$id]); // items and redirects go with it
}

try {
    $route = $method . ' ' . $action;
    switch ($route) {
        case 'GET components':
            ve_api_out(['components' => array_map(
                fn($c) => ['id' => $c['id'], 'label' => $c['label'] ?? $c['id'], 'type' => $c['tree']['type']],
                ve_admin_components()
            )]);

        case 'GET media.list':
            ve_api_out(['media' => ve_admin_media_list(), 'max_mb' => ve_admin_max_upload() >> 20]);

        case 'POST media.upload':
            $files = ve_admin_files('files');
            if (!$files) {
                ve_admin_fail(empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0
                    ? sprintf('The upload is too large (max %d MB in total).', ve_admin_max_upload() >> 20)
                    : 'No files were sent.');
            }
            $media = $errors = [];
            foreach ($files as $file) {
                try {
                    $media[] = ve_admin_store_upload($file);
                } catch (VeAdminError $ex) {
                    $errors[] = $ex->getMessage();
                }
            }
            ve_api_out(['media' => $media, 'errors' => $errors], $media ? 200 : 400);

        case 'POST media.delete':
            ve_admin_media_delete($id);
            ve_api_out(['ok' => true]);

        case 'POST item.update':
            ve_admin_update_content($id, is_array($in['content'] ?? null) ? $in['content'] : []);
            ve_api_out(['html' => ve_admin_render($id)] + ve_api_sync((int) ve_admin_item($id)['page_id'], $id));

        case 'POST item.add':
            $refId = !empty($in['ref_id']) ? (int) $in['ref_id'] : null;
            $pageId = ve_admin_target_page((int) ($in['page_id'] ?? 0), $refId);
            $newId = ve_admin_add_component($pageId, $refId, (string) ($in['component'] ?? ''),
                !empty($in['media_id']) ? (int) $in['media_id'] : null);
            ve_api_out(ve_api_placed($newId) + ve_api_sync($pageId, $newId));

        case 'POST item.duplicate':
            $newId = ve_admin_duplicate($id);
            $new = ve_admin_item($newId);
            // A duplicated copy is a new linked copy, not a change to the component: sync only what holds it.
            ve_api_out(ve_api_placed($newId) + ve_api_sync((int) $new['page_id'], $new['component_id'] ? ($new['parent_id'] ? (int) $new['parent_id'] : null) : $newId));

        case 'POST item.move':
            $old = ve_admin_item($id);
            ve_admin_move($id, !empty($in['parent_id']) ? (int) $in['parent_id'] : null, (int) ($in['index'] ?? 0));
            ve_api_out(['ok' => true] + ve_api_sync((int) $old['page_id'], $old['parent_id'] ? (int) $old['parent_id'] : null, $old['component_id'] ? null : $id));

        case 'POST item.delete':
            $old = ve_admin_item($id);
            ve_admin_delete($id);
            ve_api_out(['ok' => true] + ve_api_sync((int) $old['page_id'], $old['component_id'] || !$old['parent_id'] ? null : (int) $old['parent_id']));

        case 'GET component.list':
            ve_api_out(['components' => ve_admin_component_list()]);

        case 'POST component.save':
            $component = ve_admin_component_save($id, (string) ($in['name'] ?? ''));
            ve_api_out(['component' => $component, 'html' => ve_admin_render($id)]);

        case 'POST component.place':
            $refId = !empty($in['ref_id']) ? (int) $in['ref_id'] : null;
            $newId = ve_admin_component_place(ve_admin_target_page((int) ($in['page_id'] ?? 0), $refId), $refId, (int) ($in['component_id'] ?? 0));
            ve_api_out(ve_api_placed($newId));

        case 'POST component.rename':
            ve_admin_component_rename($id, (string) ($in['name'] ?? ''));
            ve_api_out(['components' => ve_admin_component_list()]);

        case 'POST component.delete':
            ve_admin_component_delete($id);
            ve_api_out(['components' => ve_admin_component_list()]);

        case 'POST item.unlink':
            ve_admin_unlink($id);
            ve_api_out(['html' => ve_admin_render($id)]);

        case 'GET page.get':
            ve_api_out(['page' => ve_api_page($id)]);

        case 'POST page.update':
            ve_api_out(['page' => ve_api_page_update($id, $in)]);

        case 'GET item.get':
            ve_api_out(['item' => ve_api_item($id)]);

        case 'POST item.style':
            ve_admin_style_item($id, $in);
            ve_api_out(['html' => ve_admin_render($id), 'item' => ve_api_item($id)] + ve_api_sync((int) ve_admin_item($id)['page_id'], $id));

        case 'POST page.style':
            ve_admin_style_page($id, $in);
            $page = q('SELECT * FROM pages WHERE id = ?', [$id])->fetch();
            $page['settings'] = ve_json($page['settings']);
            ve_api_out(['body' => ve_page_body($page), 'page' => ve_api_page($id), 'chrome' => ve_admin_chrome_html($id)]);

        case 'GET style.config':
            $m = ve_admin_manifest();
            ve_api_out([
                'groups'  => $m['groups'],
                'palette' => $m['theme']['palette'],
                'options' => $m['theme']['options'],
                'type'    => $m['theme']['type'],
                'uploaded_fonts' => ve_admin_fonts_out(),
                'theme'   => ve_admin_theme_values(ve_admin_theme()),
                'components' => ve_admin_components_config(),
            ]);

        case 'POST components.update':
            ve_api_out(ve_admin_update_component($in) + ['chrome' => ve_admin_chrome_html((int) ($in['page'] ?? 0))]);

        case 'GET chrome.get':
            ve_api_out(['data' => ve_admin_chrome_data()]);

        case 'POST chrome.update':
            ve_admin_chrome_update($in);
            ve_api_out(['data' => ve_admin_chrome_data(), 'chrome' => ve_admin_chrome_html((int) ($in['page'] ?? 0))]);

        case 'POST fonts.upload':
            $fontFiles = ve_admin_files('file');
            if (!$fontFiles && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0 && empty($_POST)) {
                ve_admin_fail(sprintf('The upload is too large (max %d MB).', ve_admin_max_upload() >> 20));
            }
            $fontId = ve_admin_font_upload($fontFiles[0] ?? [], $_POST);
            ve_api_out(['id' => $fontId, 'fonts' => ve_admin_fonts_out(), 'fonts_css' => ve_fonts_css(ve_admin_setting('fonts') ?? [])]);

        case 'POST fonts.update':
            ve_admin_font_update($in);
            ve_api_out(['fonts' => ve_admin_fonts_out(), 'fonts_css' => ve_fonts_css(ve_admin_setting('fonts') ?? [])]);

        case 'POST fonts.delete':
            $theme = ve_admin_font_delete($in);
            ve_api_out(['fonts' => ve_admin_fonts_out(), 'fonts_css' => ve_fonts_css(ve_admin_setting('fonts') ?? [])]
                + ($theme ? ['css' => ve_theme_css($theme), 'theme' => ve_admin_theme_values($theme)] : []));

        case 'POST theme.update':
            $theme = ve_admin_update_theme($in);
            ve_api_out(['css' => ve_theme_css($theme), 'mode' => $theme['mode'], 'theme' => ve_admin_theme_values($theme)]);

        case 'GET page.list':
            ve_api_out(['pages' => ve_api_page_list()]);

        case 'POST page.create':
            $created = ve_api_page_create($in);
            ve_admin_nav_new_page((int) $created['id'], !array_key_exists('in_menu', $in) || !empty($in['in_menu']));
            ve_api_out(['page' => $created]);

        case 'POST page.delete':
            ve_api_page_delete($id);
            ve_api_out(['ok' => true, 'home' => ve_url('')]);

        default:
            ve_api_out(['error' => 'Unknown action.'], 404);
    }
} catch (VeAdminError $ex) {
    ve_api_out(['error' => $ex->getMessage()], $ex->getCode() ?: 400);
} catch (Throwable $ex) {
    error_log('[visualeditor] ' . $ex);
    ve_api_out(['error' => !empty(ve_config()['debug']) ? $ex->getMessage() : 'Something went wrong. Please try again.'], 500);
}
