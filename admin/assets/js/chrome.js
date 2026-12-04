/* Site panel tabs for the site chrome (Phase 2b): Navigation (top menu,
   footer menu, social links) and Header & footer (logo, title, tagline,
   menu button text, footer text). Each change saves at once; the page's
   header and footer are re-rendered by the server and swapped in live
   through the 've-admin:chrome' event (editor.js). */

import { api, el, icon, iconButton, toast } from './util.js';
import { openTray } from './tray.js';

const TYPE_LABEL = { page: 'Page', url: 'Web address', anchor: 'Anchor on the page' };

/** Swap in fresh header/footer HTML (editor.js does the DOM work). */
export function showChrome(chrome) {
    if (chrome) document.dispatchEvent(new CustomEvent('ve-admin:chrome', { detail: chrome }));
}

let dataPromise = null;
function chromeData(refresh = false) {
    if (refresh || !dataPromise) dataPromise = api('chrome.get').then(r => r.data).catch(e => { dataPromise = null; throw e; });
    return dataPromise;
}

async function saveChrome(pageId, patch) {
    const r = await api('chrome.update', { body: { page: pageId, ...patch } });
    dataPromise = Promise.resolve(r.data);
    showChrome(r.chrome);
    return r.data;
}

const dis = (button, off) => { button.disabled = off; return button; };
const field = (label, control, hint) => el('label.ve-admin-field', {}, el('span', {}, label), control, hint ? el('small.ve-admin-muted', {}, hint) : null);
const select = (options, value, onchange, label) => el('select.ve-admin-select', { 'aria-label': label, onchange },
    options.map(o => el('option', { value: o.value, selected: String(o.value) === String(value) }, o.label)));

/* ---------- Navigation tab ---------- */

export async function renderNavigationTab(box, pageId) {
    box.replaceChildren(el('p.ve-admin-muted', {}, 'Loading…'));
    let data;
    try { data = await chromeData(true); } catch (e) { box.replaceChildren(el('p.ve-admin-error', {}, e.message)); return; }

    const pageOptions = data.pages.map(p => ({ value: p.id, label: p.title + (p.status === 'draft' ? ' (draft)' : '') }));
    const parts = [];

    if (!data.installed.includes('nav')) {
        parts.push(el('p.ve-admin-muted', {}, 'No navigation is installed on this site, so the top menu is not shown. The developer adds one with the setup tool.'));
    }
    parts.push(menuEditor('Top menu', 'top', data.nav.saved ? null : 'Until you change it, the top menu lists every published page.'));
    parts.push(menuEditor('Footer menu', 'footer', 'Small links at the bottom of every page, e.g. Imprint or Privacy.'));
    parts.push(socialEditor());
    box.replaceChildren(...parts);

    /** One menu: rows of links with reorder and remove; saves when every row is complete. */
    function menuEditor(title, key, hint) {
        let links = data.nav[key].map(l => ({ ...l }));
        const wrap = el('section.ve-admin-style-section');
        const note = el('small.ve-admin-muted');

        const complete = l => l.type === 'page' ? !!l.page : l.type === 'url' ? !!(l.url && l.label) : !!(l.anchor && l.label);
        const save = async () => {
            if (!links.every(complete)) { note.textContent = 'Fill in the highlighted link to save the menu.'; render(); return; }
            note.textContent = '';
            try {
                data = await saveChrome(pageId, { nav: { [key]: links } });
                links = data.nav[key].map(l => ({ ...l }));
                toast('Saved');
            } catch (e) { toast(e.message, 'error'); }
            render();
        };
        const move = (i, d) => { const j = i + d; if (j < 0 || j >= links.length) return; [links[i], links[j]] = [links[j], links[i]]; save(); };

        const row = (l, i) => {
            const set = (k, v) => { l[k] = v; save(); };
            const target = l.type === 'page'
                ? select(pageOptions, l.page, e => set('page', Number(e.target.value)), 'Page')
                : el('input', {
                    type: 'text', value: l.type === 'url' ? (l.url || '') : (l.anchor || ''),
                    placeholder: l.type === 'url' ? 'https://example.com' : 'contact', 'aria-label': l.type === 'url' ? 'Address' : 'Anchor',
                    onchange: e => set(l.type === 'url' ? 'url' : 'anchor', e.target.value.trim().replace(/^#/, '')),
                });
            const pageTitle = l.type === 'page' ? (data.pages.find(p => p.id === l.page)?.title || '') : '';
            return el('li.ve-admin-link-row', { 'data-incomplete': complete(l) ? null : 'true' },
                el('div.ve-admin-link-fields', {},
                    select(Object.entries(TYPE_LABEL).map(([value, label]) => ({ value, label })), l.type, e => {
                        const type = e.target.value;
                        links[i] = type === 'page' ? { type, page: data.pages[0]?.id } : { type, label: l.label || '' };
                        if (type === 'page') save(); else render();
                    }, 'Link type'),
                    target,
                    el('input', {
                        type: 'text', value: l.label || '', maxlength: 80, 'aria-label': 'Label',
                        placeholder: l.type === 'page' ? (pageTitle || 'Label') : 'Label',
                        onchange: e => set('label', e.target.value.trim()),
                    }),
                ),
                el('div.ve-admin-link-actions', {},
                    dis(iconButton('up', 'Move up', () => move(i, -1)), i === 0),
                    dis(iconButton('up', 'Move down', () => move(i, 1), 've-admin-flip'), i === links.length - 1),
                    iconButton('trash', 'Remove link', () => { links.splice(i, 1); save(); }),
                ),
            );
        };

        const render = () => wrap.replaceChildren(
            el('h3', {}, title),
            links.length ? el('ol.ve-admin-link-list', {}, links.map(row)) : el('p.ve-admin-muted', {}, 'No links.'),
            el('div.ve-admin-row', {},
                el('button.ve-admin-btn', { type: 'button', onclick: () => { links.push({ type: 'page', page: data.pages[0]?.id }); save(); } }, icon('plus'), 'Add link')),
            note,
            hint ? el('small.ve-admin-muted', {}, hint) : null,
        );
        render();
        return wrap;
    }

    function socialEditor() {
        let links = data.nav.social.map(l => ({ ...l }));
        const wrap = el('section.ve-admin-style-section');
        const note = el('small.ve-admin-muted');
        const networks = Object.entries(data.networks).map(([value, label]) => ({ value, label }));

        const save = async () => {
            if (!links.every(l => l.network && l.url)) { note.textContent = 'Enter the address of each social link to save.'; render(); return; }
            note.textContent = '';
            try {
                data = await saveChrome(pageId, { nav: { social: links } });
                links = data.nav.social.map(l => ({ ...l }));
                toast('Saved');
            } catch (e) { toast(e.message, 'error'); }
            render();
        };
        const move = (i, d) => { const j = i + d; if (j < 0 || j >= links.length) return; [links[i], links[j]] = [links[j], links[i]]; save(); };

        const render = () => wrap.replaceChildren(
            el('h3', {}, 'Social links'),
            links.length ? el('ol.ve-admin-link-list', {}, links.map((l, i) => el('li.ve-admin-link-row', { 'data-incomplete': l.url ? null : 'true' },
                el('div.ve-admin-link-fields', {},
                    select(networks, l.network, e => { l.network = e.target.value; save(); }, 'Network'),
                    el('input', {
                        type: l.network === 'email' ? 'email' : 'url', value: l.url || '', 'aria-label': 'Address',
                        placeholder: l.network === 'email' ? 'you@example.com' : 'https://…',
                        onchange: e => { l.url = e.target.value.trim(); save(); },
                    })),
                el('div.ve-admin-link-actions', {},
                    dis(iconButton('up', 'Move up', () => move(i, -1)), i === 0),
                    dis(iconButton('up', 'Move down', () => move(i, 1), 've-admin-flip'), i === links.length - 1),
                    iconButton('trash', 'Remove', () => { links.splice(i, 1); save(); }),
                ),
            ))) : el('p.ve-admin-muted', {}, 'No social links.'),
            el('div.ve-admin-row', {},
                el('button.ve-admin-btn', {
                    type: 'button',
                    onclick: () => {
                        const used = new Set(links.map(l => l.network));
                        links.push({ network: networks.find(n => !used.has(n.value))?.value || 'website', url: '' });
                        render();
                        wrap.querySelector('li:last-child input')?.focus();
                    },
                }, icon('plus'), 'Add social link')),
            note,
            el('small.ve-admin-muted', {}, 'Shown as icons in the footer.'),
        );
        render();
        return wrap;
    }
}

/* ---------- Header & footer tab ---------- */

/** reopen(): shows the Site panel again on this tab (the media tray replaces the drawer). */
export async function renderHeaderFooterTab(box, pageId, reopen = () => {}) {
    box.replaceChildren(el('p.ve-admin-muted', {}, 'Loading…'));
    let data;
    try { data = await chromeData(true); } catch (e) { box.replaceChildren(el('p.ve-admin-error', {}, e.message)); return; }

    const save = async patch => {
        try { data = await saveChrome(pageId, patch); toast('Saved'); } catch (e) { toast(e.message, 'error'); }
        render();
    };
    const text = (value, max, onchange, attrs = {}) => {
        const input = el('input', { type: 'text', value: value ?? '', maxlength: max, ...attrs });
        input.addEventListener('change', () => onchange(input.value));
        return input;
    };

    const render = () => {
        const h = data.header;
        const logoBox = el('div.ve-admin-og.ve-admin-logo-pick', {},
            data.logo ? el('img', { src: data.logo.url, alt: '' }) : el('div.ve-admin-og-empty.ve-admin-muted', {}, 'No logo'),
            el('div.ve-admin-og-actions', {},
                el('button.ve-admin-btn', {
                    type: 'button',
                    onclick: () => openTray({ pick: 'image', title: 'Choose the logo', onPick: async m => { await save({ header: { logo: m.id } }); reopen(); } }),
                }, data.logo ? 'Change' : 'Choose logo'),
                data.logo ? el('button.ve-admin-btn', { type: 'button', onclick: () => save({ header: { logo: null } }) }, 'Remove') : null,
            ));
        const showTitle = el('input', { type: 'checkbox', checked: h.show_title !== false });
        showTitle.addEventListener('change', () => save({ header: { show_title: showTitle.checked } }));
        // Template = the installed header/footer variant; Built from blocks = items edited on the page like any section.
        const layout = region => {
            const current = data[region].layout === 'custom' ? 'custom' : 'template';
            const name = `ve-admin-layout-${region}`;
            const option = (value, label) => {
                const input = el('input', { type: 'radio', name, value, checked: current === value });
                input.addEventListener('change', () => save({ [region]: { layout: value } }));
                return el('label.ve-admin-check', {}, input, el('span', {}, label));
            };
            return el('fieldset.ve-admin-field.ve-admin-layout', {},
                el('legend', {}, region === 'header' ? 'Header layout' : 'Footer layout'),
                el('div.ve-admin-row', {}, option('template', 'Template'), option('custom', 'Built from blocks')),
                el('small.ve-admin-muted', {}, current === 'custom'
                    ? `Edit the ${region} on the page like a section: click any part of it. Add a Menu or Logo & site name from the Add menu, or place a reusable component. The settings below still fill in the logo, title and menu texts.`
                    : `The ready-made ${region}${region === 'header' ? ' and menu style (Site › Style)' : ''}. Built from blocks lets you arrange it yourself; switching back keeps those blocks for later.`));
        };
        const custom = region => data[region].layout === 'custom';
        const footerText = el('textarea', { rows: 3, maxlength: 500 }, data.footer.text ?? '');
        footerText.addEventListener('change', () => save({ footer: { text: footerText.value } }));

        box.replaceChildren(
            layout('header'),
            data.installed.includes('header') || custom('header') ? null : el('p.ve-admin-muted', {}, 'No header is installed on this site. The developer adds one with the setup tool.'),
            el('div.ve-admin-field', {}, el('span', {}, 'Logo'), logoBox,
                el('small.ve-admin-muted', {}, 'An SVG works best: it takes the header’s text colour and blend mode.')),
            field('Site title', text(h.title, 120, v => save({ header: { title: v } }), { placeholder: data.site }),
                'Empty = the site name. You can also click the title on the page to edit it.'),
            el('label.ve-admin-check', {}, showTitle, el('span', {}, 'Show the title next to the logo')),
            field('Tagline', text(h.tagline, 160, v => save({ header: { tagline: v } }), { placeholder: 'e.g. Photography' })),
            el('div.ve-admin-row.ve-admin-row-2', {},
                field('Menu button', text(h.menu_label, 30, v => save({ header: { menu_label: v } }), { placeholder: 'Menu' })),
                field('Close', text(h.close_label, 30, v => save({ header: { close_label: v } }), { placeholder: 'Close' }))),
            el('hr.ve-admin-rule'),
            layout('footer'),
            data.installed.includes('footer') || custom('footer') ? null : el('p.ve-admin-muted', {}, 'No footer is installed on this site.'),
            custom('footer') ? null : field('Footer text', footerText, '{year} and {site} are filled in automatically, e.g. © {year} {site}.'),
        );
    };
    render();
}
