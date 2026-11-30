/* Container-first media (Phase 3): the dropdown of uploaded media that fills an
   empty column or section (or an image/video placeholder), and the small popover
   that follows with width, aspect ratio and animation. Both return a popover
   body; editor.js shows it in its menu slot. */

import { api, el, icon } from './util.js';
import { styleConfig, groupChips } from './style.js';

const ACCEPT = {
    image: 'image/jpeg,image/png,image/gif,image/webp,image/avif,image/svg+xml,.svg',
    video: 'video/mp4,video/webm,video/quicktime',
};

/**
 * Thumbnails of the uploaded media, plus an Upload tile.
 * kind: 'image' | 'video' | null (both).  onPick(media).  onTray(): open the full media tray.
 */
export function mediaPicker({ kind = null, onPick, onTray }) {
    const what = kind === 'image' ? 'an image' : kind === 'video' ? 'a video' : 'an image or video';
    const status = el('p.ve-admin-menu-hint', {}, 'Loading…');
    const grid = el('div.ve-admin-pick-grid');
    const input = el('input', { type: 'file', hidden: true, accept: kind ? ACCEPT[kind] : `${ACCEPT.image},${ACCEPT.video}` });
    const uploadTile = el('button.ve-admin-pick-tile.ve-admin-pick-upload', { type: 'button', title: 'Upload a file', onclick: () => input.click() },
        icon('upload'), el('span', {}, 'Upload'));

    input.addEventListener('change', async () => {
        const file = input.files[0];
        if (!file) return;
        const form = new FormData();
        form.append('files[]', file);
        status.textContent = `Uploading ${file.name}…`;
        uploadTile.disabled = true;
        try {
            const data = await api('media.upload', { form });
            const m = data.media.find(x => !kind || x.kind === kind);
            if (m) onPick(m);
            else status.textContent = data.errors.join(' ') || `That is not ${what}.`;
        } catch (e) {
            status.textContent = e.data?.errors?.join(' ') || e.message;
        } finally {
            uploadTile.disabled = false;
            input.value = '';
        }
    });

    api('media.list').then(data => {
        const list = data.media.filter(m => !kind || m.kind === kind);
        status.textContent = list.length ? `Choose ${what}` : `No ${kind ? kind + 's' : 'media'} yet: upload one.`;
        grid.append(...list.map(m => el('button.ve-admin-pick-tile', { type: 'button', title: m.name, 'aria-label': `Use ${m.name}`, onclick: () => onPick(m) },
            m.kind === 'video'
                ? el('video', { src: m.url + '#t=0.5', muted: true, preload: 'metadata', playsinline: true })
                : el('img', { src: m.thumb || m.url, alt: '', loading: 'lazy' }),
            m.kind === 'video' ? el('span.ve-admin-tile-badge', {}, icon('video')) : null)));
    }, e => { status.textContent = e.message; });

    grid.append(uploadTile);
    return el('div.ve-admin-pick', {},
        status, grid, input,
        el('button.ve-admin-menu-item', { type: 'button', onclick: onTray }, icon('image'), 'All media…'),
    );
}

/** The groups the quick settings show, in this order (when the item type takes them). */
const QUICK = ['width', 'ratio', 'animation'];

/**
 * Width, aspect ratio and animation chips for a freshly placed image or video.
 * item: {type, classes}.  onChange(classes string) => Promise<newClasses>.  onMore(): the full Style panel.  onDone().
 */
export async function mediaSettings({ item, onChange, onMore, onDone }) {
    const cfg = await styleConfig();
    const groups = QUICK.map(id => cfg.groups.find(g => g.id === id && g.applies.includes(item.type))).filter(Boolean);
    const body = el('div.ve-admin-quick');
    let classes = new Set(item.classes.split(/\s+/).filter(Boolean));
    const render = () => body.replaceChildren(
        ...groups.map(g => el('div.ve-admin-quick-group', {}, el('span.ve-admin-quick-label', {}, g.label),
            groupChips(g, classes, next => {
                classes = next; // show the pick at once; the server's answer wins
                render();
                onChange([...next].join(' ')).then(saved => { classes = new Set(saved.split(/\s+/).filter(Boolean)); render(); }, () => {});
            }))),
        el('div.ve-admin-row', {},
            el('button.ve-admin-btn.ve-admin-btn-primary', { type: 'submit' }, 'Done'),
            el('button.ve-admin-btn', { type: 'button', onclick: onMore }, icon('style'), 'More styles')),
    );
    render();
    return el('form.ve-admin-quick-form', { onsubmit: e => { e.preventDefault(); onDone(); } },
        el('p.ve-admin-menu-hint', {}, `Set up the ${item.type}`), body);
}
