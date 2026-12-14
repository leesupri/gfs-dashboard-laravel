// resources/js/navigation.js
// Adaptive navigation: how the one sidebar (partials/sidebar.blade.php) behaves in
// every layout. The layout itself is pure CSS (resources/css/navigation.css) keyed
// on the data-nav-* attributes of <html>, which partials/navigation/prepaint sets
// before first paint from the staff member's saved preferences (window.gfsNav).
// This store only adds behaviour: the menu button, opening and closing, focus,
// hover intent, sections, the tooltip layer and saving preferences.
//
// Preferences are presentation only. They never decide what a staff member can
// open: the menu is permission-filtered on the server and every page is checked
// again by the route.permission middleware.

const MOBILE = '(max-width: 767.98px)';
const FINE_HOVER = '(hover: hover) and (pointer: fine)';
const OPEN_DELAY = 180;    // hover intent before the expanding sidebar opens
const CLOSE_DELAY = 300;   // grace period before it closes again
const MODAL_DESKTOP = ['overlay', 'reveal'];
const COLLAPSIBLE = ['classic', 'floating', 'push'];

let hideTip = () => {};

export default function registerNavigation(Alpine) {
    const boot = window.gfsNav;
    const sidebar = document.getElementById('gfs-sidebar');
    if (!boot || !sidebar) return;   // a page without the app shell

    const root = document.documentElement;
    const mobileQuery = window.matchMedia(MOBILE);
    const hoverQuery = window.matchMedia(FINE_HOVER);
    const nav = sidebar.querySelector('.gfs-sb-nav');
    const activeGroup = nav?.dataset.activeGroup || null;
    const settingsActive = nav?.dataset.settingsActive === '1';
    const behind = () => [document.querySelector('.gfs-main-col'), document.querySelector('.gfs-mobile-bar')].filter(Boolean);
    let openTimer = 0;
    let closeTimer = 0;
    let returnFocus = null;
    let appearanceReturn = null;

    Alpine.store('nav', {
        prefs: { ...boot.prefs, sections: [...boot.prefs.sections] },
        open: false,     // phone drawer or sheet, desktop overlay or reveal, or the rail opened with the menu button
        peek: false,     // expanding sidebar opened by hover or keyboard focus
        mobile: mobileQuery.matches,
        level: null,     // two-level organisation: the section whose pages are shown
        sections: {},    // grouped and accordion organisations: expanded sections
        live: false,     // after the first interaction, level changes animate

        init() {
            this.resetSections();

            mobileQuery.addEventListener('change', (e) => {
                this.mobile = e.matches;
                this.open = false;
                this.peek = false;
                this.sync();
            });

            // No sliding sidebars while the window is being resized across breakpoints.
            let resizing = 0;
            window.addEventListener('resize', () => {
                root.classList.add('gfs-nav-resizing');
                clearTimeout(resizing);
                resizing = setTimeout(() => root.classList.remove('gfs-nav-resizing'), 160);
            }, { passive: true });

            document.addEventListener('keydown', (e) => {
                if (e.key !== 'Escape' || e.defaultPrevented || document.querySelector('dialog[open]')) return;
                if (this.open || this.peek) {
                    e.preventDefault();
                    this.close(true);
                }
            });

            // Without a backdrop (rail or expanding sidebar opened over the page), a press outside closes it.
            document.addEventListener('pointerdown', (e) => {
                if (!(this.open || this.peek) || this.modal()) return;
                if (sidebar.contains(e.target) || e.target.closest?.('.gfs-nav-toggle')) return;
                this.close(false);
            });

            // Back/forward cache: never come back to a page with the drawer still open.
            window.addEventListener('pageshow', (e) => {
                if (e.persisted) this.close(false);
            });

            initTooltips(sidebar, root);
            this.sync();
        },

        // ── State ────────────────────────────────────────────────────────────
        modal() {
            return this.open && (this.mobile || MODAL_DESKTOP.includes(this.prefs.desktop));
        },

        // Menu button state, for aria-expanded.
        expanded() {
            if (this.mobile) return this.open;
            switch (this.prefs.desktop) {
                case 'overlay': case 'reveal': case 'rail': return this.open;
                case 'expanding': return this.prefs.pinned || this.open || this.peek;
                default: return !this.prefs.collapsed;
            }
        },

        rotated() {
            return !this.mobile && COLLAPSIBLE.includes(this.prefs.desktop) && this.prefs.collapsed;
        },

        // Write the state to <html> (CSS does the layout) and keep focus inside a modal menu.
        sync() {
            const modal = this.modal();
            const peeking = !this.mobile && (this.peek || (this.open && !modal));
            root.classList.toggle('gfs-nav-open', this.open);
            root.classList.toggle('gfs-nav-modal', modal);
            root.classList.toggle('gfs-nav-peek', peeking);
            boot.apply(this.prefs, peeking);
            for (const el of behind()) el.inert = modal;
            if (modal) {
                sidebar.setAttribute('role', 'dialog');
                sidebar.setAttribute('aria-modal', 'true');
                sidebar.setAttribute('aria-label', 'Navigation menu');
            } else {
                sidebar.removeAttribute('role');
                sidebar.removeAttribute('aria-modal');
                sidebar.setAttribute('aria-label', 'Sidebar');
            }
        },

        save() {
            const clean = boot.clean({ ...this.prefs, v: boot.version });
            Object.assign(this.prefs, clean);
            this.sync();
            try {
                localStorage.setItem(boot.key, JSON.stringify({ v: boot.version, ...clean }));
            } catch { /* storage unavailable: the choice lasts for this page */ }
        },

        // ── Opening and closing ──────────────────────────────────────────────
        toggle(button) {
            this.live = true;
            const d = this.prefs.desktop;
            if (this.mobile || MODAL_DESKTOP.includes(d) || d === 'rail') {
                return this.open ? this.close(true) : this.show(button);
            }
            if (d === 'expanding') {
                if (this.prefs.pinned) {
                    this.prefs.pinned = false;
                    return this.save();
                }
                return this.open || this.peek ? this.close(true) : this.show(button);
            }
            this.prefs.collapsed = !this.prefs.collapsed;   // docked, floating, push
            this.save();
        },

        show(opener) {
            clearTimeout(openTimer);
            clearTimeout(closeTimer);
            returnFocus = opener || document.activeElement;
            this.open = true;
            this.peek = false;
            this.sync();
            // Move focus into the menu (the close button of a modal menu, else the current page's link).
            // The sidebar becomes focusable once it is visible, so try again briefly if it is not yet.
            const target = this.modal()
                ? sidebar.querySelector('.gfs-sb-close')
                : sidebar.querySelector('.gfs-sb-nav a[aria-current="page"]') || sidebar.querySelector('.gfs-sb-nav a, .gfs-sb-nav button');
            let tries = 0;
            const moveFocus = () => {
                if (!this.open || !target || document.activeElement === target) return;
                target.focus({ preventScroll: true });
                if (document.activeElement !== target && ++tries < 8) setTimeout(moveFocus, 40);
            };
            requestAnimationFrame(moveFocus);
        },

        close(restoreFocus = false) {
            clearTimeout(openTimer);
            clearTimeout(closeTimer);
            if (!this.open && !this.peek) return;
            this.open = false;
            this.peek = false;
            this.sync();
            hideTip();
            if (restoreFocus && returnFocus?.isConnected) returnFocus.focus({ preventScroll: true });
            returnFocus = null;
        },

        // A menu link was clicked: close the menu as the next page loads. False for clicks that
        // open a new tab or window, so the page's loading overlay is not left on.
        follow(e) {
            if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return false;
            if (e.currentTarget?.target === '_blank') return false;
            if (this.open || this.peek) {
                this.open = false;
                this.peek = false;
                this.sync();
            }
            return true;
        },

        togglePin() {
            this.prefs.pinned = !this.prefs.pinned;
            this.open = false;
            this.peek = false;
            this.save();
        },

        // ── Expanding sidebar: hover intent and keyboard focus ──────────────
        canExpandOnHover() {
            return !this.mobile && this.prefs.desktop === 'expanding' && !this.prefs.pinned && this.prefs.expand === 'hover';
        },

        hoverIn() {
            if (!this.canExpandOnHover() || !hoverQuery.matches) return;
            clearTimeout(closeTimer);
            if (this.peek || this.open) return;
            openTimer = setTimeout(() => { this.peek = true; this.sync(); }, OPEN_DELAY);
        },

        hoverOut() {
            clearTimeout(openTimer);
            if (!this.peek || this.open) return;
            closeTimer = setTimeout(() => {
                // A keyboard user working inside keeps it open.
                if (sidebar.contains(document.activeElement) && document.activeElement.matches(':focus-visible')) return;
                this.peek = false;
                this.sync();
                hideTip();
            }, CLOSE_DELAY);
        },

        focusIn(e) {
            if (!this.canExpandOnHover() || this.peek || this.open) return;
            if (!e.target.matches(':focus-visible')) return;   // a click, not keyboard focus
            clearTimeout(closeTimer);
            this.peek = true;
            this.sync();
        },

        focusOut(e) {
            if (this.modal() || !(this.peek || this.open)) return;
            if (!e.relatedTarget || sidebar.contains(e.relatedTarget)) return;
            this.close(false);
        },

        // ── Sections ─────────────────────────────────────────────────────────
        resetSections() {
            const open = {};
            if (activeGroup) open[activeGroup] = true;
            if (settingsActive) open.settings = true;
            if (this.prefs.org === 'accordion') {
                for (const key of this.prefs.sections) open[key] = true;
            }
            this.sections = open;
            this.level = activeGroup;
        },

        isOpen(key) {
            return !!this.sections[key];
        },

        isExpanded(key) {
            return this.prefs.org === 'two-level' && key !== 'settings' ? this.level === key : this.isOpen(key);
        },

        sectionClass(key) {
            return { 'is-open': this.isOpen(key), 'is-current': this.level === key };
        },

        // Section header: expand or collapse it, or in two-level, open it / go back. Client-side only.
        section(key) {
            this.live = true;
            if (this.prefs.org === 'two-level' && key !== 'settings') {
                this.level = this.level === key ? null : key;
                return;
            }
            this.sections = { ...this.sections, [key]: !this.sections[key] };
            if (this.prefs.org === 'accordion') {
                this.prefs.sections = Object.keys(this.sections).filter((k) => this.sections[k]);
                this.save();
            }
        },

        // ── Navigation appearance panel ──────────────────────────────────────
        openAppearance() {
            const dialog = document.getElementById('gfs-nav-appearance');
            if (!dialog) return;
            appearanceReturn = document.querySelector('button[aria-label="User menu"]');
            this.close(false);
            dialog.showModal();
        },

        appearanceClosed() {
            appearanceReturn?.focus({ preventScroll: true });
            appearanceReturn = null;
        },

        changed(e) {
            const name = e.target?.name;
            if (name === 'desktop') {
                // A new layout starts from its resting state.
                this.prefs.collapsed = false;
                this.prefs.pinned = false;
            }
            if (name === 'desktop' || name === 'mobile') {
                this.open = false;
                this.peek = false;
            }
            if (name === 'org') {
                this.prefs.sections = [];
                this.resetSections();
            }
            this.save();
        },

        reset() {
            Object.assign(this.prefs, boot.clean(null));
            this.open = false;
            this.peek = false;
            this.resetSections();
            this.save();
        },
    });
}

// One tooltip element for the whole sidebar, positioned with fixed coordinates
// from the item's box and kept inside the viewport, so no scrolling or clipping
// container can cut it off. Shown only while the sidebar shows icons only; the
// names stay in the links themselves for assistive technology, so the tooltip
// is aria-hidden.
function initTooltips(sidebar, root) {
    const tip = document.getElementById('gfs-nav-tip');
    if (!tip) return;
    let current = null;
    const margin = 8;

    const show = (el) => {
        if (!root.hasAttribute('data-nav-icons') || !el.dataset.tip) return;
        current = el;
        tip.textContent = el.dataset.tip;
        const r = el.getBoundingClientRect();
        const t = tip.getBoundingClientRect();
        let x = r.right + 10;
        if (x + t.width > window.innerWidth - margin) x = Math.max(margin, r.left - t.width - 10);
        const y = Math.min(Math.max(margin, r.top + (r.height - t.height) / 2), window.innerHeight - t.height - margin);
        tip.style.transform = `translate(${Math.round(x)}px, ${Math.round(y)}px)`;
        tip.classList.add('is-visible');
    };
    hideTip = () => {
        current = null;
        tip.classList.remove('is-visible');
    };

    sidebar.addEventListener('pointerover', (e) => {
        if (e.pointerType === 'touch') return;
        const el = e.target.closest('[data-tip]');
        if (el && el !== current) show(el);
    });
    sidebar.addEventListener('pointerout', (e) => {
        const el = e.target.closest('[data-tip]');
        if (el && !el.contains(e.relatedTarget)) hideTip();
    });
    sidebar.addEventListener('focusin', (e) => {
        const el = e.target.closest('[data-tip]');
        if (el && e.target.matches(':focus-visible')) show(el);
    });
    sidebar.addEventListener('focusout', () => hideTip());
    sidebar.querySelector('.gfs-sb-nav')?.addEventListener('scroll', () => hideTip(), { passive: true });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') hideTip(); });
    window.addEventListener('resize', () => hideTip(), { passive: true });
}
