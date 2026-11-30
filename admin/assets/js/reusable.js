/* Reusable components (Phase 3): the list (cached), the "Save as reusable" name
   form and the Manage drawer (rename, delete). Placing, unlinking and keeping
   the copies on the page in step live in editor.js. */

import { api, el, iconButton, toast, confirmDialog, drawer } from './util.js';

let list = [];
const listeners = new Set();

/** The cached list [{id, name, type, uses}]. */
export const reusables = () => list;
export const reusableName = id => list.find(c => c.id === Number(id))?.name || 'Reusable component';

/** Reload the list (after saving, placing, deleting a copy…) and tell whoever listens. */
export async function loadReusables() {
    try {
        list = (await api('component.list')).components;
    } catch (e) { toast(e.message, 'error'); }
    listeners.forEach(fn => fn(list));
    return list;
}
export const onReusables = fn => { listeners.add(fn); return () => listeners.delete(fn); };

/** The name form for "Save as reusable". onSave(name) => Promise. */
export function saveForm({ type, onSave, onCancel }) {
    const input = el('input.ve-admin-alt-input', { type: 'text', maxlength: 120, placeholder: 'e.g. Contact block', 'aria-label': 'Name of the reusable component', required: true });
    const save = el('button.ve-admin-btn.ve-admin-btn-primary', { type: 'submit' }, 'Save');
    const form = el('form.ve-admin-alt', {
        onsubmit: e => {
            e.preventDefault();
            if (!input.value.trim()) { input.focus(); return; }
            save.disabled = true;
            onSave(input.value.trim()).finally(() => { save.disabled = false; });
        },
    },
        el('label.ve-admin-menu-hint', {}, `Save this ${type} as a reusable component. Place copies from the Add menu; editing any copy changes all of them.`),
        input,
        el('div.ve-admin-row', {}, save, el('button.ve-admin-btn', { type: 'button', onclick: onCancel }, 'Cancel')),
    );
    setTimeout(() => input.focus());
    return form;
}

/** The Manage drawer: rename (saves on change), delete (copies stay as plain items). */
export function openManage() {
    const d = drawer('Reusable components', { onclose: () => off() });
    const render = () => {
        if (!list.length) {
            d.body.replaceChildren(el('p.ve-admin-muted', {}, 'None yet. Select a section or any item and choose “Save as reusable” in its bar.'));
            return;
        }
        d.body.replaceChildren(
            el('p.ve-admin-muted', {}, 'Editing any copy on any page changes all copies. Unlink a copy (in its bar) to change it on its own.'),
            ...list.map(c => {
                const name = el('input', { type: 'text', value: c.name, maxlength: 120, 'aria-label': `Name of ${c.name}` });
                name.addEventListener('change', async () => {
                    try {
                        list = (await api('component.rename', { body: { id: c.id, name: name.value } })).components;
                        listeners.forEach(fn => fn(list));
                        toast('Saved');
                    } catch (e) { toast(e.message, 'error'); name.value = c.name; }
                });
                return el('div.ve-admin-reusable', {},
                    el('label.ve-admin-field', {}, name,
                        el('small.ve-admin-muted', {}, `${c.type === 'col' ? 'column' : c.type} · ${c.uses === 1 ? '1 copy' : `${c.uses} copies`}`)),
                    iconButton('trash', `Delete ${c.name}`, async () => {
                        const ok = await confirmDialog({
                            title: `Delete “${c.name}”?`,
                            text: c.uses ? `Its ${c.uses === 1 ? 'copy stays' : `${c.uses} copies stay`} on the page${c.uses === 1 ? '' : 's'} as ordinary items, no longer linked.` : 'It is not placed anywhere.',
                        });
                        if (!ok) return;
                        try {
                            list = (await api('component.delete', { body: { id: c.id } })).components;
                            listeners.forEach(fn => fn(list));
                            // Copies on this page lose their link: drop the marker so the editor shows them as plain items.
                            document.querySelectorAll(`[data-ve-instance="${c.id}"]`).forEach(n => n.removeAttribute('data-ve-instance'));
                            document.dispatchEvent(new CustomEvent('ve-admin:reusables'));
                            toast('Deleted');
                        } catch (e) { toast(e.message, 'error'); }
                    }, 've-admin-danger'),
                );
            }),
        );
    };
    const off = onReusables(render);
    render();
    return d;
}
