/* Styling pickers (Phase 2). Everything here is built from site/styles.manifest.json,
   served by the API as style.config: groups -> chips, palette -> swatches, options -> chips. */

import { api, config, el, icon, toast, drawer } from './util.js';
import { renderNavigationTab, renderHeaderFooterTab, showChrome } from './chrome.js';
import { renderTypeTab } from './type.js';

let configPromise = null;
export function styleConfig(refresh = false) {
    if (refresh || !configPromise) configPromise = api('style.config').catch(e => { configPromise = null; throw e; });
    return configPromise;
}

/* ---------- building blocks ---------- */

/** A labelled section of the panel. */
export function section(title, ...children) {
    return el('section.ve-admin-style-section', {}, el('h3', {}, title), ...children);
}

/**
 * Chips for one manifest group. classes = Set of current classes.
 * Exclusive groups get a "None" chip (or the group's own 'none' label) and allow one pick; others toggle.
 */
export function groupChips(group, classes, onChange) {
    const own = group.classes.map(c => c.class);
    const pick = cls => {
        const next = new Set(classes);
        if (group.exclusive) {
            own.forEach(c => next.delete(c));
            if (cls) next.add(cls);
        } else if (next.has(cls)) next.delete(cls);
        else next.add(cls);
        onChange(next, group);
    };
    const chip = (text, cls, on) => el('button.ve-admin-chip', { type: 'button', 'aria-pressed': String(on), onclick: () => pick(cls) }, text);
    const chips = group.classes.map(c => chip(c.label, c.class, classes.has(c.class)));
    if (group.exclusive) chips.unshift(chip(group.none || 'None', null, !own.some(c => classes.has(c))));
    return el('div.ve-admin-chips', { role: 'group', 'aria-label': group.label }, chips);
}

/** Generic single-choice chips: choices = [{value, label}]. */
export function choiceChips(label, choices, current, onPick) {
    return el('div.ve-admin-chips', { role: 'group', 'aria-label': label }, choices.map(c =>
        el('button.ve-admin-chip', { type: 'button', 'aria-pressed': String(c.value === current), onclick: () => onPick(c.value) }, c.label)));
}

/** Chips for a token's choices; a value outside them (from an import) shows as a pressed "Custom" chip. */
function tokenChips(token, current, onPick) {
    const chips = choiceChips(token.label, token.choices, current, onPick);
    if (current && !token.choices.some(c => c.value === current)) {
        chips.append(el('button.ve-admin-chip', { type: 'button', 'aria-pressed': 'true', title: current, disabled: true }, `Custom (${current})`));
    }
    return chips;
}

/** Palette swatches; '' = none / default. */
export function swatches(label, palette, current, onPick, noneLabel = 'None') {
    const sw = (token, text) => el('button.ve-admin-swatch', {
        type: 'button', title: text, 'aria-label': `${label}: ${text}`, 'aria-pressed': String((current || '') === token),
        onclick: () => onPick(token),
    }, el('span', { style: token ? `background: var(--color-${token})` : null, class: token ? null : 've-admin-swatch-none' }));
    return el('div.ve-admin-swatches', { role: 'group', 'aria-label': label },
        sw('', noneLabel), palette.map(p => sw(p.token, p.label)));
}

/* ---------- item style panel ---------- */

const TYPE_LABEL = { section: 'section', row: 'row', col: 'column', heading: 'heading', text: 'text', button: 'button', image: 'image', video: 'video' };

/**
 * Open the style panel for an item.
 *   run(task)          the editor's save queue (one change at a time)
 *   rendered(html, g)  replace the item on the page with fresh HTML (g = group that changed)
 *   preview()          replay the item's animation
 */
export async function openItemStyle(id, { run, rendered, preview }) {
    const d = drawer('Style');
    d.box.classList.add('ve-admin-style-drawer');
    d.body.append(el('p.ve-admin-muted', {}, 'Loading…'));

    let cfg, item;
    try {
        [cfg, item] = await Promise.all([styleConfig(), api('item.get', { params: { id } }).then(r => r.item)]);
    } catch (e) {
        d.body.replaceChildren(el('p.ve-admin-error', {}, e.message));
        return;
    }
    d.setTitle(`Style: ${TYPE_LABEL[item.type] || item.type}`);

    const save = (patch, group) => run(() => api('item.style', { body: { id, ...patch } }))
        .then(r => { item = r.item; rendered(r.html, group); render(); }, () => render());

    const render = () => {
        const classes = new Set(item.classes.split(/\s+/).filter(Boolean));
        const groups = cfg.groups.filter(g => g.applies.includes(item.type));
        const parts = [];

        // Colours first: the most visible change.
        parts.push(section('Background', swatches('Background', cfg.palette, item.settings.bg, v => save({ settings: { bg: v } }))));
        parts.push(section(item.type === 'image' || item.type === 'video' ? 'Text colour (caption)' : 'Text colour',
            swatches('Text colour', cfg.palette, item.settings.color, v => save({ settings: { color: v } }), 'Default')));

        for (const g of groups) {
            const chips = groupChips(g, classes, (next, group) => save({ classes: [...next].join(' ') }, group));
            const extra = g.id === 'animation' && groups.some(x => x.id === 'animation') && [...classes].some(c => c.startsWith('anim-'))
                ? el('button.ve-admin-btn.ve-admin-play', { type: 'button', onclick: preview }, icon('play'), 'Play')
                : null;
            parts.push(section(g.label, chips, extra));
        }

        if (item.type === 'image') parts.push(focalSection());
        d.body.replaceChildren(...parts);
    };

    const focalSection = () => {
        if (!item.media) return section('Focal point', el('p.ve-admin-muted', {}, 'Choose an image first.'));
        const focal = (item.content.focal || '50% 50%').split(' ').map(parseFloat);
        const dot = el('span.ve-admin-focal-dot', { style: `left:${focal[0]}%;top:${focal[1]}%` });
        const img = el('img', { src: item.media.thumb || item.media.url, alt: '', draggable: 'false' });
        const box = el('button.ve-admin-focal', { type: 'button', 'aria-label': 'Click the part of the image that must stay visible' }, img, dot);
        box.addEventListener('click', e => {
            const r = img.getBoundingClientRect();
            const x = Math.round(Math.min(100, Math.max(0, (e.clientX - r.left) / r.width * 100)));
            const y = Math.round(Math.min(100, Math.max(0, (e.clientY - r.top) / r.height * 100)));
            setFocal(`${x}% ${y}%`);
        });
        const setFocal = value => run(() => api('item.update', { body: { id, content: { focal: value } } }))
            .then(r => { item.content.focal = value || undefined; rendered(r.html); render(); }, () => {});
        const cropped = item.classes.split(/\s+/).some(c => c === 'fit-cover');
        return section('Focal point',
            box,
            el('div.ve-admin-row', {},
                el('small.ve-admin-muted', {}, cropped ? 'Click the part that must stay visible when the image is cropped.' : 'Used when Fit is “Fill (cover)”.'),
                item.content.focal ? el('button.ve-admin-btn', { type: 'button', onclick: () => setFocal(null) }, 'Reset') : null),
        );
    };

    render();
    return d;
}

/* ---------- site (global) settings panel ---------- */

const darkNow = mode => mode === 'dark' || (mode === 'auto' && matchMedia('(prefers-color-scheme: dark)').matches);

/**
 * The Site panel: tabs for the global style (theme + component variants),
 * typography (js/type.js), the menus and the header & footer content (js/chrome.js).
 */
export function openSitePanel(pageId, tab = 'style') {
    const d = drawer('Site');
    const tabs = [['style', 'Style'], ['type', 'Typography'], ['nav', 'Navigation'], ['chrome', 'Header & footer']];
    const panel = el('div.ve-admin-tab-panel', { role: 'tabpanel' });
    const bar = el('div.ve-admin-tabs', { role: 'tablist', 'aria-label': 'Site settings' });
    const show = id => {
        bar.querySelectorAll('button').forEach(b => b.setAttribute('aria-selected', String(b.dataset.tab === id)));
        if (id === 'type') renderTypeTab(panel);
        else if (id === 'nav') renderNavigationTab(panel, pageId);
        else if (id === 'chrome') renderHeaderFooterTab(panel, pageId, () => openSitePanel(pageId, 'chrome'));
        else renderStyleTab(panel, pageId);
    };
    bar.append(...tabs.map(([id, label]) => el('button.ve-admin-tab', { type: 'button', role: 'tab', dataset: { tab: id }, onclick: () => show(id) }, label)));
    d.body.append(bar, panel, el('p.ve-admin-site-foot', {}, el('a', { href: config.backup }, 'Backups'), el('span.ve-admin-muted', {}, ': download all your content')));
    show(tab);
    return d;
}

async function renderStyleTab(box, pageId) {
    box.replaceChildren(el('p.ve-admin-muted', {}, 'Loading…'));
    let cfg;
    try { cfg = await styleConfig(true); } catch (e) { box.replaceChildren(el('p.ve-admin-error', {}, e.message)); return; }
    let theme = cfg.theme;
    const root = document.documentElement;

    const save = async patch => {
        try {
            const r = await api('theme.update', { body: patch });
            theme = r.theme;
            document.getElementById('ve-theme').textContent = r.css;
            root.dataset.theme = r.mode;
            cfg.palette.forEach(p => root.style.removeProperty(`--color-${p.token}`)); // drop live previews
            configPromise = Promise.resolve({ ...cfg, theme });
            toast('Saved');
        } catch (e) { toast(e.message, 'error'); }
        render();
    };

    const colorInput = (p, mode) => {
        const input = el('input', { type: 'color', value: theme.colors[p.token][mode], 'aria-label': `${p.label}${mode === 'dark' ? ' (dark mode)' : ''}` });
        // Live preview while dragging; save once the colour is chosen.
        input.addEventListener('input', () => { if ((mode === 'dark') === darkNow(theme.mode)) root.style.setProperty(`--color-${p.token}`, input.value); });
        input.addEventListener('change', () => save({ colors: { [p.token]: { [mode]: input.value } } }));
        return input;
    };

    /** One control per theme option: palette swatches for colours, chips for choices. */
    const optionControl = o => o.type === 'color'
        ? swatches(o.label, cfg.palette, theme.options[o.var] === 'transparent' ? '' : theme.options[o.var],
            v => save({ options: { [o.var]: v || 'transparent' } }), 'None (transparent)')
        : tokenChips(o, theme.options[o.var], v => save({ options: { [o.var]: v } })); // an imported value reads Custom

    /** Options without a group get a section each; grouped ones (e.g. Buttons) share one. */
    const optionSections = () => {
        const out = [], groups = new Map();
        for (const o of cfg.options) {
            if (!o.group) { out.push(section(o.label, optionControl(o))); continue; }
            if (!groups.has(o.group)) {
                groups.set(o.group, []);
                out.push(o.group); // placeholder, replaced below at the group's first position
            }
            groups.get(o.group).push(o);
        }
        return out.map(x => typeof x !== 'string' ? x : section(x,
            ...groups.get(x).map(o => el('div.ve-admin-option', {}, el('span.ve-admin-option-label', {}, o.label), optionControl(o))),
            x === 'Buttons' ? el('small.ve-admin-muted', {}, 'Used by every Button item. Outline buttons use the background colour for their text and border.') : null));
    };

    const render = () => {
        const hasDark = cfg.palette.some(p => p.dark);
        box.replaceChildren(
            section('Colour mode', choiceChips('Colour mode', [
                { value: 'auto', label: 'Follow the device' }, { value: 'light', label: 'Light' }, { value: 'dark', label: 'Dark' },
            ], theme.mode, v => save({ mode: v }))),
            section('Palette',
                el('div.ve-admin-palette', {},
                    hasDark ? el('div.ve-admin-palette-head', {}, el('span'), el('small.ve-admin-muted', {}, 'Light'), el('small.ve-admin-muted', {}, 'Dark')) : null,
                    cfg.palette.map(p => el('div.ve-admin-palette-row', {},
                        el('span', {}, p.label),
                        colorInput(p, 'light'),
                        p.dark ? colorInput(p, 'dark') : el('small.ve-admin-muted', { title: 'Same in both modes' }, '–'),
                    ))),
                el('small.ve-admin-muted', {}, 'Items and pages pick from these colours, so a change here restyles the whole site.')),
            ...optionSections(),
            ...(cfg.components || []).map(c => componentBlock(c, cfg.palette, pageId, next => {
                cfg.components = cfg.components.map(x => x.family === next.family ? next : x);
                configPromise = Promise.resolve({ ...cfg, theme });
            })),
        );
    };
    render();
}

/* ---------- component variants (header, menu button, navigation, footer) ---------- */

/**
 * Pickers for one installed component family, built only from what its
 * family.json / variant.json declare: the variant (when more than one is
 * installed), option groups and tokens of that variant.
 */
function componentBlock(comp, palette, pageId, onSaved) {
    const box = el('div.ve-admin-component');

    const save = async patch => {
        try {
            const r = await api('components.update', { body: { family: comp.family, page: pageId, ...patch } });
            comp = { ...comp, state: r.state };
            document.getElementById('ve-components').textContent = r.css;
            // The server re-renders header and footer (a variant may have its own template).
            showChrome(r.chrome);
            onSaved(comp);
            toast('Saved');
        } catch (e) { toast(e.message, 'error'); }
        render();
    };

    const render = () => {
        const { state } = comp;
        const active = x => x.variant === null || x.variant === state.variant;
        const classes = new Set(state.classes);
        const parts = [el('h2.ve-admin-component-title', {}, comp.label)];

        if (comp.variants.length > 1) {
            parts.push(section('Style', choiceChips(comp.label, comp.variants.map(v => ({ value: v.id, label: v.label })),
                state.variant, v => save({ variant: v }))));
        }
        for (const g of comp.groups.filter(active)) {
            const pick = next => save({ classes: [...next].join(' ') });
            // A group with a default always has one option on: chips without "None".
            const chips = g.default
                ? choiceChips(g.label, g.classes.map(c => ({ value: c.class, label: c.label })),
                    g.classes.find(c => classes.has(c.class))?.class,
                    v => { const next = new Set(classes); g.classes.forEach(c => next.delete(c.class)); next.add(v); pick(next); })
                : groupChips(g, classes, pick);
            parts.push(section(g.label, chips));
        }
        // Tokens without choices (free values: lengths, durations...) are set by an import only.
        for (const t of comp.tokens.filter(t => active(t) && t.editable)) {
            const current = state.tokens[t.var] || '';
            parts.push(section(t.label, t.type === 'color'
                ? swatches(t.label, palette, current, v => save({ tokens: { [t.var]: v || null } }), 'Default')
                : tokenChips(t, current || t.default, v => save({ tokens: { [t.var]: v === t.default ? null : v } }))));
        }
        box.replaceChildren(...parts);
    };
    render();
    return box;
}
