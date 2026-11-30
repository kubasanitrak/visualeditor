/* Site runtime: scroll reveal, parallax, sliders + installed component variants.
   Loaded as an ES module. No dependencies, no build step.

   Everything is driven by style classes from styles.manifest.json:
     anim-*            reveal when the item scrolls into view (.anim-repeat: every time)
     reveal-children   a container whose items come in one after another
     parallax-s|m|l    drifts while the page scrolls
     slider, slider-full (+ slider-autoplay)   a row whose columns are slides

   Content can change after load (the editor, when it is there, swaps items in):
   a "ve:refresh" event on document runs everything again for new elements. */
import './components.js';

const reduceMotion = matchMedia('(prefers-reduced-motion: reduce)');
const editing = () => document.documentElement.classList.contains('ve-admin-editing');

/* ---------- scroll reveal ---------- */

const REVEAL = '[class*="anim-"], .reveal-children';
const revealIO = 'IntersectionObserver' in window ? new IntersectionObserver(entries => {
    for (const { target, isIntersecting } of entries) {
        if (isIntersecting) {
            target.classList.add('is-visible');
            if (!target.classList.contains('anim-repeat')) revealIO.unobserve(target);
        } else if (target.classList.contains('anim-repeat') && !editing()) {
            target.classList.remove('is-visible'); // ready to play again next time
        }
    }
}, { rootMargin: '0px 0px -10% 0px', threshold: 0.1 }) : null;

function initReveal(root) {
    for (const el of root.querySelectorAll(REVEAL)) {
        if (el.dataset.veReveal) continue;
        if (!/\b(anim-(?!repeat)[a-z-]+|reveal-children)\b/.test(el.className)) continue; // anim-repeat alone animates nothing
        el.dataset.veReveal = '1';
        if (el.classList.contains('reveal-children')) {
            [...el.children].filter(c => c.matches('[data-ve-id]')).forEach((c, i) => c.style.setProperty('--stagger-i', i));
        }
        if (revealIO) revealIO.observe(el); else el.classList.add('is-visible');
    }
}

/* ---------- parallax ---------- */

const onScreen = new Set();
const parallaxIO = 'IntersectionObserver' in window ? new IntersectionObserver(entries => {
    for (const { target, isIntersecting } of entries) {
        if (isIntersecting) onScreen.add(target); else onScreen.delete(target);
    }
    schedule();
}, { rootMargin: '20% 0px' }) : null;

function initParallax(root) {
    for (const el of root.querySelectorAll('[class*="parallax-"]')) {
        if (el.dataset.veParallax) continue;
        el.dataset.veParallax = '1';
        parallaxIO?.observe(el);
    }
}

let frame = 0;
function schedule() {
    if (!frame) frame = requestAnimationFrame(updateParallax);
}
function updateParallax() {
    frame = 0;
    const still = reduceMotion.matches || editing();
    const vh = innerHeight;
    for (const el of onScreen) {
        if (!el.isConnected) { onScreen.delete(el); continue; }
        if (still) { el.style.removeProperty('--parallax-y'); continue; }
        const r = el.getBoundingClientRect();
        const strength = parseFloat(getComputedStyle(el).getPropertyValue('--parallax')) || 0;
        // -1 when the item's middle is at the bottom of the window, 1 at the top.
        const p = Math.max(-1, Math.min(1, (vh / 2 - (r.top + r.height / 2)) / (vh / 2 + r.height / 2)));
        const media = el.matches('.ve-image, .ve-video');
        // Media move inside their frame (it is scaled up by 2 x strength), anything else by up to a fifth of the window.
        const y = media ? p * strength * r.height : -p * strength * vh * 0.6;
        el.style.setProperty('--parallax-y', `${y.toFixed(1)}px`);
    }
}
addEventListener('scroll', schedule, { passive: true });
addEventListener('resize', schedule, { passive: true });

/* ---------- sliders ---------- */

const SLIDERS = '.ve-row.slider, .ve-row.slider-full';
const AUTOPLAY_MS = 5000;

function initSlider(row) {
    const slides = () => [...row.children].filter(c => c.matches('[data-ve-id]'));
    let ui = row.nextElementSibling?.classList.contains('ve-slider-ui') ? row.nextElementSibling : null;
    if (ui && ui._row === row && ui._count === slides().length) return; // already set up
    ui?.remove();
    if (slides().length < 2) return;

    row.setAttribute('role', 'region');
    row.setAttribute('aria-roledescription', 'carousel');
    if (!row.hasAttribute('aria-label')) row.setAttribute('aria-label', 'Slides');
    row.tabIndex = 0;
    slides().forEach((s, i, all) => { s.setAttribute('role', 'group'); s.setAttribute('aria-roledescription', 'slide'); s.setAttribute('aria-label', `${i + 1} of ${all.length}`); });

    const current = () => Math.round(row.scrollLeft / Math.max(1, row.clientWidth));
    const go = i => {
        row._veMoved = Date.now(); // autoplay waits a full interval after any move
        const n = slides().length;
        row.scrollTo({ left: ((i + n) % n) * row.clientWidth, behavior: reduceMotion.matches ? 'auto' : 'smooth' });
    };
    const button = (cls, label, text, onclick) => {
        const b = document.createElement('button');
        b.type = 'button'; b.className = cls; b.setAttribute('aria-label', label); b.textContent = text;
        b.addEventListener('click', onclick);
        return b;
    };
    const dots = document.createElement('div');
    dots.className = 've-slider-dots';
    dots.append(...slides().map((_, i) => button('ve-slider-dot', `Slide ${i + 1}`, '', () => go(i))));
    ui = document.createElement('div');
    ui.className = 've-slider-ui';
    ui.append(button('ve-slider-arrow', 'Previous slide', '‹', () => go(current() - 1)), dots, button('ve-slider-arrow', 'Next slide', '›', () => go(current() + 1)));
    ui._row = row;
    ui._count = slides().length;
    row.after(ui);

    row._veDots = dots;
    markSlide(row);
    if (row._veSlider) return; // listeners and autoplay are set up once per row
    row._veSlider = true;
    row._veMoved = Date.now(); // the first slide stays a full interval too

    row.addEventListener('scroll', () => markSlide(row), { passive: true });
    row.addEventListener('keydown', e => {
        if (e.target !== row) return; // typing in a slide (the editor) keeps its arrow keys
        if (e.key === 'ArrowRight') { e.preventDefault(); go(current() + 1); }
        if (e.key === 'ArrowLeft') { e.preventDefault(); go(current() - 1); }
    });

    let paused = false;
    const pause = v => () => { paused = v; };
    row.addEventListener('pointerenter', pause(true));
    row.addEventListener('pointerleave', pause(false));
    row.addEventListener('focusin', pause(true));
    row.addEventListener('focusout', pause(false));
    const timer = setInterval(() => {
        if (!row.isConnected) { clearInterval(timer); return; }
        if (!row.classList.contains('slider-autoplay') || paused || document.hidden || reduceMotion.matches || editing()) {
            row._veMoved = Date.now(); // after a pause, a full interval before the next slide
            return;
        }
        if (Date.now() - (row._veMoved || 0) < AUTOPLAY_MS - 100) return;
        go(current() + 1);
    }, 500);
}

function markSlide(row) {
    const i = Math.round(row.scrollLeft / Math.max(1, row.clientWidth));
    [...(row._veDots?.children || [])].forEach((d, n) => d.setAttribute('aria-current', String(n === i)));
}

function initSliders(root) {
    // Controls whose row has gone (moved, deleted or re-rendered) go too.
    document.querySelectorAll('.ve-slider-ui').forEach(ui => { if (ui.previousElementSibling !== ui._row || !ui._row.matches(SLIDERS)) ui.remove(); });
    const rows = [...root.querySelectorAll(SLIDERS)];
    if (root.matches?.(SLIDERS)) rows.unshift(root);
    rows.forEach(initSlider);
}

/* ---------- start, and again when content changes ---------- */

function init(root = document) {
    initReveal(root);
    initParallax(root);
    initSliders(root);
    schedule();
}

init();
document.addEventListener('ve:refresh', e => init(e.detail instanceof Element ? e.detail.parentElement || document : document));
