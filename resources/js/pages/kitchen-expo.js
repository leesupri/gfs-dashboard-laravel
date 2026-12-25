// resources/js/pages/kitchen-expo.js
//
// Expo Display and Supervisor Coordination Mode (docs/kitchen-operations/phase6a-implementation.md).
// Polls the portal's own Expo feed (application database only; never Quinos), with the same rules as
// the Live Kitchen Monitor:
//  - one request at a time: a poll never starts while another is in flight, and the next one is
//    scheduled only after the previous one finished;
//  - a hidden tab polls slowly; a visible tab refreshes at once;
//  - after a failure the last good data stays on screen, marked as not current, retries back off;
//  - an unchanged feed version gets a tiny reply.
// "Newly ready" is shown only for a change seen between two current refreshes. After an interruption
// (connection or collection), groups that became ready meanwhile show "Ready since …" instead, so old
// data is never presented as newly ready. Readiness itself always comes from the server.
// Collection is not recorded before Phase 6B: the collection timing below (Ready, Waiting for collection,
// Collection overdue) is visual only, from proposed thresholds, and never confirms collection. Work that
// passes the display boundary moves to the Outstanding view; it is never dropped for its age.

const GROUP_ICON = {
    needs_review: '!', cancellation_pending: '✕', restricted: '◐', awaiting_confirmation: '◕', partial: '◑', check_at_pass: '☐',
    ready_unverified: '◔', ready: '✓',
    preparing: '…', waiting: '○', scheduled: '◷', all_excluded: '–',
};
const REQ_ICON = {
    ready: '✓', complete_ack: '✓', quantity_reached: '◕', partial: '◑', preparing: '…', acknowledged: '•', waiting: '○', scheduled: '◷',
    not_tracked: '☐', cancel_pending: '✕', review: '!', unavailable: '!', excluded: '–', hidden: '◐',
};

function fmtDuration(s) {
    if (s === null || s === undefined || !Number.isFinite(s)) return '—';
    s = Math.max(0, Math.floor(s));
    if (s < 60) return `${s}s`;
    const m = Math.floor(s / 60);
    if (m < 60) return `${m}m ${String(s % 60).padStart(2, '0')}s`;
    return `${Math.floor(m / 60)}h ${String(m % 60).padStart(2, '0')}m`;
}

function fmtTime(iso, tz) {
    if (!iso) return '—';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '—';
    try {
        return d.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: tz || undefined });
    } catch (e) {
        return d.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' });
    }
}

function qty(n) {
    if (n === null || n === undefined) return '—';
    const v = Number(n);
    return Number.isInteger(v) ? String(v) : String(Math.round(v * 1000) / 1000);
}

export default function registerKitchenExpo(Alpine) {
    Alpine.data('kitchenExpo', (cfg) => ({
        mode: cfg.mode,                 // operational | supervisor | display
        refresh: cfg.refresh || 5,
        hiddenRefresh: 60,
        tz: cfg.tz || null,
        groups: [],
        counts: {},
        scope: 'active',        // active (main board) | outstanding (beyond the display boundary, imported records)
        outstanding: { on_board: 0, historical: 0, total: 0 },
        collectionCfg: { waiting_minutes: 5, overdue_minutes: 10 },
        attention: null,
        health: null,
        provisional: false,
        total: 0,
        truncated: false,
        page: 1,                // Phase 6D: every group is reachable, page by page
        pages: 1,
        perPage: 200,
        version: null,
        loaded: false,
        lastOk: null,
        lastFresh: false,       // was the previous successful refresh current (connected, collection live)?
        failures: 0,
        error: null,
        inFlight: false,
        offset: 0,
        tick: Date.now(),
        readySeen: {},          // group key -> client time its readiness was first seen while current
        newlyReady: {},         // group key -> true for a change seen between two current refreshes
        filters: { q: '', station: '', type: '', state: '' },
        groupBy: 'send',        // send | bill | table
        timer: null,
        controller: null,

        init() {
            try { this.groupBy = localStorage.getItem('gfs-expo-group') || 'send'; } catch (e) { /* private mode */ }
            this.poll();
            setInterval(() => { this.tick = Date.now(); }, 1000);
            document.addEventListener('visibilitychange', () => {
                if (!document.hidden) this.poll(true);
                else this.schedule();
            });
            window.addEventListener('online', () => this.poll(true));
        },

        // ── Polling ─────────────────────────────────────────────────────────
        schedule() {
            clearTimeout(this.timer);
            let secs = document.hidden ? this.hiddenRefresh : this.refresh;
            if (this.failures > 0) secs = Math.min(60, this.refresh * 2 ** Math.min(this.failures, 4));
            this.timer = setTimeout(() => this.poll(), secs * 1000);
        },

        params(force) {
            const p = new URLSearchParams({ mode: this.mode === 'supervisor' ? 'supervisor' : 'operational' });
            for (const [k, v] of Object.entries(this.filters)) if (String(v).trim() !== '') p.set(k, String(v).trim());
            if (this.scope !== 'active') p.set('scope', this.scope);
            if (this.page > 1) p.set('page', String(this.page));
            if (this.version && !force) p.set('since', this.version);
            return p;
        },

        async poll(force = false) {
            if (this.inFlight) return;        // never overlap
            clearTimeout(this.timer);
            this.inFlight = true;
            this.controller = new AbortController();
            const abort = setTimeout(() => this.controller.abort(), 10000);
            const sent = Date.now();
            const wasCurrent = this.loaded && !this.notCurrent();
            try {
                const res = await fetch(`${cfg.feedUrl}?${this.params(force)}`, { headers: { Accept: 'application/json', 'X-GFS-Background': '1' }, credentials: 'same-origin', signal: this.controller.signal });
                if (res.status === 401 || res.status === 419 || res.redirected) throw new Error('Signed out: sign in again to continue.');
                if (res.status === 403) throw new Error('Access to the Expo Display (or this filter) was removed.');
                if (!res.ok) throw new Error(`The portal answered ${res.status}.`);
                const data = await res.json();
                const received = Date.now();
                this.offset = Date.parse(data.server_time) - (sent + received) / 2;
                this.health = data.health;
                this.provisional = !!data.provisional;
                if (data.settings) {
                    this.refresh = data.settings.refresh_seconds || this.refresh;
                    this.hiddenRefresh = data.settings.hidden_refresh_seconds || this.hiddenRefresh;
                    if (data.settings.collection) this.collectionCfg = data.settings.collection;
                }
                if (!data.unchanged) {
                    this.markReady(data.groups || [], wasCurrent && !this.provisional);
                    this.groups = data.groups || [];
                    this.counts = data.counts || {};
                    this.outstanding = data.outstanding || this.outstanding;
                    this.attention = data.attention || null;
                    this.total = data.total || 0;
                    this.truncated = !!data.truncated;
                    this.page = data.page || 1;
                    this.pages = data.pages || 1;
                    this.perPage = data.per_page || this.perPage;
                }
                this.version = data.version;
                this.lastOk = received;
                this.loaded = true;
                this.failures = 0;
                this.error = null;
            } catch (e) {
                this.failures += 1;
                this.error = e.name === 'AbortError' ? 'The portal did not answer within 10 s.' : (e.message || 'Connection lost.');
            } finally {
                clearTimeout(abort);
                this.inFlight = false;
                this.schedule();
            }
        },

        // A group is "newly ready" only when this screen saw it change while current; otherwise "ready since".
        markReady(groups, current) {
            const now = Date.now();
            const seen = {};
            const fresh = {};
            for (const g of groups) {
                if (g.state !== 'ready') continue;
                if (this.readySeen[g.key]) {
                    seen[g.key] = this.readySeen[g.key];
                    if (this.newlyReady[g.key] && now - seen[g.key] < 60000) fresh[g.key] = true;
                } else {
                    seen[g.key] = now;
                    if (current && this.loaded) fresh[g.key] = true;
                }
            }
            this.readySeen = seen;
            this.newlyReady = fresh;
        },

        apply() { this.page = 1; this.version = null; this.poll(true); },
        goPage(n) {
            const next = Math.min(this.pages, Math.max(1, n));
            if (next === this.page) return;
            this.page = next; this.version = null; this.poll(true);
        },
        setState(s) { this.filters.state = this.filters.state === s ? '' : s; this.apply(); },
        setScope(s) { if (this.scope === s) return; this.scope = s; this.groups = []; this.loaded = false; this.apply(); },
        // Exactly the groups the Outstanding view lists (one server computation; fully cancelled or dispatched groups excluded).
        outstandingCount() { const o = this.outstanding || {}; return o.total || 0; },
        // Visual collection timing, live from the time the group became complete (proposed thresholds; display only).
        collectionLevel(g) {
            if (!g.collection) return null;
            const m = this.elapsed(g.collection.since) / 60;
            if (m >= this.collectionCfg.overdue_minutes) return 'overdue';
            if (m >= this.collectionCfg.waiting_minutes) return 'waiting';
            return 'ready';
        },
        setGroupBy(g) { this.groupBy = g; try { localStorage.setItem('gfs-expo-group', g); } catch (e) { /* ignore */ } },
        clear() { this.filters = { q: '', station: '', type: '', state: '' }; this.apply(); },

        // ── Time and state ──────────────────────────────────────────────────
        serverNow() { return this.tick + this.offset; },
        dataAge() { return this.lastOk === null ? null : (this.tick - this.lastOk) / 1000; },
        isStale() { const a = this.dataAge(); return a === null || a > Math.max(3 * this.refresh, 20); },
        collectorState() { return this.health?.collector?.state || 'unavailable'; },
        notCurrent() { return this.isStale() || this.provisional || !!this.error; },
        elapsed(iso) { return iso ? (this.serverNow() - Date.parse(iso)) / 1000 : null; },
        until(iso) { return iso ? (Date.parse(iso) - this.serverNow()) / 1000 : null; },
        fmtDuration, fmtTime(iso) { return fmtTime(iso, this.tz); }, qty,
        groupIcon(s) { return GROUP_ICON[s] || '•'; },
        reqIcon(s) { return REQ_ICON[s] || '•'; },

        // ── Grouping (identities are kept on every group) ───────────────────
        sections() {
            if (this.groupBy === 'send') return [{ key: 'all', title: null, groups: this.groups }];
            const map = new Map();
            for (const g of this.groups) {
                const k = this.groupBy === 'bill' ? `bill:${g.bill.original}` : `table:${g.table.now || g.table.at_send || '?'}`;
                if (!map.has(k)) {
                    map.set(k, { key: k, groups: [], title: this.groupBy === 'bill'
                        ? `Bill ${g.bill.original}${g.bill.current && g.bill.current !== g.bill.original ? ' → ' + g.bill.current : ''} · ${g.table.now || g.table.at_send || 'no table'}`
                        : `Table ${g.table.now || g.table.at_send || '?'}` });
                }
                map.get(k).groups.push(g);
            }
            return [...map.values()];
        },

        // Colour is never the only signal: every state also has its icon and its words.
        tone(state) {
            return {
                ready: 'border-green-600 bg-green-50 text-green-900',
                awaiting_confirmation: 'border-dashed border-green-600 bg-green-50 text-green-900',
                ready_unverified: 'border-dashed border-amber-500 bg-amber-50 text-amber-900',
                partial: 'border-sky-500 bg-sky-50 text-sky-900',
                check_at_pass: 'border-teal-500 bg-teal-50 text-teal-900',
                needs_review: 'border-red-500 bg-red-50 text-red-900',
                cancellation_pending: 'border-red-500 bg-red-50 text-red-900',
                restricted: 'border-amber-500 bg-amber-50 text-amber-900',
                preparing: 'border-indigo-400 bg-indigo-50 text-indigo-900',
                waiting: 'border-gray-300 bg-white text-gray-800',
                scheduled: 'border-dashed border-gray-400 bg-white text-gray-700',
                all_excluded: 'border-dashed border-gray-300 bg-white text-gray-500',
            }[state] || 'border-gray-300 bg-white';
        },
        reqTone(state) {
            return {
                ready: 'text-green-800', complete_ack: 'text-green-800', quantity_reached: 'text-green-800', partial: 'text-sky-800',
                preparing: 'text-indigo-800', acknowledged: 'text-indigo-800', not_tracked: 'text-teal-800',
                cancel_pending: 'text-red-700', review: 'text-red-700', unavailable: 'text-red-700',
                excluded: 'text-gray-500',
            }[state] || '';
        },
        // Phase 6E.1 (RM-01): only a genuine cancellation reads "Cancelled"; an observation-only station is shown as itself.
        exclusionText(i) {
            return {
                cancelled: 'Cancelled', observation: 'Observation only', information: 'Information only',
            }[i.exclusion] || 'Not counted';
        },
        isObservation(i) {
            return i.state === 'excluded' && (i.exclusion === 'observation' || i.exclusion === 'information');
        },
        progressText(i) {
            if (i.state === 'excluded') return '';
            if (i.ready_qty === null) return `${qty(i.effective)}`;
            return `${qty(i.ready_qty)} / ${qty(i.effective)} ready`;
        },
        stationSummary(g) {
            return g.stations.map((s) => `${s.code} ${s.ready}/${s.items}`).join(' · ');
        },
        tableLabel(g) {
            const now = g.table.now; const was = g.table.at_send;
            if (now && was && now !== was) return `${now} (was ${was})`;
            return now || was || '—';
        },
        fullscreen() {
            const el = document.documentElement;
            if (document.fullscreenElement) document.exitFullscreen?.();
            else el.requestFullscreen?.().catch(() => {});
        },
    }));
}
