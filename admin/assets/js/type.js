/* Site panel tab Typography (Phase 2c): the two font roles (body, headings)
   and every text style (Display, H1–H6, Lead, Body, Small) with font, size,
   weight, line height, letter spacing and colour.

   Choices come from the manifest (style.config -> type). Only what the owner
   (or a token import) set is stored; everything else is the stylesheet's
   default, read here from the page's computed CSS variables. A value set by
   an import that is not one of the choices shows as "Custom". Each change
   saves at once and swaps in the new theme CSS.

   Uploaded fonts: woff2 files, one per weight and style, grouped by family.
   They join the font pickers; deleting a family puts the styles that used it
   back on their default font. */

import { api, el, toast, icon, iconButton, confirmDialog } from './util.js';
import { styleConfig, section } from './style.js';

const HEADINGS = new Set(['display', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6']);
const PROPS = ['size', 'weight', 'line', 'tracking'];

/** Compare CSS values loosely: spaces, case and a leading zero don't matter. */
const norm = v => String(v ?? '').toLowerCase().replace(/\s+/g, '').replace(/(^|[^\d.])0\./g, '$1.');

const select = (label, options, value, onchange) => el('select.ve-admin-select', { 'aria-label': label, onchange: e => onchange(e.target.value) },
    options.map(o => el('option', { value: o.value, selected: o.value === value }, o.label)));

const field = (label, control) => el('label.ve-admin-field', {}, el('span', {}, label), control);

const WEIGHTS = [['100', 'Thin'], ['200', 'Extra light'], ['300', 'Light'], ['400', 'Regular'], ['500', 'Medium'],
    ['600', 'Semibold'], ['700', 'Bold'], ['800', 'Extra bold'], ['900', 'Black']];
const WEIGHT_WORDS = { thin: '100', hairline: '100', extralight: '200', ultralight: '200', light: '300', regular: '400', normal: '400',
    book: '400', medium: '500', semibold: '600', demibold: '600', bold: '700', extrabold: '800', ultrabold: '800', black: '900', heavy: '900' };
const FALLBACKS = [{ value: 'sans', label: 'Sans-serif' }, { value: 'serif', label: 'Serif' }, { value: 'mono', label: 'Monospace' }];
const weightLabel = w => w.includes(' ') ? `Variable ${w.replace(' ', '–')}` : `${w} ${Object.fromEntries(WEIGHTS)[w] || ''}`.trim();

/** Guess family, weight and style from a file name like "Inter-SemiBoldItalic.woff2" or "inter-v12-latin-700italic.woff2". */
export function guessFont(filename) {
    const base = filename.replace(/\.woff2$/i, '');
    const lower = base.toLowerCase().replace(/[\s_]+/g, '-');
    const style = /italic|oblique/.test(lower) ? 'italic' : 'normal';
    let weight = '400';
    if (/variable|\bvf\b|\[wght|-var\b/.test(lower)) weight = '100 900';
    else {
        const num = lower.match(/(?:^|[^\d])([1-9]00)(?:[^\d]|$)/);
        const word = Object.keys(WEIGHT_WORDS).sort((a, b) => b.length - a.length).find(w => lower.replace(/-/g, '').includes(w));
        if (num) weight = num[1]; else if (word) weight = WEIGHT_WORDS[word];
    }
    // Family = the words before the first weight, style, version or subset word.
    const stop = t => { const w = t.toLowerCase().replace(/italic|oblique/, ''); return w === '' || w in WEIGHT_WORDS || /^(v?\d|latin|cyrillic|greek|vietnamese|ext|subset|webfont|variable|vf|var)/.test(w); };
    const words = [];
    for (const t of base.replace(/\[.*?\]/g, '').split(/[-_\s]+/)) { if (!t || stop(t)) break; words.push(t); }
    const family = words.join(' ').replace(/(variable|vf)$/i, '').replace(/([a-z])([A-Z])/g, '$1 $2').trim()
        .replace(/\b\p{Ll}/gu, c => c.toUpperCase());
    return { family, weight, style };
}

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

    let uploaded = cfg.uploaded_fonts || [];
    let fontOptions;
    const setFontOptions = () => {
        fontOptions = [...type.fonts.map(f => ({ value: f.id, label: f.label })), ...uploaded.map(f => ({ value: f.id, label: f.family }))];
    };
    setFontOptions();
    const fontsChanged = r => {
        uploaded = r.fonts;
        document.getElementById('ve-fonts').textContent = r.fonts_css;
        if (r.theme) { theme = r.theme; document.getElementById('ve-theme').textContent = r.css; }
        setFontOptions();
    };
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

    /* ----- uploaded fonts ----- */
    let draft = null; // the add-font form: {file, family, weight, style, fallback}

    const deleteFont = async (f, file) => {
        const ok = await confirmDialog(file
            ? { title: `Delete ${f.family} ${weightLabel(file.weight)}${file.style === 'italic' ? ' italic' : ''}?`, text: 'Text in this weight and style falls back to the nearest one that is left.' }
            : { title: `Delete the font ${f.family}?`, text: 'All its files are deleted. Text styles that use it go back to their default font.' });
        if (!ok) return;
        try { fontsChanged(await api('fonts.delete', { body: { id: f.id, file: file?.file } })); toast('Deleted'); } catch (e) { toast(e.message, 'error'); }
        render();
    };

    const fontBlock = f => el('div.ve-admin-font', {},
        el('div.ve-admin-font-head', {},
            el('span.ve-admin-font-name', { style: `font-family:var(--font-${f.id})` }, f.family),
            iconButton('trash', `Delete the font ${f.family}`, () => deleteFont(f))),
        el('div.ve-admin-chips', {}, f.files.map(file => el('span.ve-admin-chip.ve-admin-font-file', {
            style: `font-family:var(--font-${f.id});font-weight:${file.weight.includes(' ') ? 400 : file.weight};font-style:${file.style}`,
        }, weightLabel(file.weight) + (file.style === 'italic' ? ' italic' : ''),
            el('button.ve-admin-font-x', { type: 'button', 'aria-label': `Delete ${weightLabel(file.weight)} ${file.style}`, onclick: () => deleteFont(f, file) }, '×')))),
        field('Fallback', select(`Fallback for ${f.family}`, FALLBACKS, f.fallback, async v => {
            try { fontsChanged(await api('fonts.update', { body: { id: f.id, fallback: v } })); toast('Saved'); } catch (e) { toast(e.message, 'error'); }
            render();
        })),
    );

    const addForm = () => {
        const fileInput = el('input', { type: 'file', accept: '.woff2,font/woff2', 'aria-label': 'Font file (.woff2)' });
        fileInput.addEventListener('change', () => {
            const file = fileInput.files[0];
            if (!file) return;
            const known = guessFont(file.name);
            const existing = uploaded.find(f => f.family.toLowerCase() === known.family.toLowerCase());
            draft = { file, ...known, fallback: existing?.fallback || 'sans' };
            render();
        });
        if (!draft) {
            return el('div.ve-admin-field', {}, el('span', {}, 'Add a font file'), fileInput);
        }
        const family = el('input', { type: 'text', value: draft.family, maxlength: 60, placeholder: 'e.g. Inter' });
        family.addEventListener('input', () => { draft.family = family.value; });
        const weightOptions = [...WEIGHTS.map(([v, l]) => ({ value: v, label: `${v} ${l}` })), { value: '100 900', label: 'Variable (100–900)' }];
        const upload = el('button.ve-admin-btn.ve-admin-btn-primary', { type: 'button' }, icon('plus'), 'Upload');
        upload.addEventListener('click', async () => {
            const form = new FormData();
            form.append('file', draft.file);
            for (const k of ['family', 'weight', 'style', 'fallback']) form.append(k, draft[k]);
            upload.disabled = true;
            try {
                fontsChanged(await api('fonts.upload', { form }));
                draft = null;
                toast('Uploaded');
            } catch (e) { toast(e.message, 'error'); upload.disabled = false; return; }
            render();
        });
        return el('div.ve-admin-font-add', {},
            el('p.ve-admin-muted', {}, draft.file.name),
            field('Family', family),
            el('div.ve-admin-type-grid', {},
                field('Weight', select('Weight', weightOptions, draft.weight, v => { draft.weight = v; })),
                field('Style', select('Style', [{ value: 'normal', label: 'Normal' }, { value: 'italic', label: 'Italic' }], draft.style, v => { draft.style = v; })),
                field('Fallback', select('Fallback', FALLBACKS, draft.fallback, v => { draft.fallback = v; }))),
            el('div.ve-admin-row', {}, upload, el('button.ve-admin-btn', { type: 'button', onclick: () => { draft = null; render(); } }, 'Cancel')),
        );
    };

    const render = () => {
        const fonts = theme.fonts || {};
        const withCustom = (options, value) => !value || options.some(o => o.value === value) ? options : [...options, { value, label: `Custom: ${value}` }];
        box.replaceChildren(
            section('Uploaded fonts',
                uploaded.length ? el('div.ve-admin-font-list', {}, uploaded.map(fontBlock)) : el('p.ve-admin-muted', {}, 'No fonts uploaded. The site uses the system fonts.'),
                addForm(),
                el('small.ve-admin-muted', {}, 'woff2 files only, one per weight and style (e.g. Regular, Italic, Bold). The files are served from this site, nothing is loaded from font services. Check that the font’s licence allows use on the web.')),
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
