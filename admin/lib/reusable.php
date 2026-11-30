<?php
/**
 * Reusable components (Phase 3): an item saved as a master, placed as linked copies.
 *
 * Every copy (instance) is ordinary items on its page; its root row carries
 * items.component_id. There are no per-copy overrides: after any change inside a
 * copy, ve_admin_component_sync() stores that copy's tree as the master
 * (components.tree) and rewrites every other copy from it. Unlink clears
 * component_id; deleting a component leaves its copies as plain items
 * (ON DELETE SET NULL). A reusable component never goes inside another one.
 */

/** The copy an item belongs to (itself or the nearest ancestor with component_id), or null. */
function ve_admin_instance_root(int $id): ?array
{
    for ($row = ve_admin_item($id); $row; $row = $row['parent_id'] ? ve_admin_item((int) $row['parent_id']) : null) {
        if ($row['component_id']) {
            return $row;
        }
    }
    return null;
}

/** A subtree as a preset-like tree (no ids), the shape ve_admin_insert_tree() takes. */
function ve_admin_tree_export(array $node): array
{
    return [
        'type'     => $node['type'],
        'content'  => $node['content'],
        'classes'  => $node['classes'],
        'settings' => $node['settings'],
        'children' => array_map('ve_admin_tree_export', $node['children']),
    ];
}

/** Does this subtree hold a copy of a reusable component (at its root or below)? */
function ve_admin_has_instance(array $node): bool
{
    if (!empty($node['component_id'])) return true;
    foreach ($node['children'] as $child) {
        if (ve_admin_has_instance($child)) return true;
    }
    return false;
}

function ve_admin_component(int $cid): array
{
    $c = q('SELECT * FROM components WHERE id = ?', [$cid])->fetch();
    if (!$c) ve_admin_fail('That reusable component no longer exists.', 404);
    $c['tree'] = ve_json($c['tree']);
    return $c;
}

function ve_admin_component_name(string $name): string
{
    $name = mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags($name))), 0, 120);
    if ($name === '') ve_admin_fail('Give the component a name.');
    return $name;
}

/** All reusable components with how many copies are placed: [{id, name, type, uses}]. */
function ve_admin_component_list(): array
{
    return array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'type' => $r['type'], 'uses' => (int) $r['uses']],
        q('SELECT c.id, c.name, c.type, COUNT(i.id) AS uses FROM components c LEFT JOIN items i ON i.component_id = c.id GROUP BY c.id ORDER BY c.name')->fetchAll());
}

/** Save an item (with everything inside) as a reusable component; the item becomes its first copy. */
function ve_admin_component_save(int $itemId, string $name): array
{
    $name = ve_admin_component_name($name);
    $node = ve_admin_subtree($itemId);
    if (ve_admin_instance_root($itemId)) {
        ve_admin_fail('This is already part of a reusable component.');
    }
    if (ve_admin_has_instance($node)) {
        ve_admin_fail('It holds a reusable component. Unlink that one first: components do not go inside each other.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        q('INSERT INTO components (name, type, tree) VALUES (?, ?, ?)', [$name, $node['type'], ve_admin_encode(ve_admin_tree_export($node))]);
        $cid = (int) $pdo->lastInsertId();
        q('UPDATE items SET component_id = ? WHERE id = ?', [$cid, $itemId]);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    return ['id' => $cid, 'name' => $name, 'type' => $node['type'], 'uses' => 1];
}

/** Place a copy of a reusable component next to / inside $refId (the same rule as adding a preset). */
function ve_admin_component_place(int $pageId, ?int $refId, int $cid): int
{
    $c = ve_admin_component($cid);
    if (!q('SELECT id FROM pages WHERE id = ?', [$pageId])->fetchColumn()) {
        ve_admin_fail('Page not found.', 404);
    }
    [$parentId, $afterId] = ve_admin_place($pageId, $refId, $c['type']);
    if ($parentId && ve_admin_instance_root($parentId)) {
        ve_admin_fail('A reusable component cannot go inside another one. Select something outside it first.');
    }
    $id = ve_admin_insert_at($pageId, $parentId, $afterId, $c['tree']);
    q('UPDATE items SET component_id = ? WHERE id = ?', [$cid, $id]);
    return $id;
}

/** Make a copy independent: it keeps its content, later changes to the component no longer reach it. */
function ve_admin_unlink(int $id): void
{
    $item = ve_admin_item($id);
    if (!$item['component_id']) ve_admin_fail('This is not a copy of a reusable component.');
    q('UPDATE items SET component_id = NULL WHERE id = ?', [$id]);
}

function ve_admin_component_rename(int $cid, string $name): void
{
    ve_admin_component($cid);
    q('UPDATE components SET name = ? WHERE id = ?', [ve_admin_component_name($name), $cid]);
}

/** Delete a component; its copies stay on their pages as plain items (ON DELETE SET NULL). */
function ve_admin_component_delete(int $cid): void
{
    ve_admin_component($cid);
    q('DELETE FROM components WHERE id = ?', [$cid]);
}

/**
 * After a change at these items: for each copy they belong to, store its tree as
 * the master and rewrite every other copy from it (content, classes, settings of
 * the root; everything inside replaced). Returns the rewritten copies as
 * [['id' => root id, 'page_id' => …], …]; their root ids do not change.
 */
function ve_admin_component_sync(?int ...$itemIds): array
{
    $roots = [];
    foreach (array_filter($itemIds) as $id) {
        if (!q('SELECT id FROM items WHERE id = ?', [$id])->fetchColumn()) continue; // deleted meanwhile
        $root = ve_admin_instance_root($id);
        if ($root) $roots[(int) $root['id']] = $root;
    }
    $done = [];
    foreach ($roots as $rootId => $root) {
        $cid = (int) $root['component_id'];
        $tree = ve_admin_tree_export(ve_admin_subtree($rootId));
        $pdo = db();
        $pdo->beginTransaction();
        try {
            q('UPDATE components SET tree = ?, type = ? WHERE id = ?', [ve_admin_encode($tree), $tree['type'], $cid]);
            foreach (q('SELECT id, page_id FROM items WHERE component_id = ? AND id <> ?', [$cid, $rootId])->fetchAll() as $copy) {
                $copyId = (int) $copy['id'];
                q('UPDATE items SET type = ?, content = ?, classes = ?, settings = ? WHERE id = ?',
                    [$tree['type'], ve_admin_encode($tree['content']), $tree['classes'], ve_admin_encode($tree['settings']), $copyId]);
                q('DELETE FROM items WHERE parent_id = ?', [$copyId]); // grandchildren go with them (ON DELETE CASCADE)
                $n = 0;
                foreach ($tree['children'] as $child) {
                    ve_admin_insert_tree((int) $copy['page_id'], $copyId, $n += 10, $child);
                }
                $done[$copyId] = ['id' => $copyId, 'page_id' => (int) $copy['page_id']];
            }
            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        }
    }
    return array_values($done);
}
