<?php
/**
 * Item tree operations for the editor API: placement rules, insert, duplicate,
 * delete, content updates and HTML sanitising.
 */

/** Which item types each parent accepts. 'root' = top level of a page. */
const VE_ADMIN_ACCEPTS = [
    'root'    => ['section'],
    'section' => ['row', 'heading', 'text', 'button', 'image', 'video', 'menu', 'brand'],
    'row'     => ['col'],
    'col'     => ['heading', 'text', 'button', 'image', 'video', 'menu', 'brand'],
];

class VeAdminError extends RuntimeException {}

function ve_admin_fail(string $message, int $status = 400): never
{
    throw new VeAdminError($message, $status);
}

function ve_admin_accepts(string $parentType, string $type): bool
{
    return in_array($type, VE_ADMIN_ACCEPTS[$parentType] ?? [], true);
}

function ve_admin_type_label(string $type): string
{
    return ['col' => 'column'][$type] ?? $type;
}

function ve_admin_encode(array $data): string
{
    return json_encode($data ?: new stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/* ---------- reading ---------- */

function ve_admin_item(int $id): array
{
    $row = q('SELECT * FROM items WHERE id = ?', [$id])->fetch();
    if (!$row) {
        ve_admin_fail('Item not found.', 404);
    }
    $row['content']  = ve_json($row['content']);
    $row['settings'] = ve_json($row['settings']);
    return $row;
}

/** Find an item (with its children) in a page tree from ve_get_items(). */
function ve_admin_find(array $tree, int $id): ?array
{
    foreach ($tree as $node) {
        if ((int) $node['id'] === $id) {
            return $node;
        }
        if ($found = ve_admin_find($node['children'], $id)) {
            return $found;
        }
    }
    return null;
}

function ve_admin_subtree(int $id): array
{
    $item = ve_admin_item($id);
    $node = ve_admin_find(ve_get_items((int) $item['page_id']), $id);
    if (!$node) {
        ve_admin_fail('Item not found.', 404);
    }
    return $node;
}

function ve_admin_render(int $id): string
{
    return ve_render_item(ve_admin_subtree($id));
}

/** Siblings in render order. */
function ve_admin_siblings(int $pageId, ?int $parentId): array
{
    return $parentId
        ? q('SELECT id, sort FROM items WHERE page_id = ? AND parent_id = ? ORDER BY sort, id', [$pageId, $parentId])->fetchAll()
        : q('SELECT id, sort FROM items WHERE page_id = ? AND parent_id IS NULL ORDER BY sort, id', [$pageId])->fetchAll();
}

/** Renumber siblings 10, 20, 30… so there is always room to insert between two. */
function ve_admin_resort(int $pageId, ?int $parentId): void
{
    $n = 0;
    foreach (ve_admin_siblings($pageId, $parentId) as $row) {
        $n += 10;
        if ((int) $row['sort'] !== $n) {
            q('UPDATE items SET sort = ? WHERE id = ?', [$n, $row['id']]);
        }
    }
}

/** Id of the sibling rendered right before $id, or null when it is first. */
function ve_admin_prev_sibling(int $id): ?int
{
    $item = ve_admin_item($id);
    $prev = null;
    foreach (ve_admin_siblings((int) $item['page_id'], $item['parent_id'] ? (int) $item['parent_id'] : null) as $row) {
        if ((int) $row['id'] === $id) {
            return $prev;
        }
        $prev = (int) $row['id'];
    }
    return $prev;
}

/* ---------- placement ---------- */

/**
 * Where does a new item of $type go, relative to the selected item $refId?
 * Returns [parentId|null, afterId|null]; afterId null = append at the end of the parent.
 * Rule: after the selected item if its parent accepts the type, else inside the
 * selected item, else after the nearest ancestor whose parent accepts it.
 */
/** 'header' / 'footer' when the page holds a header or footer built from blocks, else null. */
function ve_admin_region_of(int $pageId): ?string
{
    $slug = q('SELECT slug FROM pages WHERE id = ?', [$pageId])->fetchColumn();
    $region = array_search($slug, VE_REGION_PAGES, true);
    return $region === false ? null : $region;
}

/** The page to add to: the selected item's own page (it may be the header or footer), else the page shown. */
function ve_admin_target_page(int $pageId, ?int $refId): int
{
    return $refId ? (int) ve_admin_item($refId)['page_id'] : $pageId;
}

function ve_admin_place(int $pageId, ?int $refId, string $type): array
{
    if (!$refId) {
        if (ve_admin_accepts('root', $type)) {
            return [null, null];
        }
        ve_admin_fail('Select an item first, so the editor knows where to add the ' . ve_admin_type_label($type) . '.');
    }

    $node = ve_admin_item($refId);
    if ((int) $node['page_id'] !== $pageId) {
        ve_admin_fail('Item is not on this page.');
    }
    $first = true;
    while ($node) {
        $parent = $node['parent_id'] ? ve_admin_item((int) $node['parent_id']) : null;
        if (ve_admin_accepts($parent['type'] ?? 'root', $type)) {
            return [$parent ? (int) $parent['id'] : null, (int) $node['id']];
        }
        if ($first && ve_admin_accepts($node['type'], $type)) {
            return [(int) $node['id'], null];
        }
        $first = false;
        $node = $parent;
    }
    ve_admin_fail('A ' . ve_admin_type_label($type) . ' cannot go here.');
}

/* ---------- writing ---------- */

/** Insert an item tree (from a component preset or a copy). Returns the new root id. */
function ve_admin_insert_tree(int $pageId, ?int $parentId, int $sort, array $node): int
{
    $type = (string) ($node['type'] ?? '');
    if (!is_file(dirname(__DIR__, 2) . '/site/templates/items/' . basename($type) . '.php')) {
        ve_admin_fail('Unknown item type: ' . $type);
    }
    q('INSERT INTO items (page_id, parent_id, sort, type, content, classes, settings) VALUES (?, ?, ?, ?, ?, ?, ?)', [
        $pageId,
        $parentId,
        $sort,
        $type,
        ve_admin_encode(is_array($node['content'] ?? null) ? $node['content'] : []),
        ve_admin_filter_classes((string) ($node['classes'] ?? '')),
        ve_admin_encode(is_array($node['settings'] ?? null) ? $node['settings'] : []),
    ]);
    $id = (int) db()->lastInsertId();
    $n = 0;
    foreach (($node['children'] ?? []) as $child) {
        if (!ve_admin_accepts($type, (string) ($child['type'] ?? ''))) {
            ve_admin_fail('A ' . ve_admin_type_label($child['type'] ?? '?') . ' cannot go inside a ' . ve_admin_type_label($type) . '.');
        }
        ve_admin_insert_tree($pageId, $id, $n += 10, $child);
    }
    return $id;
}

/** Insert $tree at the given place. Returns the new item id. */
function ve_admin_insert_at(int $pageId, ?int $parentId, ?int $afterId, array $tree): int
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        ve_admin_resort($pageId, $parentId);
        if ($afterId) {
            $sort = (int) q('SELECT sort FROM items WHERE id = ?', [$afterId])->fetchColumn() + 5;
        } else {
            $sort = (count(ve_admin_siblings($pageId, $parentId)) + 1) * 10;
        }
        $id = ve_admin_insert_tree($pageId, $parentId, $sort, $tree);
        ve_admin_resort($pageId, $parentId);
        $pdo->commit();
        return $id;
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

/** Add a preset next to / inside $refId. $mediaId fills an image or video preset with that file (it must be the same kind). */
function ve_admin_add_component(int $pageId, ?int $refId, string $componentId, ?int $mediaId = null): int
{
    $component = null;
    foreach (ve_admin_components() as $c) {
        if ($c['id'] === $componentId) {
            $component = $c;
        }
    }
    if (!$component) {
        ve_admin_fail('Unknown component.');
    }
    if (!q('SELECT id FROM pages WHERE id = ?', [$pageId])->fetchColumn()) {
        ve_admin_fail('Page not found.', 404);
    }
    if ($mediaId) {
        $type = $component['tree']['type'];
        $kind = q('SELECT kind FROM media WHERE id = ?', [$mediaId])->fetchColumn();
        if (!in_array($type, ['image', 'video'], true) || $kind !== $type) {
            ve_admin_fail('That file cannot go into a ' . ve_admin_type_label($type) . '.');
        }
        $component['tree']['content'] = ['media_id' => $mediaId] + (is_array($component['tree']['content'] ?? null) ? $component['tree']['content'] : []);
    }
    [$parentId, $afterId] = ve_admin_place($pageId, $refId, $component['tree']['type']);
    return ve_admin_insert_at($pageId, $parentId, $afterId, $component['tree']);
}

function ve_admin_duplicate(int $id): int
{
    $node = ve_admin_subtree($id);
    $parentId = $node['parent_id'] ? (int) $node['parent_id'] : null;
    $newId = ve_admin_insert_at((int) $node['page_id'], $parentId, $id, $node);
    if ($node['component_id']) {
        q('UPDATE items SET component_id = ? WHERE id = ?', [$node['component_id'], $newId]); // a copy of a copy is linked too
    }
    return $newId;
}

/**
 * Move an item (with everything inside it) to position $index among the
 * children of $parentId (null = top level of its page), counted without the
 * item itself. Content and styles stay as they are.
 */
function ve_admin_move(int $id, ?int $parentId, int $index): void
{
    $item = ve_admin_item($id);
    $pageId = (int) $item['page_id'];
    $parentType = 'root';
    if ($parentId) {
        $parent = ve_admin_item($parentId);
        if ((int) $parent['page_id'] !== $pageId) {
            ve_admin_fail('Items can only move within their page.');
        }
        for ($a = $parent; $a; $a = $a['parent_id'] ? ve_admin_item((int) $a['parent_id']) : null) {
            if ((int) $a['id'] === $id) {
                ve_admin_fail('A ' . ve_admin_type_label($item['type']) . ' cannot go inside itself.');
            }
        }
        $parentType = $parent['type'];
    }
    if ($parentId && ve_admin_instance_root($parentId) && ve_admin_has_instance(ve_admin_subtree($id))) {
        ve_admin_fail('A reusable component cannot go inside another one.');
    }
    if (!ve_admin_accepts($parentType, $item['type'])) {
        ve_admin_fail($parentType === 'root'
            ? 'Only sections can sit at the top level of a page.'
            : 'A ' . ve_admin_type_label($item['type']) . ' cannot go inside a ' . ve_admin_type_label($parentType) . '.');
    }
    $oldParent = $item['parent_id'] ? (int) $item['parent_id'] : null;

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $ids = array_values(array_filter(array_map(fn($r) => (int) $r['id'], ve_admin_siblings($pageId, $parentId)), fn($i) => $i !== $id));
        array_splice($ids, max(0, min($index, count($ids))), 0, [$id]);
        foreach ($ids as $n => $sib) {
            q('UPDATE items SET parent_id = ?, sort = ? WHERE id = ?', [$parentId, ($n + 1) * 10, $sib]);
        }
        if ($oldParent !== $parentId) {
            ve_admin_resort($pageId, $oldParent);
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

function ve_admin_delete(int $id): void
{
    $item = ve_admin_item($id);
    if (!$item['parent_id'] && ve_admin_region_of((int) $item['page_id'])
        && (int) q('SELECT COUNT(*) FROM items WHERE page_id = ? AND parent_id IS NULL', [$item['page_id']])->fetchColumn() <= 1) {
        ve_admin_fail('The ' . ve_admin_region_of((int) $item['page_id']) . ' needs at least one section. To go back to the ready-made one, switch its layout to Template in Site › Header & footer.');
    }
    q('DELETE FROM items WHERE id = ?', [$id]); // children go with it (ON DELETE CASCADE)
}

/** Merge a content patch into an item. Only fields that make sense for its type are accepted. */
function ve_admin_update_content(int $id, array $patch): array
{
    $item = ve_admin_item($id);
    $content = $item['content'];
    $str = fn($v, int $max) => mb_substr(trim(strip_tags((string) $v)), 0, $max);

    switch ($item['type']) {
        case 'heading':
            if (array_key_exists('text', $patch)) $content['text'] = $str(preg_replace('/\s+/u', ' ', (string) $patch['text']), 500);
            break;
        case 'text':
            if (array_key_exists('html', $patch)) $content['html'] = ve_admin_clean_html((string) $patch['html']);
            break;
        case 'menu':
            if (array_key_exists('menu', $patch)) {
                if (!in_array($patch['menu'], ['top', 'footer', 'social'], true)) ve_admin_fail('Choose the top menu, the footer menu or the social links.');
                $content['menu'] = $patch['menu'];
            }
            break;
        case 'button':
            if (array_key_exists('label', $patch)) $content['label'] = $str(preg_replace('/\s+/u', ' ', (string) $patch['label']), 80);
            if (array_key_exists('link', $patch)) {
                // null = no link yet (the button renders without href)
                if ($patch['link'] === null) unset($content['link']);
                else $content['link'] = ve_admin_check_link($patch['link'], 'The button link');
            }
            if (array_key_exists('new_tab', $patch)) $content['new_tab'] = (bool) $patch['new_tab'];
            break;
        case 'image':
        case 'video':
            if (array_key_exists('media_id', $patch)) {
                $mediaId = (int) $patch['media_id'];
                $kind = q('SELECT kind FROM media WHERE id = ?', [$mediaId])->fetchColumn();
                if ($kind !== $item['type']) {
                    ve_admin_fail('Pick a' . ($item['type'] === 'image' ? 'n image.' : ' video.'));
                }
                $content['media_id'] = $mediaId;
            }
            if (array_key_exists('focal', $patch)) {
                // "x% y%": which part of the media stays visible when it is cropped (fit: cover)
                $focal = $patch['focal'];
                if ($focal === null || $focal === '') unset($content['focal']);
                elseif (is_string($focal) && preg_match('/^(\d{1,3})% (\d{1,3})%$/', $focal, $m) && $m[1] <= 100 && $m[2] <= 100) $content['focal'] = $focal;
                else ve_admin_fail('Invalid focal point.');
            }
            if (array_key_exists('caption', $patch)) $content['caption'] = $str($patch['caption'], 500);
            if (array_key_exists('alt', $patch)) {
                $alt = $str($patch['alt'], 255);
                // Empty = fall back to the alt text stored with the media file.
                if ($alt === '') unset($content['alt']); else $content['alt'] = $alt;
            }
            break;
        default:
            ve_admin_fail('This item has no editable content.');
    }

    q('UPDATE items SET content = ? WHERE id = ?', [ve_admin_encode($content), $id]);
    return $content;
}

/* ---------- presets, classes, sanitising ---------- */

function ve_admin_components(): array
{
    $file = dirname(__DIR__, 2) . '/site/components.json';
    $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    return array_values(array_filter($data['components'] ?? [], fn($c) => !empty($c['id']) && !empty($c['tree']['type'])));
}

/** Keep only classes registered in the style manifest. */
function ve_admin_filter_classes(string $classes): string
{
    static $known = null;
    if ($known === null) {
        $known = [];
        foreach (ve_admin_manifest()['groups'] as $group) {
            foreach ($group['classes'] ?? [] as $c) {
                $known[$c['class']] = true;
            }
        }
    }
    $parts = preg_split('/\s+/', trim($classes)) ?: [];
    return implode(' ', array_values(array_unique(array_filter($parts, fn($c) => isset($known[$c])))));
}

/** Rich text from contenteditable -> a small, safe subset of HTML. */
function ve_admin_clean_html(string $html): string
{
    $allowed = ['p', 'br', 'strong', 'em', 'b', 'i', 'a', 'ul', 'ol', 'li'];
    $drop = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'template', 'head', 'title', 'meta', 'link'];

    $doc = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    $root = null;
    foreach ($doc->childNodes as $n) {
        if ($n instanceof DOMElement) {
            $root = $n;
        }
    }
    if (!$root) {
        return '';
    }

    $clean = function (DOMNode $parent) use (&$clean, $doc, $allowed, $drop): void {
        foreach (iterator_to_array($parent->childNodes) as $node) {
            if ($node instanceof DOMComment || $node instanceof DOMProcessingInstruction) {
                $parent->removeChild($node);
                continue;
            }
            if (!$node instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($node->nodeName);
            if (in_array($tag, $drop, true)) {
                $parent->removeChild($node);
                continue;
            }
            $clean($node);
            if ($tag === 'div' || $tag === 'h1' || $tag === 'h2' || $tag === 'h3' || $tag === 'h4' || $tag === 'blockquote') {
                // Block wrappers from paste or Enter in some browsers become paragraphs.
                $p = $doc->createElement('p');
                while ($node->firstChild) {
                    $p->appendChild($node->firstChild);
                }
                $parent->replaceChild($p, $node);
                continue;
            }
            if (!in_array($tag, $allowed, true)) {
                while ($node->firstChild) {
                    $parent->insertBefore($node->firstChild, $node);
                }
                $parent->removeChild($node);
                continue;
            }
            $href = $tag === 'a' ? trim($node->getAttribute('href')) : '';
            foreach (iterator_to_array($node->attributes) as $attr) {
                $node->removeAttribute($attr->nodeName);
            }
            if ($tag === 'a') {
                // Browsers ignore control characters in an address ("java<tab>script:"), so drop them
                // before looking; then only known schemes, or none (a path or #anchor).
                $href = preg_replace('/[\x00-\x1f\x7f]+/', '', $href);
                $safe = $href !== '' && (preg_match('/^(https?|mailto|tel):/i', $href) || !preg_match('/^\s*[a-z][a-z0-9+.-]*:/i', $href));
                $node->setAttribute('href', $safe ? $href : '#');
                if (preg_match('#^https?://#i', $href)) {
                    $node->setAttribute('rel', 'noopener');
                }
            }
        }
    };
    $clean($root);

    $out = '';
    foreach ($root->childNodes as $child) {
        $out .= $doc->saveHTML($child);
    }
    $out = trim(preg_replace('#<p>(\s|<br>|&nbsp;)*</p>#', '', $out));
    return mb_substr($out, 0, 20000);
}
