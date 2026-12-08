/* Visual Editor: edit-in-place layer. Loaded only for a logged-in owner (admin/bootstrap.php).
   Finds items through data-ve-id / data-ve-type; all editor UI is namespaced ve-admin-*. */

import { api, config, el, icon, iconButton, fromHTML, toast, confirmDialog } from './js/util.js';
import { openTray } from './js/tray.js';
import { openPagePanel } from './js/page.js';
import { openItemStyle, openSitePanel } from './js/style.js';
import { openLayers, childItems } from './js/layers.js';
import { startDrag } from './js/dragmove.js';
import { mediaPicker, mediaSettings } from './js/mediapick.js';
import { reusables, reusableName, loadReusables, saveForm, openManage } from './js/reusable.js';

const html = document.documentElement;
const main = document.querySelector('.ve-main') || document.body;
const pageId = Number(document.body.dataset.vePage) || 0;
const STORE_KEY = 've-admin-editing';
const LABEL = { section: 'section', row: 'row', col: 'column', heading: 'heading', text: 'text', button: 'button', image: 'image', video: 'video', menu: 'menu', brand: 'logo & site name' };
// Where items live: the page, and a header / footer built from blocks (kept on their own pages, shown on every page).
const ROOTS = '.ve-main, [data-ve-region]';
const inRoot = n => n?.closest?.(ROOTS) || null;
const rootOf = n => inRoot(n) || main;
const roots = () => [...document.querySelectorAll(ROOTS)];
const CONTAINERS = ['section', 'row', 'col'];
const PLAIN = (() => { const d = document.createElement('div'); d.contentEditable = 'plaintext-only'; return d.contentEditable === 'plaintext-only'; })();

let editing = false;
let selected = null;
let components = [];

const find = id => document.querySelector(`[data-ve-id="${CSS.escape(String(id))}"]`);
const label = node => LABEL[node?.dataset.veType] || node?.dataset.veType || 'item';
const store = (k, v) => { try { localStorage.setItem(k, v); } catch {} };
const stored = k => { try { return localStorage.getItem(k); } catch { return null; } };

/* ---------- save queue: one change at a time, in order ---------- */

let chain = Promise.resolve();
let pending = 0;
const stateEl = el('span.ve-admin-save-state', { 'aria-live': 'polite' });

function queue(task) {
    pending++;
    stateEl.textContent = 'Saving…';
    stateEl.dataset.state = 'busy';
    const run = chain.then(task).then(r => { if (r?.synced) applySynced(r.synced); return r; });
    chain = run.catch(() => {}).finally(() => {
        if (--pending === 0) {
            stateEl.replaceChildren(icon('check'), 'Saved');
            stateEl.dataset.state = 'ok';
        }
    });
    return run.catch(e => { toast(e.message, 'error'); stateEl.textContent = 'Not saved'; stateEl.dataset.state = 'error'; throw e; });
}

/** The other copies of a reusable component on this page, re-rendered by the server after a change in one copy. */
function applySynced(list) {
    for (const { id, html: markup } of list) {
        const node = find(id);
        if (node) replaceItem(node, markup);
    }
}

window.addEventListener('beforeunload', e => { if (pending) { e.preventDefault(); e.returnValue = ''; } });

/* ---------- floating bar ---------- */

const toggleBtn = el('button.ve-admin-btn.ve-admin-toggle', { type: 'button', 'aria-pressed': 'false', title: 'Show or hide the editor', onclick: () => setEditing(!editing) },
    el('span.ve-admin-switch'), el('span', {}, 'Edit'));
const addBtn = el('button.ve-admin-btn', { type: 'button', onclick: e => openAddMenu(e.currentTarget) }, icon('plus'), el('span', {}, 'Add'));
const bar = el('div.ve-admin-ui.ve-admin-bar', { role: 'toolbar', 'aria-label': 'Editor' },
    toggleBtn,
    el('div.ve-admin-bar-tools', {},
        addBtn,
        el('button.ve-admin-btn', { type: 'button', title: 'The page as a tree of items: select, drag to reorder', onclick: toggleLayers }, icon('layers'), el('span', {}, 'Layers')),
        el('button.ve-admin-btn', { type: 'button', onclick: () => openTray() }, icon('image'), el('span', {}, 'Media')),
        el('button.ve-admin-btn', { type: 'button', onclick: () => openPagePanel(pageId) }, icon('page'), el('span', {}, 'Page')),
        el('button.ve-admin-btn', { type: 'button', title: 'Whole site: colours, typography, header and menu style, navigation, header and footer', onclick: () => openSitePanel(pageId) }, icon('site'), el('span', {}, 'Site')),
        stateEl,
    ),
    config.update && el('a.ve-admin-btn.ve-admin-update-link', { href: config.update.url,
        title: config.update.state === 'update' ? 'New editor code was uploaded: apply its database changes' : 'The database is newer than the editor code on this server' },
        el('span', {}, config.update.state === 'update' ? 'Update' : 'Version mismatch')),
    iconButton('logout', `Log out (${config.user})`, logout),
);

function logout() {
    const form = el('form', { method: 'post', action: config.logout, hidden: true }, el('input', { type: 'hidden', name: 'csrf', value: config.csrf }));
    document.body.append(form);
    form.submit();
}

/* ---------- edit mode ---------- */

function setEditing(on) {
    editing = on;
    html.classList.toggle('ve-admin-editing', on);
    toggleBtn.setAttribute('aria-pressed', String(on));
    store(STORE_KEY, on ? '1' : '0');
    if (on) {
        document.execCommand('defaultParagraphSeparator', false, 'p');
        roots().forEach(r => { enhance(r); reveal(r); });
        enhanceChrome();
        refreshSlots();
    } else {
        document.activeElement?.blur?.();
        select(null);
        closeMenu();
        roots().forEach(teardown);
        teardownChrome();
        refreshSite(); // parallax and autoplay resume
    }
}

/** Make text editable inside a scope (a newly inserted item or the whole page). */
function enhance(scope) {
    const items = scope.matches?.('[data-ve-id]') ? [scope, ...scope.querySelectorAll('[data-ve-id]')] : [...scope.querySelectorAll('[data-ve-id]')];
    for (const item of items) {
        const type = item.dataset.veType;
        if (type === 'heading') editable(item, 'text', true, 'Heading');
        if (type === 'text') editable(item, 'html', false, 'Write something…');
        if (type === 'button') { const l = item.querySelector('.button__label'); if (l) editable(l, 'label', true, 'Button'); }
        if (type === 'image' || type === 'video') {
            let cap = item.querySelector(':scope > figcaption');
            if (!cap) {
                cap = el('figcaption.ve-admin-ghost');
                item.append(cap);
            }
            editable(cap, 'caption', true, 'Add a caption');
        }
    }
}

function editable(node, field, plain, placeholder) {
    node.contentEditable = plain && PLAIN ? 'plaintext-only' : 'true';
    node.dataset.veAdminField = field;
    node.dataset.veAdminPlaceholder = placeholder;
    node.spellcheck = true;
}

function teardown(scope) {
    scope.querySelectorAll('[data-ve-admin-field]').forEach(n => {
        n.removeAttribute('contenteditable');
        delete n.dataset.veAdminField;
        delete n.dataset.veAdminPlaceholder;
    });
    scope.querySelectorAll('figcaption.ve-admin-ghost').forEach(n => n.remove());
    scope.querySelectorAll('.ve-admin-slot').forEach(n => n.remove());
}

/** New or re-rendered items are not watched by site.js, so show their animated state at once. */
function reveal(scope) {
    [scope, ...scope.querySelectorAll('[class*="anim-"], .reveal-children')].forEach(n => { if (/\b(anim-|reveal-children)/.test(n.className)) n.classList.add('is-visible'); });
    refreshSite();
}

/** Tell the site's own script (site.js: sliders, parallax, reveal) that the page content changed. */
let refreshTimer = 0;
function refreshSite() {
    clearTimeout(refreshTimer); // one event for a burst of changes (a timer, not a frame: frames stop in background tabs)
    refreshTimer = setTimeout(() => document.dispatchEvent(new CustomEvent('ve:refresh')));
}

/* ---------- inline text: save on blur ---------- */

const fieldOf = t => t?.closest?.('[data-ve-admin-field]');
const valueOf = f => (f.dataset.veAdminField === 'html' ? f.innerHTML : f.textContent.replace(/\s+/g, ' ').trim());

/** Listen on the whole document, for targets inside the page or a header/footer built from blocks. */
const onItems = (type, fn) => document.addEventListener(type, e => { if (inRoot(e.target)) fn(e); });

onItems('focusin', e => {
    const f = fieldOf(e.target);
    if (f) f.dataset.veAdminOrig = valueOf(f);
});

onItems('focusout', e => {
    const f = fieldOf(e.target);
    if (!f || f.contains(e.relatedTarget)) return;
    const value = valueOf(f);
    if (value === f.dataset.veAdminOrig) return;
    const item = f.closest('[data-ve-id]');
    const field = f.dataset.veAdminField;
    f.dataset.veAdminOrig = value;
    if (field === 'caption') f.classList.toggle('ve-admin-ghost', value === '');
    queue(async () => {
        const data = await api('item.update', { body: { id: Number(item.dataset.veId), content: { [field]: value } } });
        // Rich text comes back cleaned; show the stored version unless the owner is typing again.
        if (field === 'html' && document.activeElement !== f) {
            const clean = fromHTML(data.html);
            if (clean && clean.innerHTML !== f.innerHTML) f.innerHTML = clean.innerHTML;
        }
        return data; // the queue swaps in other copies of a reusable component (data.synced)
    }).catch(() => {});
});

onItems('keydown', e => {
    const f = fieldOf(e.target);
    if (!f) return;
    if (e.key === 'Escape') { f.blur(); e.stopPropagation(); return; }
    if (e.key === 'Enter' && f.dataset.veAdminField !== 'html') { e.preventDefault(); f.blur(); }
});

onItems('paste', e => {
    const f = fieldOf(e.target);
    if (!f) return;
    e.preventDefault();
    let text = e.clipboardData.getData('text/plain');
    if (f.dataset.veAdminField !== 'html') text = text.replace(/\s+/g, ' ');
    document.execCommand('insertText', false, text);
});

/* ---------- site chrome: header and footer (outside .ve-main) ---------- */

// Header texts editable in place; the footer text has {year}/{site} placeholders, so it is edited in the Site panel.
const CHROME_FIELDS = { 'header.title': ['title', 'Site title'], 'header.tagline': ['tagline', 'Tagline'] };
const CHROME_SEL = 'header[data-ve-component="header"] [data-ve-field], [data-ve-type=brand] [data-ve-field]';

function enhanceChrome() {
    document.querySelectorAll(CHROME_SEL).forEach(n => {
        const f = CHROME_FIELDS[n.dataset.veField];
        if (!f) return;
        n.contentEditable = PLAIN ? 'plaintext-only' : 'true';
        n.dataset.veAdminChrome = f[0];
        n.dataset.veAdminPlaceholder = f[1];
        n.spellcheck = true;
    });
}

function teardownChrome() {
    document.querySelectorAll('[data-ve-admin-chrome]').forEach(n => {
        n.removeAttribute('contenteditable');
        delete n.dataset.veAdminChrome;
        delete n.dataset.veAdminPlaceholder;
    });
}

const chromeFieldOf = t => t?.closest?.('[data-ve-admin-chrome]');

document.addEventListener('focusin', e => {
    const f = chromeFieldOf(e.target);
    if (f) f.dataset.veAdminOrig = f.textContent.replace(/\s+/g, ' ').trim();
});

document.addEventListener('focusout', e => {
    const f = chromeFieldOf(e.target);
    if (!f) return;
    const value = f.textContent.replace(/\s+/g, ' ').trim();
    if (value === f.dataset.veAdminOrig) return;
    f.dataset.veAdminOrig = value;
    // The same text elsewhere (the header and Logo & site name items) shows it at once.
    document.querySelectorAll(`[data-ve-field="${CSS.escape(f.dataset.veField)}"]`).forEach(n => { if (n !== f) n.textContent = value; });
    queue(async () => {
        const r = await api('chrome.update', { body: { page: pageId, header: { [f.dataset.veAdminChrome]: value } } });
        // An emptied title falls back to the site name: show what the site shows.
        if (value === '') document.dispatchEvent(new CustomEvent('ve-admin:chrome', { detail: r.chrome }));
    }).catch(() => {});
});

document.addEventListener('keydown', e => {
    const f = chromeFieldOf(e.target);
    if (!f) return;
    if (e.key === 'Escape' || e.key === 'Enter') { e.preventDefault(); f.blur(); e.stopPropagation(); }
});

document.addEventListener('paste', e => {
    const f = chromeFieldOf(e.target);
    if (!f) return;
    e.preventDefault();
    document.execCommand('insertText', false, e.clipboardData.getData('text/plain').replace(/\s+/g, ' '));
});

// The title sits inside the home link: edit it instead of following the link.
document.addEventListener('click', e => {
    if (editing && chromeFieldOf(e.target)) e.preventDefault();
}, true);

/** Fresh header/footer HTML from the server (Site panel changes): swap it in. */
document.addEventListener('ve-admin:chrome', e => {
    const parts = [
        ['header', 'header[data-ve-component="header"], header[data-ve-region]', 'before'],
        ['footer', 'footer[data-ve-component="footer"], footer[data-ve-region]', 'after'],
    ];
    for (const [key, selector, where] of parts) {
        if (typeof e.detail?.[key] !== 'string') continue;
        const old = document.querySelector(selector);
        if (old?.contains(document.activeElement) && (chromeFieldOf(document.activeElement) || fieldOf(document.activeElement))) continue; // owner is typing there
        if (selected && old?.contains(selected)) select(null);
        const next = e.detail[key].trim() ? fromHTML(e.detail[key]) : null;
        if (old && next) old.replaceWith(next);
        else if (old) old.remove();
        else if (next) main[where](next);
        if (next?.matches('[data-ve-region]')) { reveal(next); if (editing) enhance(next); }
    }
    if (editing) { enhanceChrome(); refreshSlots(); }
});

/* ---------- selection ---------- */

const itembar = el('div.ve-admin-ui.ve-admin-itembar', { role: 'toolbar', 'aria-label': 'Item', hidden: true });

onItems('click', e => {
    if (!editing) return;
    if (e.target.closest('a')) e.preventDefault(); // edit link text instead of following it
    if (e.target.closest('.nav-switch, .hamburger')) e.preventDefault(); // a menu item's button does not open the menu
    select(e.target.closest('[data-ve-id]'));
});

onItems('dblclick', e => {
    if (!editing) return;
    const item = e.target.closest('[data-ve-type=image], [data-ve-type=video]');
    if (item && !e.target.closest('figcaption')) replaceMedia(item);
});

document.addEventListener('click', e => {
    // A target no longer in the page was editor UI that re-rendered on this click (a chip), not a click outside.
    if (editing && e.target.isConnected && !e.target.closest(`.ve-admin-ui, ${ROOTS}, dialog`)) select(null);
});

document.addEventListener('keydown', e => {
    if (e.key === 'Escape' && editing && !fieldOf(e.target) && !document.querySelector('.ve-admin-drawer, .ve-admin-dialog[open]')) {
        if (menu) closeMenu(); else select(null);
    }
});

let hovered = null;
document.addEventListener('mouseover', e => {
    const item = editing && inRoot(e.target) ? e.target.closest('[data-ve-id]') : null;
    if (item === hovered) return;
    hovered?.removeAttribute('data-ve-admin-hover');
    hovered = item;
    hovered?.setAttribute('data-ve-admin-hover', '');
});
document.documentElement.addEventListener('mouseleave', () => { hovered?.removeAttribute('data-ve-admin-hover'); hovered = null; });

function select(node) {
    if (selected && selected !== node) selected.removeAttribute('data-ve-admin-selected');
    selected = node && inRoot(node) ? node : null;
    selected?.setAttribute('data-ve-admin-selected', '');
    renderItembar();
    document.dispatchEvent(new CustomEvent('ve-admin:select', { detail: selected }));
}

function formatButton(text, title, run) {
    // mousedown keeps the text selection inside the editable field
    return el('button.ve-admin-btn.ve-admin-icon-btn.ve-admin-fmt', { type: 'button', title, 'aria-label': title, onmousedown: e => { e.preventDefault(); run(); } }, text);
}

function renderItembar() {
    if (!menu || menu._keepFor !== selected?.dataset.veId) closeMenu(); // the quick settings stay while their item re-renders
    if (!selected) { itembar.hidden = true; return; }
    const type = selected.dataset.veType;
    const parent = selected.parentElement.closest('[data-ve-id]');
    itembar.replaceChildren(...[
        itembarLabel(selected),
        el('button.ve-admin-btn.ve-admin-icon-btn.ve-admin-grip', {
            type: 'button', title: 'Drag to move', 'aria-label': 'Drag to move (or use the arrows next to it)',
            onpointerdown: e => startDrag(e, selected, { main: rootOf(selected), move: moveItem, onStart: () => { itembar.hidden = true; }, onEnd: renderItembar }),
        }, icon('grip')),
        moveButtons(selected),
        parent ? iconButton('up', `Select the ${label(parent)} around it`, () => select(parent)) : null,
        type === 'text' ? [
            el('span.ve-admin-sep'),
            formatButton(el('b', {}, 'B'), 'Bold', () => document.execCommand('bold')),
            formatButton(el('i', {}, 'I'), 'Italic', () => document.execCommand('italic')),
            formatButton(icon('link'), 'Link', addLink),
        ] : null,
        el('span.ve-admin-sep'),
        type === 'image' || type === 'video'
            ? el('button.ve-admin-btn', { type: 'button', onclick: () => replaceMedia(selected) }, icon(type), el('span', {}, 'Replace'))
            : null,
        type === 'image'
            ? el('button.ve-admin-btn', { type: 'button', title: 'Describe the image for screen readers and search engines', onclick: e => openAltEditor(e.currentTarget) }, 'Alt')
            : null,
        type === 'button'
            ? el('button.ve-admin-btn', { type: 'button', title: 'Where the button leads', onclick: e => openLinkEditor(e.currentTarget) }, icon('link'), el('span', {}, 'Link'))
            : null,
        type === 'menu'
            ? el('button.ve-admin-btn', { type: 'button', title: 'Which links it shows (edit the links in Site › Navigation)', onclick: e => openMenuChooser(e.currentTarget) }, icon('link'), el('span', {}, MENU_NAMES[selected.dataset.veMenu] || 'Menu'))
            : null,
        el('button.ve-admin-btn', { type: 'button', title: 'Style: colours, layout, animation', onclick: () => openStyle(selected) }, icon('style'), el('span', {}, 'Style')),
        iconButton('plus', 'Add after this', e => openAddMenu(e.currentTarget)),
        reusableButton(selected),
        iconButton('copy', 'Duplicate', duplicateSelected),
        iconButton('trash', 'Delete', deleteSelected, 've-admin-danger'),
    ].flat().filter(Boolean));
    itembar.hidden = false;
    positionItembar();
}

/** The item's type; for a copy of a reusable component also its name, inside one "in <name>" (edits reach every copy). */
function itembarLabel(node) {
    const copy = node.closest('[data-ve-instance]');
    if (!copy) return el('span.ve-admin-itembar-label', {}, label(node));
    const name = reusableName(copy.dataset.veInstance);
    return el('span.ve-admin-itembar-label.ve-admin-itembar-reusable', { title: `Part of the reusable component “${name}”: changes here reach every copy` },
        icon('component'), copy === node ? `${label(node)} · ${name}` : `${label(node)} in ${name}`);
}

/** Save as reusable (plain items outside any copy) or Unlink (the root of a copy). */
function reusableButton(node) {
    if (node.dataset.veInstance) return iconButton('unlink', 'Unlink: make this copy independent of the reusable component', unlinkSelected);
    if (node.closest('[data-ve-instance]') || node.querySelector('[data-ve-instance]')) return null;
    return iconButton('component', 'Save as reusable component', e => openSaveReusable(e.currentTarget));
}

function openSaveReusable(anchor) {
    if (menu && menuAnchor === anchor) { closeMenu(); return; }
    const node = selected;
    const id = Number(node.dataset.veId);
    openPopover(anchor, saveForm({
        type: label(node),
        onSave: name => queue(() => api('component.save', { body: { id, name } })).then(r => {
            closeMenu();
            const current = find(id);
            if (current) { replaceItem(current, r.html); select(find(id)); }
            loadReusables().then(() => { refreshSlots(); if (selected) renderItembar(); }); // the bar shows the name
            toast(`Saved “${r.component.name}”. Add copies from the Add menu.`);
        }, () => {}),
        onCancel: () => closeMenu(),
    }), 've-admin-save-menu');
}

function unlinkSelected() {
    const node = selected;
    const name = reusableName(node.dataset.veInstance);
    queue(() => api('item.unlink', { body: { id: Number(node.dataset.veId) } })).then(r => {
        replaceItem(node, r.html);
        loadReusables();
        toast(`Unlinked: changes to “${name}” no longer reach this copy.`);
    }, () => {});
}

function placeReusable(c) {
    const ref = selected ? Number(selected.dataset.veId) : null;
    queue(() => api('component.place', { body: { page_id: pageId, ref_id: ref, component_id: c.id } }))
        .then(placed => { insertPlaced(placed); loadReusables(); }, () => {});
}

/** Move earlier / later among its siblings (left / right for columns side by side). */
function moveButtons(node) {
    const root = rootOf(node);
    const box = node.parentElement.closest('[data-ve-id]') || root;
    const sibs = childItems(box);
    const i = sibs.indexOf(node);
    const across = node.dataset.veType === 'col' && sibs.length > 1
        && Math.abs(sibs[1].getBoundingClientRect().top - sibs[0].getBoundingClientRect().top) < sibs[0].offsetHeight / 2;
    const button = (dir, at) => {
        const b = iconButton(across ? (dir < 0 ? 'chevleft' : 'chevright') : (dir < 0 ? 'chevup' : 'chevdown'),
            across ? (dir < 0 ? 'Move left' : 'Move right') : (dir < 0 ? 'Move up' : 'Move down'),
            () => moveItem(node, box === root ? null : box, at).catch(() => {}));
        b.disabled = at < 0 || at >= sibs.length;
        return b;
    };
    return [button(-1, i - 1), button(1, i + 1)];
}

function positionItembar() {
    if (!selected || itembar.hidden) return;
    if (!selected.isConnected) { select(null); return; }
    const r = selected.getBoundingClientRect();
    const h = itembar.offsetHeight;
    const w = itembar.offsetWidth;
    let top = r.top - h - 6;
    if (top < 8) top = Math.max(8, Math.min(r.top + 6, innerHeight - h - 70));
    const left = Math.max(8, Math.min(r.left, innerWidth - w - 8));
    itembar.style.transform = `translate(${Math.round(left)}px, ${Math.round(top)}px)`;
}

let raf = 0;
const schedule = () => { cancelAnimationFrame(raf); raf = requestAnimationFrame(() => { positionItembar(); positionMenu(); }); };
addEventListener('scroll', schedule, { passive: true, capture: true });
addEventListener('resize', schedule, { passive: true });
new ResizeObserver(schedule).observe(main);

function addLink() {
    const sel = getSelection();
    if (!sel.rangeCount || sel.isCollapsed || !fieldOf(sel.anchorNode?.parentElement)) {
        toast('Select some text first, then add the link.');
        return;
    }
    const range = sel.getRangeAt(0);
    const url = prompt('Link address (leave empty to remove the link)', 'https://');
    sel.removeAllRanges();
    sel.addRange(range);
    if (url === null) return;
    if (url.trim() === '' || url.trim() === 'https://') document.execCommand('unlink');
    else document.execCommand('createLink', false, url.trim());
}

/* ---------- structure: add, duplicate, delete, replace media ---------- */

function insertPlaced({ html: markup, parent_id, after_id }) {
    const node = fromHTML(markup);
    const after = after_id ? find(after_id) : null;
    if (after) after.after(node);
    else (parent_id ? find(parent_id) : main)?.prepend(node);
    reveal(node);
    if (editing) enhance(node);
    select(node);
    node.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
}

function replaceItem(old, markup) {
    const node = fromHTML(markup);
    const wasSelected = selected === old;
    old.replaceWith(node);
    reveal(node);
    if (editing) enhance(node);
    if (wasSelected) select(node);
}

function addComponent(c) {
    const ref = selected ? Number(selected.dataset.veId) : null;
    queue(() => api('item.add', { body: { page_id: pageId, ref_id: ref, component: c.id } })).then(insertPlaced, () => {});
}

function duplicateSelected() {
    const id = Number(selected.dataset.veId);
    queue(() => api('item.duplicate', { body: { id } })).then(p => { insertPlaced(p); if (find(p.id)?.dataset.veInstance) loadReusables(); }, () => {});
}

async function deleteSelected() {
    const node = selected;
    const hasChildren = CONTAINERS.includes(node.dataset.veType) && node.querySelector('[data-ve-id]');
    const ok = await confirmDialog({
        title: `Delete this ${label(node)}?`,
        text: (hasChildren ? 'Everything inside it is deleted too. ' : '') + 'This cannot be undone.',
    });
    if (!ok) return;
    queue(() => api('item.delete', { body: { id: Number(node.dataset.veId) } })).then(() => {
        if (selected === node) select(null);
        node.remove();
        refreshSite();
        if (node.dataset.veInstance) loadReusables();
        toast(`Deleted the ${label(node)}`);
    }, () => {});
}

function replaceMedia(item) {
    const kind = item.dataset.veType;
    select(item);
    openTray({
        pick: kind,
        onPick: m => queue(() => api('item.update', { body: { id: Number(item.dataset.veId), content: { media_id: m.id } } }))
            .then(data => replaceItem(item, data.html), () => {}),
    });
}

/**
 * Move an item to position index among the children of parent (null = the page),
 * counted without the item. The server checks and saves; then the page moves the
 * element (children render directly inside their container).
 */
function moveItem(node, parent, index) {
    const id = Number(node.dataset.veId);
    const root = rootOf(node);
    return queue(() => api('item.move', { body: { id, parent_id: parent ? Number(parent.dataset.veId) : null, index } })).then(() => {
        const box = parent || root;
        const sibs = childItems(box).filter(n => n !== node);
        if (sibs[index]) sibs[index].before(node);
        else if (sibs.length) sibs.at(-1).after(node);
        else box.append(node);
        select(node);
        schedule();
        refreshSite();
    });
}

/* ---------- layers panel ---------- */

let layers = null;
function toggleLayers() {
    if (layers?.box.isConnected) { layers.close(); layers = null; return; }
    layers = openLayers({ main, selected: () => selected, select, move: moveItem });
}

/* ---------- empty containers and media placeholders (editor only) ----------
   An empty section or column shows "Image or video" (the uploaded media in a
   dropdown; the pick fills the container) and "Add…"; an empty row offers a
   column; an image or video without a file offers to choose one. The slots are
   editor UI inside the page (.ve-admin-ui), never saved. */

const CONTAINER_SEL = '[data-ve-type=section], [data-ve-type=row], [data-ve-type=col]';

function slotButton(iconName, text, onclick, primary = false) {
    return el('button.ve-admin-btn' + (primary ? '.ve-admin-btn-primary' : ''), {
        type: 'button',
        onclick: e => { e.stopPropagation(); onclick(e.currentTarget); }, // not a click on the container
    }, icon(iconName), el('span', {}, text));
}

function containerSlot(c) {
    const slot = el('div.ve-admin-ui.ve-admin-slot');
    if (c.dataset.veType === 'row') {
        slot.append(slotButton('plus', 'Add a column', () => addInto(c, 'column')));
    } else {
        slot.append(
            slotButton('image', 'Image or video', b => openPicker(b, { onPick: m => addInto(c, m.kind, m) }), true),
            slotButton('plus', 'Add…', b => { select(c); openAddMenu(b); }),
        );
    }
    return slot;
}

function placeholderSlot(item) {
    const kind = item.dataset.veType;
    return el('div.ve-admin-ui.ve-admin-slot.ve-admin-slot-media', {},
        slotButton(kind, kind === 'video' ? 'Choose video' : 'Choose image', b => openPicker(b, { kind, onPick: m => fillMedia(item, m) }), true));
}

/** Keep the slots in step with the page: add them to empty containers, drop them once something is inside. */
function refreshSlots() {
    if (!editing) return;
    const all = sel => roots().flatMap(r => [...r.querySelectorAll(sel)]);
    for (const c of all(CONTAINER_SEL)) {
        const slot = c.querySelector(':scope > .ve-admin-slot');
        const empty = !childItems(c).length;
        if (empty && !slot) c.append(containerSlot(c));
        else if (!empty && slot) slot.remove();
    }
    for (const copy of all('[data-ve-instance]')) {
        const name = reusableName(copy.dataset.veInstance);
        if (copy.dataset.veAdminName !== name) copy.dataset.veAdminName = name;
    }
    for (const ph of all('[data-ve-type=image] .ve-placeholder, [data-ve-type=video] .ve-placeholder')) {
        if (!ph.querySelector('.ve-admin-slot')) ph.append(placeholderSlot(ph.closest('[data-ve-id]')));
    }
}
// The whole body: the header and footer regions are outside .ve-main (and get replaced by Site panel changes).
new MutationObserver(() => { cancelAnimationFrame(refreshSlots.raf); refreshSlots.raf = requestAnimationFrame(refreshSlots); })
    .observe(document.body, { childList: true, subtree: true });

function openPicker(anchor, { kind = null, onPick }) {
    openPopover(anchor, mediaPicker({
        kind,
        onPick: m => { closeMenu(); onPick(m); },
        onTray: () => { closeMenu(); openTray({ pick: kind || undefined, onPick }); },
    }), 've-admin-pick-menu');
}

/** Add a preset inside container c (a media preset filled with m). */
function addInto(c, component, m = null) {
    queue(() => api('item.add', { body: { page_id: pageId, ref_id: Number(c.dataset.veId), component, media_id: m?.id } }))
        .then(placed => {
            insertPlaced(placed);
            if (m) openMediaSettings(find(placed.id));
        }, () => {});
}

/** Put a file into an image or video placeholder item. */
function fillMedia(item, m) {
    queue(() => api('item.update', { body: { id: Number(item.dataset.veId), content: { media_id: m.id } } }))
        .then(data => {
            replaceItem(item, data.html);
            const node = find(item.dataset.veId);
            select(node);
            openMediaSettings(node);
        }, () => {});
}

/** The quick settings popover (width, ratio, animation) under the item bar of a placed image or video. */
async function openMediaSettings(node) {
    if (!node) return;
    const id = Number(node.dataset.veId);
    let item;
    try { item = (await api('item.get', { params: { id } })).item; } catch (e) { toast(e.message, 'error'); return; }
    const body = await mediaSettings({
        item,
        onChange: classes => queue(() => api('item.style', { body: { id, classes } })).then(r => {
            const current = find(id);
            const anim = c => c.split(/\s+/).filter(x => /^(anim|delay)-/.test(x)).join(' ');
            const replay = anim(r.item.classes) !== anim(current?.className || '');
            if (current) { replaceItem(current, r.html); if (replay) previewAnimation(find(id)); }
            if (menu) positionMenu();
            return r.item.classes;
        }),
        onMore: () => { closeMenu(); openStyle(find(id)); },
        onDone: () => closeMenu(),
    });
    if (selected !== find(id)) return; // the owner moved on
    openPopover(itembar, body, 've-admin-quick-menu');
    menu._keepFor = String(id);
}

/* ---------- style panel ---------- */

function openStyle(item) {
    const id = Number(item.dataset.veId);
    openItemStyle(id, {
        run: queue,
        rendered: (markup, group) => {
            const current = find(id);
            if (!current) return;
            const keep = selected === current;
            replaceItem(current, markup);
            if (keep) select(find(id));
            if (group && (group.id === 'animation' || group.id === 'delay')) previewAnimation(find(id));
        },
        preview: () => previewAnimation(find(id)),
    });
}

/** Replay an item's entrance animation (edit mode normally shows items fully visible). */
function previewAnimation(node) {
    if (!node || !/\b(anim-|reveal-children)/.test(node.className)) return;
    node.classList.add('ve-admin-anim-preview');
    node.classList.remove('is-visible');
    void node.offsetWidth; // restart the transition
    requestAnimationFrame(() => requestAnimationFrame(() => node.classList.add('is-visible')));
    clearTimeout(node._veAdminAnim);
    node._veAdminAnim = setTimeout(() => node.classList.remove('ve-admin-anim-preview'), 2500);
}

/* ---------- add menu (component library) ---------- */

let menu = null;
let menuAnchor = null;

function openAddMenu(anchor) {
    if (menu && menuAnchor === anchor) { closeMenu(); return; }
    closeMenu();
    menuAnchor = anchor;
    const where = selected ? `Adds next to the selected ${label(selected)}` : 'Adds a section at the end of the page';
    menu = el('div.ve-admin-ui.ve-admin-menu', { role: 'menu' },
        el('p.ve-admin-menu-hint', {}, where),
        components.map(c => {
            const allowed = selected || c.type === 'section';
            return el('button.ve-admin-menu-item', {
                type: 'button', role: 'menuitem', disabled: !allowed,
                title: allowed ? null : 'Select an item on the page first',
                onclick: () => { closeMenu(); addComponent(c); },
            }, icon(c.type === 'video' ? 'video' : c.type === 'image' ? 'image' : 'plus'), c.label);
        }),
        selected ? null : el('p.ve-admin-menu-hint', {}, 'Select an item to add headings, text or media next to it.'),
        el('p.ve-admin-menu-hint.ve-admin-menu-title', {}, 'Reusable components'),
        reusables().length ? reusables().map(c => {
            const allowed = selected || c.type === 'section';
            return el('button.ve-admin-menu-item', {
                type: 'button', role: 'menuitem', disabled: !allowed,
                title: allowed ? `A linked copy: editing any copy changes all of them` : 'Select an item on the page first',
                onclick: () => { closeMenu(); placeReusable(c); },
            }, icon('component'), c.name);
        }) : el('p.ve-admin-menu-hint', {}, 'None yet: select an item and choose “Save as reusable” in its bar.'),
        el('button.ve-admin-menu-item', { type: 'button', role: 'menuitem', onclick: () => { closeMenu(); openManage(); } }, icon('style'), 'Manage reusable components…'),
    );
    document.body.append(menu);
    positionMenu();
    menu.querySelector('button:not([disabled])')?.focus();
}

/** Small popover to edit an image's alt text. Saves on Enter or when it closes. */
function openAltEditor(anchor) {
    if (menu && menuAnchor === anchor) { closeMenu(); return; }
    closeMenu();
    const item = selected;
    const current = item.querySelector('img')?.getAttribute('alt') ?? '';
    const input = el('input.ve-admin-alt-input', { type: 'text', value: current, maxlength: 255, placeholder: 'e.g. Red chair in a sunny studio', 'aria-label': 'Alt text' });
    const save = () => {
        const value = input.value.trim();
        if (value === current) return;
        queue(() => api('item.update', { body: { id: Number(item.dataset.veId), content: { alt: value } } }))
            .then(data => { if (item.isConnected) replaceItem(item, data.html); }, () => {});
    };
    menuAnchor = anchor;
    menu = el('form.ve-admin-ui.ve-admin-menu.ve-admin-alt', {
        onsubmit: e => { e.preventDefault(); closeMenu(); },
    },
        el('label.ve-admin-menu-hint', {}, 'Alt text: what the image shows, for screen readers and search engines. Leave empty to use the text saved with the file.'),
        input,
    );
    menu._onclose = save;
    input.addEventListener('keydown', e => {
        if (e.key !== 'Escape') return;
        e.stopPropagation();
        menu._onclose = null; // Escape cancels
        closeMenu();
    });
    document.body.append(menu);
    positionMenu();
    input.focus();
    input.select();
}

/** Popover for a Button item's link: a page (optionally a section on it), a web address or an anchor. Saves with the button. */
/* ---------- menu item: which links it shows ---------- */

const MENU_NAMES = { top: 'Top menu', footer: 'Footer menu', social: 'Social links' };

function openMenuChooser(anchor) {
    if (menu && menuAnchor === anchor) { closeMenu(); return; }
    const item = selected;
    const id = Number(item.dataset.veId);
    openPopover(anchor, [
        el('p.ve-admin-menu-hint', {}, 'Show these links (edit them in Site › Navigation):'),
        ...Object.entries(MENU_NAMES).map(([key, name]) => el('button.ve-admin-menu-item', {
            type: 'button', role: 'menuitemradio', 'aria-checked': String(item.dataset.veMenu === key),
            onclick: () => {
                closeMenu();
                if (item.dataset.veMenu === key) return;
                queue(() => api('item.update', { body: { id, content: { menu: key } } }))
                    .then(data => { const current = find(id); if (current) replaceItem(current, data.html); }, () => {});
            },
        }, icon(item.dataset.veMenu === key ? 'check' : 'link'), name)),
        el('button.ve-admin-menu-item', { type: 'button', onclick: () => { closeMenu(); openSitePanel(pageId, 'nav'); } }, icon('site'), 'Edit the links…'),
    ]);
}

async function openLinkEditor(anchor) {
    if (menu && menuAnchor === anchor) { closeMenu(); return; }
    closeMenu();
    const item = selected;
    const id = Number(item.dataset.veId);
    let content, pages;
    try {
        [content, pages] = await Promise.all([
            api('item.get', { params: { id } }).then(r => r.item.content),
            api('page.list').then(r => r.pages),
        ]);
    } catch (e) { toast(e.message, 'error'); return; }
    if (selected !== item) return;

    const link = content.link || { type: 'none' };
    const input = (value, attrs) => el('input.ve-admin-alt-input', { type: 'text', value: value || '', ...attrs });
    const type = el('select.ve-admin-select', { 'aria-label': 'Link to' },
        [['page', 'A page'], ['url', 'A web address'], ['anchor', 'A section on this page'], ['none', 'Nothing yet']]
            .map(([v, t]) => el('option', { value: v, selected: v === link.type }, t)));
    const page = el('select.ve-admin-select', { 'aria-label': 'Page' },
        pages.map(p => el('option', { value: p.id, selected: Number(p.id) === Number(link.page) }, p.title)));
    const pageAnchor = input(link.type === 'page' ? link.anchor : '', { placeholder: 'Section on that page (optional), e.g. contact', 'aria-label': 'Section on that page' });
    const url = input(link.url, { placeholder: 'https://example.com', 'aria-label': 'Web address' });
    const anchorInput = input(link.type === 'anchor' ? link.anchor : '', { placeholder: 'e.g. contact', 'aria-label': 'Section (anchor) on this page' });
    const newTab = el('input', { type: 'checkbox', checked: !!content.new_tab });
    const tabRow = el('label.ve-admin-check', {}, newTab, el('span', {}, 'Open in a new tab'));
    const parts = { page: [page, pageAnchor], url: [url], anchor: [anchorInput], none: [] };
    const fields = el('div.ve-admin-link-edit');
    const show = () => {
        fields.replaceChildren(...parts[type.value]);
        tabRow.hidden = type.value === 'anchor' || type.value === 'none';
        positionMenu();
    };
    type.addEventListener('change', show);

    const save = el('button.ve-admin-btn.ve-admin-btn-primary', { type: 'submit' }, 'Save');
    menuAnchor = anchor;
    menu = el('form.ve-admin-ui.ve-admin-menu.ve-admin-alt', {
        onsubmit: e => {
            e.preventDefault();
            const t = type.value;
            const clean = v => v.value.trim().replace(/^#/, '');
            const next = t === 'page' ? { type: t, page: Number(page.value), ...(clean(pageAnchor) ? { anchor: clean(pageAnchor) } : {}) }
                : t === 'url' ? { type: t, url: url.value.trim() }
                : t === 'anchor' ? { type: t, anchor: clean(anchorInput) }
                : null;
            save.disabled = true;
            queue(() => api('item.update', { body: { id, content: { link: next, new_tab: newTab.checked && !tabRow.hidden } } }))
                .then(data => { closeMenu(); if (item.isConnected) replaceItem(item, data.html); toast('Saved'); },
                    () => { save.disabled = false; }); // the error toast comes from the queue; keep the popover open
        },
    },
        el('label.ve-admin-menu-hint', {}, 'Where the button leads'),
        type, fields, tabRow,
        el('div.ve-admin-row', {}, save, el('button.ve-admin-btn', { type: 'button', onclick: () => closeMenu() }, 'Cancel')),
    );
    menu.addEventListener('keydown', e => { if (e.key === 'Escape') { e.stopPropagation(); closeMenu(); } });
    document.body.append(menu);
    show();
    type.focus();
}

function positionMenu() {
    if (!menu || !menuAnchor) return;
    const r = menuAnchor.getBoundingClientRect();
    const h = menu.offsetHeight;
    const w = menu.offsetWidth;
    const below = r.bottom + 6 + h < innerHeight;
    const top = below ? r.bottom + 6 : Math.max(8, r.top - h - 6);
    const left = Math.max(8, Math.min(r.left, innerWidth - w - 8));
    menu.style.transform = `translate(${Math.round(left)}px, ${Math.round(top)}px)`;
}

/** Show content in the popover slot, under (or above) anchor. */
function openPopover(anchor, content, extra = '') {
    closeMenu();
    menuAnchor = anchor;
    menu = el('div.ve-admin-ui.ve-admin-menu' + (extra ? '.' + extra : ''), {}, content);
    menu.addEventListener('keydown', e => { if (e.key === 'Escape') { e.stopPropagation(); closeMenu(); } });
    document.body.append(menu);
    positionMenu();
    menu.querySelector('button:not([disabled])')?.focus({ preventScroll: true });
}

function closeMenu() {
    const m = menu;
    menu = menuAnchor = null;
    m?.remove();
    m?._onclose?.();
}

document.addEventListener('pointerdown', e => {
    if (menu && !menu.contains(e.target) && !menuAnchor?.contains(e.target)) closeMenu();
});

/* ---------- start ---------- */

document.body.append(bar, itembar);
api('components').then(d => { components = d.components; }).catch(e => toast(e.message, 'error'));
loadReusables().then(() => { refreshSlots(); if (selected) renderItembar(); });
document.addEventListener('ve-admin:reusables', () => { if (selected) renderItembar(); });
setEditing(stored(STORE_KEY) !== '0');
