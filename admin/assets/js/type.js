/* Site panel tab Typography (Phase 2c): the two font roles (body, headings)
   and every text style (Display, H1–H6, Lead, Body, Small) with font, size,
   weight, line height, letter spacing and colour.

   Choices come from the manifest (style.config -> type). Only what the owner
   (or a token import) set is stored; everything else is the stylesheet's
   default, read here from the page's computed CSS variables. A value set by
   an import that is not one of the choices shows as "Custom". Each change
   saves at once and swaps in the new theme CSS. */

import { api, el, toast } from './util.js';
import { styleConfig, section } from './style.js';

const HEADINGS = new Set(['display', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6']);
const PROPS = ['size', 'weight', 'line', 'tracking'];

/** Compare CSS values loosely: spaces, case and a leading zero don't matter. */
const norm = v => String(v ?? '').toLowerCase().replace(/\s+/g, '').replace(/(^|[^\d.])0\./g, '$1.');

const select = (label, options, value, onchange) => el('select.ve-admin-select', { 'aria-label': label, onchange: e => onchange(e.target.value) },
    options.map(o => el('option', { value: o.value, selected: o.value === value }, o.label)));

const field = (label, control) => el('label.ve-admin-field', {}, el('span', {}, label), control);

export async function renderTypeTab(box) {
    box.replaceChildren(el('p.ve-admin-muted', {}, 'Loading…'));
    let cfg;
    try { cfg = await styleConfig(true); } catch (e) { box.replaceChildren(el('p.ve-admin-error', {}, e.message)); return; }
    const type = cfg.type;
    let theme = cfg.theme;
    const open = new Set(); // styles whose details are open, kept across re-renders

    const save = async patch => {
        try {
            const r = await api('theme.update', { body: patch });
            theme = r.theme;
            document.getElementById('ve-theme').textContent = r.css;
            toast('Saved');
        } catch (e) { toast(e.message, 'error'); }
        render();
    };

    const fontOptions = type.fonts.map(f => ({ value: f.id, label: f.label }));
    /** The value in effect now: what is stored, else the stylesheet's default. */
    const current = (style, prop) => theme.type[style]?.[prop]
        ?? getComputedStyle(document.documentElement).getPropertyValue(`--type-${style}-${prop}`).trim();

    const propSelect = (style, prop) => {
        const { label, choices } = type.props[prop];
        const now = current(style, prop);
        const match = choices.find(c => norm(c.value) === norm(now));
        const options = choices.map(c => ({ value: c.value, label: c.label }));
        if (!match) options.unshift({ value: '', label: `Custom: ${now || '–'}` });
        return field(label, select(`${label}`, options, match ? match.value : '', v => {
            if (v !== '') save({ type: { [style]: { [prop]: v } } });
        }));
    };

    const styleBlock = s => {
        const stored = theme.type[s.id] || {};
        const family = stored.family ?? (HEADINGS.has(s.id) ? 'display' : 'body');
        const familyOptions = [{ value: 'body', label: 'Body font' }, { value: 'display', label: 'Headings font' }, ...fontOptions];
        if (!familyOptions.some(o => o.value === family)) familyOptions.unshift({ value: family, label: `Custom: ${family}` });
        const colorOptions = [{ value: '', label: 'Default' }, ...cfg.palette.map(p => ({ value: p.token, label: p.label }))];
        if (stored.color && !colorOptions.some(o => o.value === stored.color)) colorOptions.push({ value: stored.color, label: `Custom: ${stored.color}` });

        const v = p => `var(--type-${s.id}-${p})`;
        const details = el('details.ve-admin-type-style', { open: open.has(s.id) },
            el('summary', {},
                el('span.ve-admin-type-sample', {
                    style: `font-family:${v('family')};font-weight:${v('weight')};letter-spacing:${v('tracking')};font-size:min(${v('size')}, 26px)`,
                }, s.label),
                Object.keys(stored).length ? el('span.ve-admin-type-tag', {}, 'changed') : null),
            el('div.ve-admin-type-grid', {},
                field('Font', select('Font', familyOptions, family, f => save({ type: { [s.id]: { family: f } } }))),
                ...PROPS.map(p => propSelect(s.id, p)),
                field('Colour', select('Colour', colorOptions, stored.color ?? '', c => save({ type: { [s.id]: { color: c || null } } })))),
            Object.keys(stored).length
                ? el('div.ve-admin-row', {}, el('button.ve-admin-btn', { type: 'button', onclick: () => save({ type: { [s.id]: null } }) }, 'Reset to default'))
                : null,
        );
        details.addEventListener('toggle', () => details.open ? open.add(s.id) : open.delete(s.id));
        return details;
    };

    const render = () => {
        const fonts = theme.fonts || {};
        const withCustom = (options, value) => !value || options.some(o => o.value === value) ? options : [...options, { value, label: `Custom: ${value}` }];
        box.replaceChildren(
            section('Fonts',
                el('div.ve-admin-row.ve-admin-row-2', {},
                    field('Body', select('Body font', withCustom(fontOptions, fonts.body), fonts.body ?? 'sans', f => save({ fonts: { body: f === 'sans' ? null : f } }))),
                    field('Headings', select('Headings font', withCustom([{ value: '', label: 'Same as body' }, ...fontOptions], fonts.display), fonts.display ?? '', f => save({ fonts: { display: f || null } })))),
                el('small.ve-admin-muted', {}, 'Each text style below uses the body or the headings font unless you pick another one.')),
            section('Text styles',
                el('div', {}, type.styles.map(styleBlock)),
                el('small.ve-admin-muted', {}, 'Headings use H1–H6 by their level; the “Text style” option of a heading or text item applies any of these styles.')),
        );
    };
    render();
}
