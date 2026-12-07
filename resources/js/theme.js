// resources/js/theme.js
// "Natural Frost" motion: a one-time staggered entrance for the cards that
// are visible when a page first paints. It never replays: the class is
// removed when the animation ends, so Alpine toggles, filters and tabs that
// show a card again do not animate it a second time. Large report tables are
// never animated: a card holding more than LARGE_TABLE_ROWS rows just appears.

const MAX_CARDS = 14;
const LARGE_TABLE_ROWS = 40;
const EASE = 'cubic-bezier(0.22, 1, 0.36, 1)';
const reducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

export function playCardEntrance(root = document) {
    if (reducedMotion()) return;

    const viewportBottom = window.innerHeight + 40;
    const cards = [...root.querySelectorAll('.main-content .gfs-card')]
        .filter((el) => el.offsetParent !== null)                  // visible now
        .filter((el) => !el.parentElement?.closest('.gfs-card'))   // top-level cards only
        .filter((el) => el.getBoundingClientRect().top < viewportBottom)
        .slice(0, MAX_CARDS);

    cards.forEach((el, i) => {
        if (el.querySelectorAll('tr').length > LARGE_TABLE_ROWS) return;
        el.style.setProperty('--gfs-i', String(i));
        el.classList.add('gfs-enter');
        const done = () => {
            el.classList.remove('gfs-enter');
            el.style.removeProperty('--gfs-i');
        };
        // Only the card's own animation: shimmer or pills inside it bubble up too.
        const onEnd = (e) => { if (e.target === el) { done(); el.removeEventListener('animationend', onEnd); el.removeEventListener('animationcancel', onEnd); } };
        el.addEventListener('animationend', onEnd);
        el.addEventListener('animationcancel', onEnd);
        setTimeout(done, 1600);   // safety net: never leave the class behind
    });
}

// ── Active navigation indicator ─────────────────────────────────────────────
// Each page load is a full navigation, so the sidebar pill cannot move by
// itself. When a nav link is clicked, the current pill's screen position is
// kept for the next page; there the new pill glides in from that spot
// (transform only). Without a stored position it just grows in (theme.css).

const NAV_KEY = 'gfs-nav-pill-top';
const visiblePill = () => [...document.querySelectorAll('.gfs-nav-link.is-active .gfs-nav-pill')]
    .find((p) => p.offsetParent !== null);

export function glideNavIndicator() {
    document.addEventListener('click', (e) => {
        const link = e.target.closest('a.gfs-nav-link[href]');
        if (!link || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || link.target === '_blank') return;
        const current = visiblePill();
        try {
            if (current) sessionStorage.setItem(NAV_KEY, String(current.getBoundingClientRect().top));
        } catch { /* storage unavailable: no glide */ }
    }, true);

    let from = null;
    try {
        from = sessionStorage.getItem(NAV_KEY);
        sessionStorage.removeItem(NAV_KEY);
    } catch { /* ignore */ }

    const pill = visiblePill();
    if (!pill || from === null || reducedMotion() || !pill.animate) return;
    const dy = Number(from) - pill.getBoundingClientRect().top;
    if (!dy || Math.abs(dy) > window.innerHeight) return;

    pill.style.animation = 'none';   // the glide replaces the grow-in
    pill.animate(
        [{ transform: `translateY(${dy}px)` }, { transform: 'translateY(0)' }],
        { duration: 420, easing: EASE },
    );
}

// ── KPI count-up ────────────────────────────────────────────────────────────
// Large bold numbers in the cards on the first screen count up from zero once,
// in step with the card entrance. The server-rendered text is the source of
// truth: it is parsed, animated with the same separators and decimals, and
// always put back exactly as it was at the end. Values bound by Alpine, values
// inside tables and anything that does not parse as a plain number are left
// alone. Add data-countup to opt an element in, data-countup="off" to opt out.

const COUNT_MS = 750;
const VALUE_CLASS = /(^|\s|:)text-(base|lg|xl|[2-5]xl)(\s|$)/;
const BOLD_CLASS = /(^|\s)font-(semibold|bold|extrabold|black)(\s|$)/;

function parseFigure(text) {
    // optional short prefix ("Rp "), optional sign, the number, optional short suffix ("%", " jt")
    const m = text.match(/^([^\d\-−+]{0,4}?)([\-−+]?)(\d[\d.,]*\d|\d)([^\d]{0,8})$/);
    if (!m) return null;
    const [, prefix, sign, num, suffix] = m;

    let thousands = '';
    let decimal = '';
    if (/^\d+$/.test(num)) {
        // plain integer
    } else if (/^\d{1,3}(\.\d{3})+(,\d+)?$/.test(num)) { thousands = '.'; decimal = ','; }   // 1.234.567,5
    else if (/^\d{1,3}(,\d{3})+(\.\d+)?$/.test(num))  { thousands = ','; decimal = '.'; }   // 1,234,567.5
    else if (/^\d+,\d+$/.test(num))                   { decimal = ','; }                    // 12,5
    else if (/^\d+\.\d+$/.test(num))                  { decimal = '.'; }                    // 12.5
    else return null;

    const plain = thousands ? num.split(thousands).join('') : num;
    const [intPart, fracPart = ''] = decimal ? plain.split(decimal) : [plain];
    const value = Number(intPart + (fracPart ? '.' + fracPart : ''));
    if (!Number.isFinite(value)) return null;

    return { prefix, sign, suffix, value, decimals: fracPart.length, thousands, decimal };
}

function formatFigure(n, f) {
    let [int, frac] = n.toFixed(f.decimals).split('.');
    if (f.thousands) int = int.replace(/\B(?=(\d{3})+(?!\d))/g, f.thousands);
    return f.prefix + f.sign + int + (frac ? f.decimal + frac : '') + f.suffix;
}

function isCountable(el) {
    if (el.children.length || el.closest('table, [data-countup="off"]')) return false;
    if (el.getAttributeNames().some((a) => a.startsWith('x-') || a.startsWith(':') || a.startsWith('@'))) return false;
    if (el.hasAttribute('data-countup')) return true;
    const cls = el.getAttribute('class') || '';
    return VALUE_CLASS.test(cls) && BOLD_CLASS.test(cls);
}

const easeOutCubic = (t) => 1 - Math.pow(1 - t, 3);

// Reads only, so all figures are measured in one layout pass.
function measureCountUp(el, delay) {
    const original = el.textContent;
    const figure = parseFigure(original.trim());
    if (!figure || Math.abs(figure.value) < 10) return null;
    if (!figure.thousands && !figure.prefix && !figure.suffix && figure.value >= 1900 && figure.value <= 2100) return null;   // a year
    return {
        el, delay, original, figure,
        isInline: getComputedStyle(el).display === 'inline',
        width: el.getBoundingClientRect().width,
    };
}

function countUp({ el, delay, original, figure, isInline, width }) {
    // Only these three are touched; they are put back one by one, so styles
    // set meanwhile (fitKpiValues after the web font loads) are kept.
    const saved = {
        fontVariantNumeric: el.style.fontVariantNumeric,
        display: el.style.display,
        minWidth: el.style.minWidth,
    };
    // Keep the final width while the digits change, so nothing beside it moves.
    el.style.fontVariantNumeric = 'tabular-nums';
    if (isInline) el.style.display = 'inline-block';
    el.style.minWidth = width + 'px';

    let written = formatFigure(0, figure);
    el.dataset.gfsFinal = original;
    el.textContent = written;
    let done = false;
    const finish = () => {
        if (done) return;
        done = true;
        if (el.textContent === written) el.textContent = original;   // someone else changed it: leave theirs
        Object.assign(el.style, saved);
        delete el.dataset.gfsFinal;
    };
    // Frames can be throttled (busy tab, slow device): the exact value still lands on time.
    setTimeout(finish, delay + COUNT_MS + 250);

    let start = null;
    const step = (now) => {
        if (done) return;
        if (el.textContent !== written) return finish();
        if (start === null) start = now + delay;
        const t = Math.min(1, Math.max(0, (now - start) / COUNT_MS));
        if (t >= 1) return finish();
        written = formatFigure(figure.value * easeOutCubic(t), figure);
        el.textContent = written;
        requestAnimationFrame(step);
    };
    requestAnimationFrame(step);
}

export function playCountUp(root = document) {
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    if (document.visibilityState !== 'visible') return;   // opened in a background tab: nobody would see it

    const viewportBottom = window.innerHeight + 40;
    const cards = [...root.querySelectorAll('.main-content .gfs-card')]
        .filter((el) => el.offsetParent !== null && !el.parentElement?.closest('.gfs-card'))
        .filter((el) => el.getBoundingClientRect().top < viewportBottom)
        .slice(0, MAX_CARDS);

    // Report cards (a bill with its lines, a table …) are data, not KPIs:
    // their figures do not count up.
    const jobs = [];
    cards.forEach((card, i) => {
        if (isReportCard(card)) return;
        card.querySelectorAll('[class*="text-"], [data-countup]').forEach((el) => {
            if (el.offsetParent !== null && isCountable(el)) {
                const job = measureCountUp(el, i * 50 + 80);
                if (job) jobs.push(job);
            }
        });
    });
    jobs.forEach(countUp);
}

function isReportCard(card) {
    return card.classList.contains('gfs-defer') || card.querySelector('table') !== null;
}

// ── KPI values fit their card ───────────────────────────────────────────────
// A KPI figure ("Rp 25.567.300") must stay on one line: wrapped, the "Rp"
// lands on its own line, and a long number pushes past the card edge. Each
// figure is kept on one line and, only if it does not fit, its font steps
// down (to 60% at most) until it does. Re-fitted whenever the content area
// changes width (window resize, sidebar collapse).

const FIT_MIN_SCALE = 0.6;

// Three passes so a page with many figures costs one or two layouts, not one
// per figure: (1) writes: reset, one line, final text of a running count-up;
// (2) reads: who overflows; (3) writes: shrink those straight to the size that
// fits (a 1px step-down follows only if rounding left a sliver).
function fitFigures(els) {
    const shown = els.map((el) => {
        if (el.dataset.gfsFit) {
            el.style.removeProperty('font-size');
            delete el.dataset.gfsFit;
        }
        el.style.whiteSpace = 'nowrap';
        const text = el.textContent;
        if (el.dataset.gfsFinal) el.textContent = el.dataset.gfsFinal;   // measure the final figure
        return text;
    });

    const over = [];
    els.forEach((el) => {
        if (el.offsetParent === null || getComputedStyle(el).display === 'inline') return;
        const sw = el.scrollWidth;
        const cw = el.clientWidth;
        if (sw > cw + 1) over.push({ el, ratio: cw / sw, base: parseFloat(getComputedStyle(el).fontSize) });
    });

    over.forEach(({ el, ratio, base }) => {
        el.style.fontSize = Math.max(base * FIT_MIN_SCALE, Math.floor(base * ratio)) + 'px';
        el.dataset.gfsFit = '1';
    });
    over.forEach(({ el, base }) => {
        let size = parseFloat(el.style.fontSize);
        while (el.scrollWidth > el.clientWidth + 1 && size > base * FIT_MIN_SCALE) {
            size -= 1;
            el.style.fontSize = size + 'px';
        }
    });

    els.forEach((el, i) => {
        if (el.dataset.gfsFinal) el.textContent = shown[i];
    });
}

// KPI cards only: report cards have nothing to fit, and measuring inside a
// deferred (content-visibility) card would force it to render.
function figureElements(root) {
    return [...root.querySelectorAll('.main-content .gfs-card [class*="text-"]')].filter((el) =>
        isCountable(el)
        && !isReportCard(el.closest('.gfs-card'))
        && parseFigure((el.dataset.gfsFinal ?? el.textContent).trim()) !== null);
}

export function fitKpiValues(root = document) {
    const run = () => fitFigures(figureElements(root));
    run();
    // Sora is wider than the fallback font: fit again once it has loaded.
    document.fonts?.ready.then(run);

    const main = root.querySelector('.main-content');
    if (!main || !('ResizeObserver' in window)) return;
    let width = main.clientWidth;
    let timer = null;
    new ResizeObserver(() => {
        if (main.clientWidth === width) return;
        width = main.clientWidth;
        clearTimeout(timer);
        timer = setTimeout(run, 120);
    }).observe(main);
}

// ── Light / dark mode ───────────────────────────────────────────────────────
// The `dark` class on <html> switches resources/css/theme-dark.css on. The
// choice is kept in localStorage; layouts/app.blade.php applies it before the
// first paint. Listeners (the header button, the dashboard charts) hear about
// a change through the `gfs-theme-change` window event.

const THEME_KEY = 'gfs-theme';

export const gfsTheme = {
    isDark() {
        return document.documentElement.classList.contains('dark');
    },
    set(dark, { persist = true } = {}) {
        document.documentElement.classList.toggle('dark', dark);
        if (persist) {
            try { localStorage.setItem(THEME_KEY, dark ? 'dark' : 'light'); } catch { /* private mode */ }
        }
        window.dispatchEvent(new CustomEvent('gfs-theme-change', { detail: { dark } }));
        return dark;
    },
    toggle() {
        return this.set(!this.isDark());
    },
};

window.gfsTheme = gfsTheme;

// Another tab changed the theme: follow it.
window.addEventListener('storage', (e) => {
    if (e.key === THEME_KEY) gfsTheme.set(e.newValue === 'dark', { persist: false });
});
