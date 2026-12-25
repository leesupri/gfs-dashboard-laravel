// resources/js/notifications.js
//
// Phase 6E.3B (D-6E3A-10): one notification policy for the whole portal.
//
//   Success 4 s, information 6 s, warning 10 s, error: stays until dismissed.
//
//  - A timed notification pauses while the pointer is over it or keyboard focus is inside it, and resumes with the
//    time it had left.
//  - The same notification (type, title and text) is never shown twice: a repeat restarts the one on screen.
//  - At most MAX_VISIBLE are on screen (one below 1024 px, where a taller stack would sit over the form fields and
//    cards people need); later ones wait in order, are counted on screen, and appear as earlier ones close. A
//    waiting notification's time does not start until it is shown.
//  - Nothing here retries anything. A notification only reports; what it reports stays on the page itself (Kitchen
//    card states, exceptions, form errors), so dismissing one never hides an operational alert.
//
// Used by the global toasts (layouts/app.blade.php, Alpine data "gfsToast") and the Kitchen Monitor notices.

export const DURATION = Object.freeze({ success: 4000, info: 6000, warning: 10000, error: null });

export const MAX_VISIBLE = 3;

/** Phones and tablets: one at a time (measured: three toasts covered up to 96% of a password field on a phone). */
export const NARROW_QUERY = '(max-width: 1023px)';

export function visibleLimit() {
    const narrow = typeof window !== 'undefined' && typeof window.matchMedia === 'function'
        && window.matchMedia(NARROW_QUERY).matches;
    return narrow ? 1 : MAX_VISIBLE;
}

/** Time a notification leaves the screen in (its leave transition); 0 when motion is reduced. */
const LEAVE_MS = 250;

const defaultClock = {
    now: () => Date.now(),
    setTimeout: (fn, ms) => setTimeout(fn, ms),
    clearTimeout: (id) => clearTimeout(id),
};

/** null: stays until dismissed. Unknown types are information. */
export function durationFor(type) {
    return Object.prototype.hasOwnProperty.call(DURATION, type) ? DURATION[type] : DURATION.info;
}

function normalType(type) {
    return Object.prototype.hasOwnProperty.call(DURATION, type) ? type : 'info';
}

function reducedMotion() {
    return typeof window !== 'undefined' && typeof window.matchMedia === 'function'
        && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

/**
 * A notification list kept on an owner object (an Alpine component, so changes are reactive):
 * owner[key] holds the notifications on screen, owner[key + 'Waiting'] the ones waiting their turn.
 */
export function createNotices(owner, key, { max = visibleLimit, clock = defaultClock, leaveMs = null } = {}) {
    const waitingKey = key + 'Waiting';
    owner[key] = owner[key] || [];
    owner[waitingKey] = owner[waitingKey] || [];
    let seq = 0;

    const shown = () => owner[key];
    const waiting = () => owner[waitingKey];
    const find = (id) => shown().find((n) => n.id === id);
    const leave = () => (leaveMs !== null ? leaveMs : (reducedMotion() ? 0 : LEAVE_MS));
    const limit = () => (typeof max === 'function' ? max() : max);   // a function is read each time (rotation, resizing)

    function run(n) {
        if (n.ms === null || n.timer !== null || n.held.hover || n.held.focus || !n.visible) return;
        n.started = clock.now();
        n.paused = false;
        n.timer = clock.setTimeout(() => api.dismiss(n.id), n.left);
    }

    function stop(n) {
        if (n.timer === null) return;
        clock.clearTimeout(n.timer);
        n.timer = null;
        n.left = Math.max(0, n.left - (clock.now() - n.started));
        n.paused = true;
    }

    function promote() {
        while (shown().filter((n) => n.visible).length < limit() && waiting().length > 0) {
            const n = waiting().shift();
            shown().push(n);
            run(n);
        }
    }

    const api = {
        /** Show a notification; returns its id (the existing one's, for a repeat). */
        add(type, title, body = null) {
            type = normalType(type);
            const sig = `${type}\u0000${title}\u0000${body ?? ''}`;
            const same = shown().find((n) => n.sig === sig && n.visible) || waiting().find((n) => n.sig === sig);
            if (same) {
                if (same.ms !== null && shown().includes(same)) {
                    stop(same);
                    same.left = same.ms;
                    same.restarts += 1;   // a new key restarts the progress bar
                    run(same);
                }
                return same.id;
            }
            const ms = durationFor(type);
            const n = {
                id: ++seq, sig, type, title, body, ms, left: ms ?? 0, started: 0, timer: null,
                paused: false, restarts: 0, visible: true, held: { hover: false, focus: false },
            };
            if (shown().filter((x) => x.visible).length < limit()) {
                shown().push(n);
                run(find(n.id));   // the stored (reactive) copy, so Alpine sees the change
            } else {
                waiting().push(n);
            }
            return n.id;
        },

        dismiss(id) {
            const n = find(id);
            if (!n) {
                const i = waiting().findIndex((x) => x.id === id);
                if (i >= 0) waiting().splice(i, 1);
                return;
            }
            if (!n.visible) return;
            stop(n);
            n.visible = false;
            const remove = () => {
                owner[key] = shown().filter((x) => x.id !== id);
                promote();
            };
            const ms = leave();
            if (ms > 0) clock.setTimeout(remove, ms); else remove();
        },

        dismissAll() {
            owner[waitingKey] = [];
            shown().filter((n) => n.visible).forEach((n) => api.dismiss(n.id));
        },

        /** reason: 'hover' or 'focus'. A timed notification waits while either is held. */
        hold(id, reason, on) {
            const n = find(id);
            if (!n || n.ms === null) return;
            n.held[reason] = !!on;
            if (n.held.hover || n.held.focus) stop(n); else run(n);
        },

        count() {
            return shown().filter((n) => n.visible).length;
        },

        /** Show waiting notifications if the limit has grown (the screen became wider). */
        refresh() {
            promote();
        },
    };

    return api;
}

const ICONS = {
    success: '<svg class="h-5 w-5" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>',
    error: '<svg class="h-5 w-5" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M10 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2m7-2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>',
    warning: '<svg class="h-5 w-5" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>',
    info: '<svg class="h-5 w-5" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>',
};

// Fill and ink together: the icon, text, close button and progress bar use the toast's colour (currentColor).
// White on green 8.45:1, red 5.7:1, blue 4.69:1; amber keeps #C4953E in both themes with --gfs-on-warning, 5.48:1.
const BG = {
    success: 'bg-green-600 text-white',
    error: 'bg-red-600 text-white',
    warning: 'bg-amber-500 gfs-toast-on-warning',
    info: 'bg-blue-600 text-white',
};

const TITLES = { success: 'Success', error: 'Error', warning: 'Warning', info: 'Information' };

/** The global toast component (x-data="gfsToast"); window.toast is its API. */
export function toastComponent(options = {}) {
    return {
        toasts: [],
        toastsWaiting: [],
        stack: null,

        // Alpine v3 calls init() automatically. Do not also call it from x-init: every toast would show twice.
        init() {
            this.stack = createNotices(this, 'toasts', options);
            watchLimit(this.stack);
            if (this.$el) reserveSpace(this.$el);
            if (typeof window === 'undefined' || window.__gfsToastReady) return;
            window.__gfsToastReady = true;
            window.toast = {
                success: (msg, body) => this.show('success', msg, body),
                error: (msg, body) => this.show('error', msg, body),
                warning: (msg, body) => this.show('warning', msg, body),
                info: (msg, body) => this.show('info', msg, body),
                dismiss: (id) => this.dismiss(id),
            };
            try {
                const flashes = JSON.parse(document.getElementById('__flash__')?.textContent || '[]');
                flashes.forEach((f) => this.show(f.type, f.message));
            } catch (_) { /* no flash data */ }
        },

        /** A short message is the title; a long one goes under a title naming the type. */
        show(type, message, body = null) {
            type = normalType(type);
            const text = typeof message === 'string' ? message : String(message ?? '');
            const title = text.length <= 60 ? text : TITLES[type];
            return this.stack.add(type, title, body || (text !== title ? text : null));
        },
        dismiss(id) { this.stack.dismiss(id); },
        dismissAll() { this.stack.dismissAll(); },
        hold(id, reason, on) { this.stack.hold(id, reason, on); },
        // Focus moving between two controls inside one toast is not a focus loss.
        blurred(id, event) {
            if (!event.currentTarget.contains(event.relatedTarget)) this.hold(id, 'focus', false);
        },
        icon(t) { return ICONS[t.type] || ICONS.info; },
        bg(t) { return BG[t.type] || BG.info; },
        role(t) { return t.type === 'error' ? 'alert' : 'status'; },
        shown() { return this.toasts.filter((t) => t.visible).length; },
    };
}

/** When the screen widens past the narrow limit, waiting notifications come in. */
export function watchLimit(stack) {
    if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') return;
    const mq = window.matchMedia(NARROW_QUERY);
    const onChange = () => stack.refresh();
    if (typeof mq.addEventListener === 'function') mq.addEventListener('change', onChange);
}

/** Space kept between the header and the stack, and between the stack and the page. */
export const SPACE_GAP_PX = 8;

/**
 * Phase 6E.3C (Part D): below 1024px the stack sits right under the header and the page (between the header and
 * <main>, .gfs-toast-space) moves down by the stack's height, so a notification never covers the page: the first
 * form field included, with long messages, the waiting line, a turned phone or an open keyboard. Measured, so a
 * taller header (the simulation banner, large text) and a docked side navigation are followed. From 1024px nothing is reserved (theme.css).
 * Returns a function that stops it.
 */
export function reserveSpace(stackEl, { win = typeof window === 'undefined' ? null : window, doc = typeof document === 'undefined' ? null : document } = {}) {
    if (!stackEl || !win || !doc || typeof win.ResizeObserver !== 'function' || typeof win.matchMedia !== 'function') return () => {};
    const root = doc.documentElement;
    const header = doc.querySelector('.app-header');
    const column = doc.querySelector('.gfs-main-col');   // beside a docked side navigation (768 to 1023px): never over it
    const mq = win.matchMedia(NARROW_QUERY);
    const update = () => {
        if (!mq.matches) {
            ['--gfs-toast-top', '--gfs-toast-left', '--gfs-toast-right'].forEach((k) => root.style.removeProperty(k));
            root.style.setProperty('--gfs-toast-space', '0px');
            return;
        }
        if (header) root.style.setProperty('--gfs-toast-top', `${Math.max(0, Math.round(header.getBoundingClientRect().bottom)) + SPACE_GAP_PX}px`);
        if (column) {
            const c = column.getBoundingClientRect();
            root.style.setProperty('--gfs-toast-left', `${Math.max(0, Math.round(c.left)) + SPACE_GAP_PX}px`);
            root.style.setProperty('--gfs-toast-right', `${Math.max(0, Math.round(win.innerWidth - c.right)) + SPACE_GAP_PX}px`);
        }
        const height = Math.ceil(stackEl.getBoundingClientRect().height);
        root.style.setProperty('--gfs-toast-space', height > 0 ? `${height + SPACE_GAP_PX * 2}px` : '0px');
    };
    const observer = new win.ResizeObserver(update);
    observer.observe(stackEl);
    if (header) observer.observe(header);
    if (column) observer.observe(column);
    if (typeof mq.addEventListener === 'function') mq.addEventListener('change', update);
    win.addEventListener('resize', update);
    update();

    return () => {
        observer.disconnect();
        if (typeof mq.removeEventListener === 'function') mq.removeEventListener('change', update);
        win.removeEventListener('resize', update);
        ['--gfs-toast-top', '--gfs-toast-left', '--gfs-toast-right', '--gfs-toast-space'].forEach((k) => root.style.removeProperty(k));
    };
}

export default function registerNotifications(Alpine) {
    Alpine.data('gfsToast', () => toastComponent());
}
