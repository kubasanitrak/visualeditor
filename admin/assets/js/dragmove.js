/* Drag an item on the page (Phase 3), started from the grip in the item bar.
   Pointer events (mouse, pen, touch). The deepest container under the pointer
   that takes the item is the target; the position among its children follows
   the pointer (left/right in a row of columns, up/down elsewhere). A line shows
   where the item lands, an outline the container it lands in; where it cannot
   go nothing is shown. Escape cancels; nothing is saved before the drop. */

import { el, icon } from './util.js';
import { LABEL, accepts, describe, childItems } from './layers.js';

const DRAG_START = 4; // px the pointer moves before a press becomes a drag
const EDGE = 60;      // px from the window's top/bottom where the page scrolls
const CONTAINERS = '[data-ve-type=section], [data-ve-type=row], [data-ve-type=col]';

const parentItem = n => n.parentElement?.closest('[data-ve-id]') || null;

/** Lay children out along x (a row of columns side by side) or y. */
function axisOf(container, kids) {
    if (kids.length >= 2) {
        const a = kids[0].getBoundingClientRect(), b = kids[1].getBoundingClientRect();
        return Math.abs(b.top - a.top) < a.height / 2 ? 'x' : 'y';
    }
    return container?.dataset.veType === 'row' ? 'x' : 'y';
}

/**
 * Start watching a press on the grip; it becomes a drag once the pointer moves.
 * opts.main   the page's item container
 * opts.move   (node, parent|null, index) => Promise   (index counted without the item)
 * opts.onStart / opts.onEnd   hide / restore the item bar
 */
export function startDrag(e, node, { main, move, onStart, onEnd }) {
    if (e.button !== 0) return;
    e.preventDefault(); // no text selection, no focus change
    const pid = e.pointerId;
    const start = { x: e.clientX, y: e.clientY };
    let pointer = start;
    let active = false;
    let target = null;
    let scrollTimer = 0;
    let marked = null; // the container outlined as the target

    const ghost = el('div.ve-admin-ui.ve-admin-drag-ghost', {}, icon('grip'), el('b', {}, LABEL[node.dataset.veType] || 'Item'), el('span', {}, describe(node)));
    const line = el('div.ve-admin-ui.ve-admin-dropline', { hidden: true });
    const box = el('div.ve-admin-ui.ve-admin-dropbox', { hidden: true });

    function begin() {
        active = true;
        document.documentElement.classList.add('ve-admin-dragmode');
        node.classList.add('ve-admin-drag-source');
        // Empty containers get room to drop into (a server-rendered empty one is not :empty, it holds a newline).
        main.querySelectorAll(CONTAINERS).forEach(c => { if (!childItems(c).length) c.setAttribute('data-ve-admin-empty', ''); });
        document.body.append(ghost, line, box);
        onStart?.();
    }

    function onMove(ev) {
        if (ev.pointerId !== pid) return;
        pointer = { x: ev.clientX, y: ev.clientY };
        if (!active) {
            if (Math.hypot(pointer.x - start.x, pointer.y - start.y) < DRAG_START) return;
            begin();
        }
        ev.preventDefault();
        ghost.style.transform = `translate(${Math.round(pointer.x + 14)}px, ${Math.round(pointer.y + 14)}px)`;
        update();
        autoScroll();
    }

    function update() {
        target = targetAt(pointer.x, pointer.y);
        show(target);
    }

    /** {parent: element|null, index, kids, axis} or null (no valid place, or where it already is). */
    function targetAt(x, y) {
        const stack = document.elementsFromPoint(x, y);
        if (!stack.length || stack[0].closest('.ve-admin-ui, dialog')) return null; // over the editor's own panels
        // Look through an overlay header to the page underneath.
        const hit = stack.find(n => n === main || main.contains(n));
        if (!hit) return null; // header or footer, outside the page
        let c = hit.closest('[data-ve-id]');
        if (!c) {
            // A gap between top-level items: the nearest one.
            let best = Infinity;
            for (const s of childItems(main)) {
                const r = s.getBoundingClientRect();
                const d = y < r.top ? r.top - y : y > r.bottom ? y - r.bottom : 0;
                if (d < best) { best = d; c = s; }
            }
        }
        // The deepest container (or the page) that takes the item, never the item itself or anything inside it.
        for (;;) {
            if (c && (c === node || node.contains(c))) { c = parentItem(c); continue; }
            if (accepts(c, node)) break;
            if (!c) return null;
            c = parentItem(c);
        }
        const container = c || main;
        const kids = childItems(container).filter(n => n !== node);
        const axis = axisOf(c, kids);
        const index = kids.filter(k => {
            const r = k.getBoundingClientRect();
            return axis === 'x' ? r.left + r.width / 2 < x : r.top + r.height / 2 < y;
        }).length;
        if (node.parentElement === container && childItems(container).indexOf(node) === index) return null; // where it already is
        return { parent: c, container, index, kids, axis };
    }

    function show(t) {
        marked?.removeAttribute('data-ve-admin-droptarget');
        marked = t?.parent || null;
        marked?.setAttribute('data-ve-admin-droptarget', '');
        document.documentElement.classList.toggle('ve-admin-nodrop', !t);
        line.hidden = box.hidden = true;
        if (!t) return;
        if (!t.kids.length) {
            const r = t.container.getBoundingClientRect();
            Object.assign(box.style, { left: `${r.left}px`, top: `${r.top}px`, width: `${r.width}px`, height: `${r.height}px` });
            box.hidden = false;
            return;
        }
        const prev = t.kids[t.index - 1]?.getBoundingClientRect();
        const next = t.kids[t.index]?.getBoundingClientRect();
        const ref = next || prev;
        if (t.axis === 'y') {
            const y = prev && next ? (prev.bottom + next.top) / 2 : next ? next.top - 3 : prev.bottom + 3;
            const top = Math.max(0, Math.min(innerHeight - 3, y - 1.5)); // stay in the window (before the first item at the very top)
            Object.assign(line.style, { left: `${ref.left}px`, top: `${top}px`, width: `${ref.width}px`, height: '3px' });
        } else {
            const x = prev && next ? (prev.right + next.left) / 2 : next ? next.left - 3 : prev.right + 3;
            const left = Math.max(0, Math.min(innerWidth - 3, x - 1.5));
            Object.assign(line.style, { left: `${left}px`, top: `${ref.top}px`, width: '3px', height: `${ref.height}px` });
        }
        line.hidden = false;
    }

    function autoScroll() {
        const speed = pointer.y < EDGE ? -Math.ceil((EDGE - pointer.y) / 4) : pointer.y > innerHeight - EDGE ? Math.ceil((pointer.y - innerHeight + EDGE) / 4) : 0;
        clearInterval(scrollTimer);
        scrollTimer = speed ? setInterval(() => { scrollBy(0, speed); update(); }, 16) : 0;
    }

    function onKey(ev) {
        if (ev.key !== 'Escape') return;
        ev.preventDefault();
        ev.stopPropagation(); // the editor would deselect
        finish(false);
    }

    function finish(drop) {
        document.removeEventListener('pointermove', onMove);
        document.removeEventListener('pointerup', onUp);
        document.removeEventListener('pointercancel', onCancel);
        document.removeEventListener('keydown', onKey, true);
        clearInterval(scrollTimer);
        if (!active) return;
        const t = drop ? target : null;
        document.documentElement.classList.remove('ve-admin-dragmode', 've-admin-nodrop');
        node.classList.remove('ve-admin-drag-source');
        main.querySelectorAll('[data-ve-admin-empty]').forEach(c => c.removeAttribute('data-ve-admin-empty'));
        marked?.removeAttribute('data-ve-admin-droptarget');
        ghost.remove(); line.remove(); box.remove();
        onEnd?.();
        if (t) move(node, t.parent, t.index).catch(() => {});
    }

    const onUp = ev => { if (ev.pointerId === pid) finish(true); };
    const onCancel = ev => { if (ev.pointerId === pid) finish(false); };
    document.addEventListener('pointermove', onMove);
    document.addEventListener('pointerup', onUp);
    document.addEventListener('pointercancel', onCancel);
    document.addEventListener('keydown', onKey, true);
}
