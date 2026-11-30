/* Layers panel (Phase 3): the page's item tree, read from the rendered page
   (data-ve-id / data-ve-type). Click a layer to select its item; selecting on
   the page highlights the layer. Drag a layer to move its item (pointer events:
   mouse, pen and touch); Alt+Up / Alt+Down move it among its siblings. Which
   types fit where comes from config.accepts; the API checks again. */

import { config, el, icon, drawer } from './util.js';

export const LABEL = { section: 'Section', row: 'Row', col: 'Column', heading: 'Heading', text: 'Text', button: 'Button', image: 'Image', video: 'Video' };
const ACCEPTS = config.accepts || {};
const DRAG_START = 4; // px the pointer moves before a press becomes a drag

const typeOf = n => n?.dataset.veType || 'root';
export const accepts = (parent, node) => (ACCEPTS[typeOf(parent)] || []).includes(typeOf(node));
const short = (s, n = 42) => { s = (s || '').replace(/\s+/g, ' ').trim(); return s.length > n ? s.slice(0, n - 1) + '…' : s; };
const fileName = src => decodeURIComponent((src || '').split(/[?#]/)[0].split('/').pop() || '');

/** The items directly inside a container (or the page). */
export const childItems = box => [...box.children].filter(n => n.matches('[data-ve-id]'));

/** What a layer says about its item, besides its type. */
export function describe(node) {
    switch (node.dataset.veType) {
        case 'heading':
        case 'text':
            return short(node.textContent);
        case 'button':
            return short(node.querySelector('.button__label')?.textContent);
        case 'image': {
            const img = node.querySelector('img');
            return short(img?.getAttribute('alt') || fileName(img?.getAttribute('src')));
        }
        case 'video':
            return short(fileName(node.querySelector('video source, video')?.getAttribute('src')));
        case 'section': {
            const h = node.querySelector('[data-ve-type=heading]');
            return short(h?.textContent || (node.id ? '#' + node.id : ''));
        }
        case 'row': {
            const n = childItems(node).length;
            return n === 1 ? '1 column' : `${n} columns`;
        }
    }
    return '';
}

/**
 * Open the panel.
 * opts.main      the page's item container (.ve-main)
 * opts.selected  () => the selected item element or null
 * opts.select    (node) => select that item on the page
 * opts.move      (node, parent|null, index) => Promise; moves the item (server, then page)
 */
export function openLayers({ main, selected, select, move }) {
    const d = drawer('Layers', {
        onclose: () => {
            cancelDrag();
            observer.disconnect();
            document.removeEventListener('ve-admin:select', onSelect);
            document.removeEventListener('pointermove', onMove);
            document.removeEventListener('pointerup', onUp);
            document.removeEventListener('pointercancel', cancelDrag);
            unhover();
        },
    });
    const list = el('div.ve-admin-layers', { role: 'tree', 'aria-label': 'Page layers' });
    const line = el('div.ve-admin-layers-line', { hidden: true });
    const hint = el('p.ve-admin-muted.ve-admin-layers-hint', {}, 'Drag a layer to move it. Alt + ↑ / ↓ moves the selected one.');
    d.body.append(hint, el('div.ve-admin-layers-wrap', {}, list, line));

    const collapsed = new Set();
    let rows = []; // [{node, depth, row}]
    let signature = '';

    /* ---------- render ---------- */

    function flatten(box, depth, out) {
        for (const node of childItems(box)) {
            out.push({ node, depth });
            if (!collapsed.has(node.dataset.veId)) flatten(node, depth + 1, out);
        }
        return out;
    }

    function render() {
        const focusedId = list.querySelector('.ve-admin-layer:focus')?.dataset.id;
        const sel = selected();
        rows = flatten(main, 0, []).map(r => ({ ...r, row: layerRow(r, sel) }));
        list.replaceChildren(...rows.map(r => r.row));
        if (!rows.length) list.append(el('p.ve-admin-muted', {}, 'This page has no items yet. Add a section from the editor bar.'));
        const active = rows.find(r => r.node === sel) || rows[0];
        if (active) active.row.tabIndex = 0;
        if (focusedId) rows.find(r => r.node.dataset.veId === focusedId)?.row.focus();
    }

    function layerRow({ node, depth }, sel) {
        const kids = childItems(node).length;
        const isOpen = !collapsed.has(node.dataset.veId);
        const toggle = kids
            ? el('button.ve-admin-layer-toggle', {
                type: 'button', tabindex: -1, 'aria-label': isOpen ? 'Collapse' : 'Expand',
                onclick: e => { e.stopPropagation(); setOpen(node, !isOpen); },
            }, icon(isOpen ? 'down' : 'play'))
            : el('span.ve-admin-layer-toggle');
        return el('div.ve-admin-layer', {
            role: 'treeitem', tabindex: -1,
            'aria-level': depth + 1, 'aria-selected': String(node === sel), 'aria-expanded': kids ? String(isOpen) : null,
            dataset: { id: node.dataset.veId },
            style: `--depth:${depth}`,
        },
            toggle,
            el('span.ve-admin-layer-type', {}, LABEL[node.dataset.veType] || node.dataset.veType),
            node.dataset.veInstance ? el('span.ve-admin-layer-reusable', { title: 'A copy of a reusable component' }, icon('component'), node.dataset.veAdminName || '') : null,
            el('span.ve-admin-layer-text', {}, describe(node)),
            el('span.ve-admin-layer-grip', { title: 'Drag to move' }, icon('grip')),
        );
    }

    function setOpen(node, open) {
        if (open) collapsed.delete(node.dataset.veId); else collapsed.add(node.dataset.veId);
        render();
    }

    /** Rebuild when the page's items change (added, deleted, moved, retyped), not on every keystroke elsewhere. */
    const observer = new MutationObserver(() => {
        cancelAnimationFrame(observer.raf);
        observer.raf = requestAnimationFrame(() => {
            const sig = [...main.querySelectorAll('[data-ve-id]')].map(n => n.dataset.veId + ':' + describe(n)).join('|');
            if (sig !== signature) { signature = sig; render(); }
        });
    });
    observer.observe(main, { childList: true, subtree: true, characterData: true });

    /* ---------- selection ---------- */

    const rowOf = node => rows.find(r => r.node === node);

    function onSelect(e) {
        const node = e.detail;
        // Make sure the selected item's layer is visible.
        let opened = false;
        for (let a = node?.parentElement.closest('[data-ve-id]'); a; a = a.parentElement.closest('[data-ve-id]')) {
            if (collapsed.delete(a.dataset.veId)) opened = true;
        }
        if (opened) render();
        for (const r of rows) {
            r.row.setAttribute('aria-selected', String(r.node === node));
            r.row.tabIndex = r.node === node ? 0 : -1;
        }
        rowOf(node)?.row.scrollIntoView({ block: 'nearest' });
    }
    document.addEventListener('ve-admin:select', onSelect);

    function choose(node) {
        select(node);
        node.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    }

    /* ---------- hover: show the item on the page ---------- */

    let hovered = null;
    function unhover() { hovered?.removeAttribute('data-ve-admin-hover'); hovered = null; }
    list.addEventListener('pointerover', e => {
        if (drag) return;
        const r = rows.find(x => x.row === e.target.closest('.ve-admin-layer'));
        if (r?.node === hovered) return;
        unhover();
        hovered = r?.node || null;
        hovered?.setAttribute('data-ve-admin-hover', '');
    });
    list.addEventListener('pointerleave', unhover);

    /* ---------- keyboard ---------- */

    list.addEventListener('keydown', e => {
        const i = rows.findIndex(r => r.row === document.activeElement);
        if (i < 0) return;
        const { node } = rows[i];
        const focusRow = j => { const r = rows[Math.max(0, Math.min(rows.length - 1, j))]; rows.forEach(x => { x.row.tabIndex = -1; }); r.row.tabIndex = 0; r.row.focus(); };
        if (e.altKey && (e.key === 'ArrowUp' || e.key === 'ArrowDown')) {
            e.preventDefault();
            const box = node.parentElement.closest('[data-ve-id]') || main;
            const parent = box === main ? null : box;
            const at = childItems(box).indexOf(node) + (e.key === 'ArrowUp' ? -1 : 1);
            if (at < 0 || at >= childItems(box).length) return;
            move(node, parent, at).then(() => rowOf(node)?.row.focus(), () => {});
            return;
        }
        switch (e.key) {
            case 'ArrowDown': e.preventDefault(); focusRow(i + 1); break;
            case 'ArrowUp': e.preventDefault(); focusRow(i - 1); break;
            case 'Home': e.preventDefault(); focusRow(0); break;
            case 'End': e.preventDefault(); focusRow(rows.length - 1); break;
            case 'ArrowRight':
                if (childItems(node).length && collapsed.has(node.dataset.veId)) { e.preventDefault(); setOpen(node, true); }
                break;
            case 'ArrowLeft':
                e.preventDefault();
                if (childItems(node).length && !collapsed.has(node.dataset.veId)) setOpen(node, false);
                else { const p = node.parentElement.closest('[data-ve-id]'); if (p) focusRow(rows.findIndex(r => r.node === p)); }
                break;
            case 'Enter':
            case ' ':
                e.preventDefault(); choose(node); break;
        }
    });

    /* ---------- drag to move ---------- */

    let press = null; // {r, x, y, id}
    let drag = null;  // {r, target}

    let dragged = false; // the click that ends a drag does not select

    list.addEventListener('pointerdown', e => {
        if (e.button !== 0 || e.target.closest('.ve-admin-layer-toggle')) return;
        // On touch screens only the grip drags, so the list still scrolls with a finger.
        if (e.pointerType === 'touch' && !e.target.closest('.ve-admin-layer-grip')) return;
        const r = rows.find(x => x.row === e.target.closest('.ve-admin-layer'));
        if (!r) return;
        press = { r, x: e.clientX, y: e.clientY, id: e.pointerId };
    });

    list.addEventListener('click', e => {
        if (dragged) { dragged = false; return; }
        if (e.target.closest('.ve-admin-layer-toggle')) return;
        const r = rows.find(x => x.row === e.target.closest('.ve-admin-layer'));
        if (r) choose(r.node);
    });

    document.addEventListener('pointermove', onMove);
    document.addEventListener('pointerup', onUp);
    document.addEventListener('pointercancel', cancelDrag);

    function onMove(e) {
        if (!press || e.pointerId !== press.id) return;
        if (!drag) {
            if (Math.hypot(e.clientX - press.x, e.clientY - press.y) < DRAG_START) return;
            drag = { r: press.r, target: null };
            list.classList.add('ve-admin-layers-dragging');
            unhover();
            // The dragged layer and everything inside it cannot be a target.
            for (const r of rows) if (drag.r.node.contains(r.node)) r.row.classList.add('ve-admin-layer-moving');
        }
        e.preventDefault();
        autoScroll(e.clientY);
        drag.target = targetAt(e.clientX, e.clientY);
        showTarget(drag.target);
    }

    function onUp(e) {
        if (!press || e.pointerId !== press.id) return;
        const wasDrag = !!drag;
        const target = drag?.target;
        const { node } = press.r;
        cancelDrag();
        if (!wasDrag) return; // a plain click: the click handler selects
        dragged = true;
        setTimeout(() => { dragged = false; }); // no click follows when the pointer ended outside the list
        if (!target) return;
        // Index counts the siblings without the item, so "where it already is" = its current index.
        const box = target.parent || main;
        if (node.parentElement === box && childItems(box).indexOf(node) === target.index) return;
        move(node, target.parent, target.index).catch(() => {});
    }

    function cancelDrag() {
        press = null;
        if (!drag) return;
        drag = null;
        clearInterval(scrollTimer); scrollTimer = 0;
        list.classList.remove('ve-admin-layers-dragging');
        rows.forEach(r => r.row.classList.remove('ve-admin-layer-moving', 've-admin-layer-into'));
        line.hidden = true;
    }

    /**
     * Where would the item land with the pointer at (x, y)?
     * Returns {parent: element|null, index, row, where: 'before'|'after'|'into'} or null.
     * Top quarter of a layer = before it, bottom quarter = after it (after its whole
     * subtree), the middle of a container that takes the item = into it (at the end).
     */
    function targetAt(x, y) {
        const node = drag.r.node;
        const hit = document.elementFromPoint(x, y)?.closest('.ve-admin-layer');
        let r = rows.find(q => q.row === hit);
        if (!r) {
            // Below the last layer: after the last top-level item.
            const last = rows[rows.length - 1];
            if (!last || y < last.row.getBoundingClientRect().bottom) return null;
            r = rows.find(q => q.depth === 0 && q.node === childItems(main).at(-1));
            if (!r) return null;
            return place(r, 'after', node);
        }
        if (node.contains(r.node)) return null; // on itself or inside itself
        const rect = r.row.getBoundingClientRect();
        const f = (y - rect.top) / rect.height;
        const canInto = accepts(r.node, node);
        const order = f < .25 ? ['before', 'into', 'after'] : f > .75 ? ['after', 'into', 'before'] : canInto ? ['into'] : [f < .5 ? 'before' : 'after'];
        for (const where of order) {
            const t = place(r, where, node);
            if (t) return t;
        }
        return null;
    }

    function place(r, where, node) {
        if (where === 'into') {
            if (!accepts(r.node, node)) return null;
            return { parent: r.node, index: childItems(r.node).filter(n => n !== node).length, row: r, where };
        }
        const box = r.node.parentElement.closest('[data-ve-id]') || main;
        const parent = box === main ? null : box;
        if (!accepts(parent, node)) return null;
        const sibs = childItems(box).filter(n => n !== node);
        const i = sibs.indexOf(r.node);
        return { parent, index: where === 'before' ? i : i + 1, row: r, where };
    }

    function showTarget(t) {
        rows.forEach(r => r.row.classList.toggle('ve-admin-layer-into', !!t && t.where === 'into' && r === t.row));
        list.classList.toggle('ve-admin-layers-nodrop', !t);
        if (!t || t.where === 'into') { line.hidden = true; return; }
        // "After" a container sits below its last visible descendant.
        let anchor = t.row;
        if (t.where === 'after') {
            for (const r of rows.slice(rows.indexOf(t.row) + 1)) {
                if (!t.row.node.contains(r.node)) break;
                anchor = r;
            }
        }
        const top = t.where === 'before' ? anchor.row.offsetTop : anchor.row.offsetTop + anchor.row.offsetHeight;
        line.style.top = `${top - 1}px`;
        line.style.setProperty('--depth', t.row.depth);
        line.hidden = false;
    }

    let scrollTimer = 0;
    let scrollSpeed = 0;
    function autoScroll(y) {
        const b = d.body.getBoundingClientRect();
        const edge = 36;
        scrollSpeed = y < b.top + edge ? -8 : y > b.bottom - edge ? 8 : 0;
        if (scrollSpeed && !scrollTimer) {
            scrollTimer = setInterval(() => {
                if (!scrollSpeed) { clearInterval(scrollTimer); scrollTimer = 0; return; }
                d.body.scrollTop += scrollSpeed;
            }, 16);
        }
    }

    render();
    signature = [...main.querySelectorAll('[data-ve-id]')].map(n => n.dataset.veId + ':' + describe(n)).join('|');
    const sel = selected();
    if (sel) onSelect({ detail: sel });
    return d;
}
