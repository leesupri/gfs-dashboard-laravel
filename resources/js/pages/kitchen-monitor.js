// resources/js/pages/kitchen-monitor.js
//
// Live Kitchen Monitor (docs/kitchen-operations/phase3-implementation.md, phase4-implementation.md).
// Polls the portal's own feed (application database only; never Quinos):
//  - one request at a time: a poll never starts while another is in flight;
//  - the next poll is scheduled only after the previous one finished;
//  - a hidden tab polls slowly (hidden_refresh_seconds); a visible tab refreshes at once;
//  - after a failure the last good data stays on screen, marked as not current, with the
//    time of the last successful refresh; retries back off up to 60 s;
//  - an unchanged feed version gets a tiny reply (health and counts only).
// Elapsed times tick every second from the server clock (offset corrected), never the
// device clock alone.
// Phase 4: preparation actions (start, acknowledge-and-start, partial or full ready, cancellation
// confirmation) and supervisor corrections. Every action sends the versions the screen showed and a
// request id: a retried tap repeats the same request (saved once); a change made meanwhile by someone
// else, or by Quinos, is refused as stale and the card refreshes. Screen receipts are sent once per
// item per page load and are not acknowledgement, and neither is proof that a ticket printed.

// Phase 6E.3B: notices follow the portal's notification policy (resources/js/notifications.js): information 6 s,
// errors until dismissed, at most three on screen, a repeat not shown twice. Card states stay on the cards: closing
// a notice never hides an order, a cancellation or an exception.

import { createNotices, watchLimit } from '../notifications';

const STATE_RANK = { cancel_notice: 10, overdue: 9, warning: 8, normal: 7, untimed: 6, acknowledged: 5, preparing: 4, scheduled: 3, saving: 2, ready: 1, cancelled: 0 };
const WAITING = ['normal', 'warning', 'overdue', 'untimed'];
const SETTLED = ['ready', 'cancelled'];
const OK_RESULTS = ['acknowledged', 'started', 'acknowledged_started', 'partially_ready', 'ready', 'cancel_confirmed', 'corrected', 'reopened'];

function fmtDuration(s) {
    if (s === null || s === undefined || !Number.isFinite(s)) return '—';
    s = Math.max(0, Math.floor(s));
    if (s < 60) return `${s}s`;
    const m = Math.floor(s / 60);
    if (m < 60) return `${m}m ${String(s % 60).padStart(2, '0')}s`;
    return `${Math.floor(m / 60)}h ${String(m % 60).padStart(2, '0')}m`;
}

// Times are shown in the portal's time zone (config app.timezone), never the device's: a tablet set to
// the wrong zone must not shift every time on the screen.
function fmtTime(iso, tz) {
    if (!iso) return '—';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '—';
    try {
        return d.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23', timeZone: tz || undefined });
    } catch (e) {
        return d.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    }
}

function requestId(prefix) {
    const rnd = (window.crypto && window.crypto.randomUUID) ? window.crypto.randomUUID().replace(/-/g, '').slice(0, 20)
        : Math.random().toString(36).slice(2, 14) + Date.now().toString(36);
    return `${prefix}-${rnd}`;
}

export default function registerKitchenMonitor(Alpine) {
    Alpine.data('kitchenMonitor', (cfg) => ({
        mode: cfg.mode,                 // supervisor | station | display
        station: String(cfg.station),   // station id, or "all"
        canAck: !!cfg.canAck,
        phase4: !!cfg.phase4,
        cfgHistory: cfg.historyUrl || null,
        refresh: cfg.refresh || 5,
        tz: cfg.tz || null,
        hiddenRefresh: 60,
        cards: [],
        stations: [],
        unassigned: null,
        health: null,
        defaults: { warning: 120, overdue: 300 },
        prepDefaults: { warning: 0, overdue: 0 },
        receiptsOn: false,
        version: null,
        truncated: false,
        cardTotal: 0,
        page: 1,                // Phase 6D: every card is reachable, page by page
        pages: 1,
        perPage: 200,
        loaded: false,
        lastOk: null,           // client time of the last successful refresh
        failures: 0,
        error: null,
        // Phase 6E.2 (RM-08): what kind of failure, in plain language. 'connection' and 'timeout' and 'server' keep the
        // last good cards on screen (marked not current); 'session' and 'access' are confirmed: the cards are removed.
        errorKind: null,        // connection | timeout | server | session | access
        nextTryAt: null,        // client time of the next scheduled poll after a failure (reconnect indicator)
        inFlight: false,
        offset: 0,              // server clock - client clock (ms)
        tick: Date.now(),
        q: '',
        filter: cfg.mode === 'supervisor' ? 'all' : String(cfg.station),
        status: cfg.mode === 'supervisor' ? 'all' : 'active',   // active | waiting | preparing | ready | cancel_notice | all
        pending: {},            // work item id -> true while an action for it is being sent
        actions: {},            // action key -> request id (a retried tap reuses its id)
        notices: [],
        noticesWaiting: [],
        noticeStack: null,
        correction: null,       // supervisor correction form
        receiptSent: new Set(), // receipts already sent from this page load
        timer: null,
        controller: null,

        init() {
            this.noticeStack = createNotices(this, 'notices');
            watchLimit(this.noticeStack);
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
            this.nextTryAt = this.failures > 0 ? Date.now() + secs * 1000 : null;
            this.timer = setTimeout(() => this.poll(), secs * 1000);
        },

        // A failed poll, classified. Only a confirmed sign-out or a removed station access clears what is on screen.
        fail(kind, message) {
            const e = new Error(message);
            e.kind = kind;
            return e;
        },
        forgetBoard() {
            this.cards = [];
            this.unassigned = null;
            this.stations = [];
            this.cardTotal = 0;
            this.version = null;
            this.loaded = false;
        },

        async poll(force = false) {
            if (this.inFlight) return;        // never overlap
            clearTimeout(this.timer);
            this.inFlight = true;
            this.controller = new AbortController();
            const abort = setTimeout(() => this.controller.abort(), 10000);
            const params = new URLSearchParams({ station: this.mode === 'supervisor' ? (this.filter === 'unassigned' ? 'unassigned' : 'all') : this.station });
            if (this.mode !== 'supervisor') params.set('screen', '1');
            if (this.mode === 'supervisor' && this.q.trim() !== '') params.set('q', this.q.trim());
            if (this.page > 1) params.set('page', String(this.page));
            if (this.version && !force) params.set('since', this.version);
            const sent = Date.now();
            try {
                const res = await fetch(`${cfg.feedUrl}?${params}`, { headers: { Accept: 'application/json', 'X-GFS-Background': '1' }, credentials: 'same-origin', signal: this.controller.signal });
                if (res.status === 401 || res.status === 419 || res.redirected) throw this.fail('session', 'Your session has ended. Sign in again to continue monitoring. The orders are hidden until you do.');
                if (res.status === 403) throw this.fail('access', 'This account no longer has access to this station. The orders are hidden.');
                if (!res.ok) throw this.fail('server', `The portal could not prepare the orders (error ${res.status}).`);
                const data = await res.json();
                const received = Date.now();
                this.offset = Date.parse(data.server_time) - (sent + received) / 2;
                this.health = data.health;
                this.stations = data.stations || this.stations;
                if (data.settings) {
                    this.refresh = data.settings.refresh_seconds || this.refresh;
                    this.hiddenRefresh = data.settings.hidden_refresh_seconds || this.hiddenRefresh;
                    this.defaults = data.settings.default_thresholds || this.defaults;
                    this.prepDefaults = data.settings.default_prep_thresholds || this.prepDefaults;
                    this.receiptsOn = !!data.settings.screen_receipts;
                }
                if (!data.unchanged) {
                    this.cards = data.cards || [];
                    this.unassigned = data.unassigned;
                    this.truncated = !!data.truncated;
                    this.cardTotal = data.card_total || 0;
                    this.page = data.page || 1;
                    this.pages = data.pages || 1;
                    this.perPage = data.per_page || this.perPage;
                    this.sendReceipts();
                } else if (data.screen_seen) {
                    // Phase 6D: an unchanged board answered without a rebuild still brings each screen's last poll.
                    this.stations = this.stations.map((st) => (Object.prototype.hasOwnProperty.call(data.screen_seen, String(st.id))
                        ? { ...st, screen_seen_at: data.screen_seen[String(st.id)] } : st));
                }
                this.version = data.version;
                this.lastOk = received;
                this.loaded = true;
                this.failures = 0;
                this.error = null;
                this.errorKind = null;
            } catch (e) {
                this.failures += 1;
                if (e.name === 'AbortError') {
                    this.errorKind = 'timeout';
                    this.error = 'The portal did not answer within 10 seconds.';
                } else if (e.kind) {
                    this.errorKind = e.kind;
                    this.error = e.message;
                } else {
                    // fetch itself failed (network down, Wi-Fi lost, portal unreachable) or the reply was not readable
                    this.errorKind = 'connection';
                    this.error = 'This screen cannot reach the portal.';
                }
                if (this.errorKind === 'session' || this.errorKind === 'access') this.forgetBoard();
            } finally {
                clearTimeout(abort);
                this.inFlight = false;
                this.schedule();
            }
        },

        goPage(n) {
            const next = Math.min(this.pages, Math.max(1, n));
            if (next === this.page) return;
            this.page = next;
            this.version = null;
            this.poll(true);
        },

        search() {
            this.page = 1;
            this.version = null;
            this.poll(true);
        },

        setFilter(f) {
            const refetch = (f === 'unassigned') !== (this.filter === 'unassigned');
            this.filter = f;
            if (refetch) { this.page = 1; this.version = null; this.poll(true); }
        },

        // ── Time and state ──────────────────────────────────────────────────
        serverNow() { return this.tick + this.offset; },
        dataAge() { return this.lastOk === null ? null : (this.tick - this.lastOk) / 1000; },
        isStale() {
            const age = this.dataAge();
            return age === null || age > Math.max(3 * this.refresh, 20);
        },
        collectorState() { return this.health?.collector?.state || 'unavailable'; },
        notCurrent() { return this.isStale() || ['stale', 'unavailable'].includes(this.collectorState()); },

        // ── Phase 6E.2 (RM-08): plain-language state of this screen ─────────
        // Screen connection (this browser to the portal) and collection (the portal from Quinos) are separate states.
        connection() {
            if (this.errorKind === 'session') return 'Signed out';
            if (this.errorKind === 'access') return 'No access';
            if (this.error) return 'Reconnecting';
            if (!this.loaded) return 'Connecting';
            return this.isStale() ? 'Not current' : 'Live';
        },
        connectionTone() {
            const c = this.connection();
            if (c === 'Live') return 'bg-green-500';
            return ['Signed out', 'No access', 'Reconnecting'].includes(c) ? 'bg-red-500' : 'bg-amber-500';
        },
        confirmedLoss() { return this.errorKind === 'session' || this.errorKind === 'access'; },
        retryIn() { return this.nextTryAt === null ? null : Math.max(0, Math.ceil((this.nextTryAt - this.tick) / 1000)); },
        coverageInterrupted() {
            return !!this.health && this.health.coverage && !this.health.coverage.covered && !['stale', 'unavailable'].includes(this.collectorState());
        },
        // The station's workflow now (new work follows it; each item keeps the mode it was created with).
        stationMode() {
            if (this.mode === 'supervisor') return null;
            const s = this.stations.find((x) => String(x.id) === this.station) || null;
            if (!s) return null;
            if (s.operating_mode === 'observation') return 'observation';
            return this.phase4 && s.tracks_preparation ? 'preparation' : 'acknowledgement';
        },
        stationModeLabel() {
            return { observation: 'Observation only', acknowledgement: 'Acknowledgement only', preparation: 'Preparation tracking' }[this.stationMode()] || null;
        },
        stationModeHint() {
            return {
                observation: 'Orders are shown as Quinos sent them. Nothing is acknowledged or prepared here, and no waiting time is raised.',
                acknowledgement: 'Staff acknowledge each order. Preparation and readiness are not tracked.',
                preparation: 'Staff acknowledge, start and mark items ready.',
            }[this.stationMode()] || '';
        },
        emptyText() {
            if (['stale', 'unavailable'].includes(this.collectorState())) return 'No orders shown: kitchen data is not current.';
            if (this.stationMode() === 'observation') return 'No orders to show.';
            return this.status === 'active' ? 'No orders need action.' : 'No orders in this view.';
        },
        emptyHint() {
            if (['stale', 'unavailable'].includes(this.collectorState())) return 'Collection from Quinos has stopped, so new orders cannot appear. Use the paper tickets.';
            if (this.isStale()) return 'This screen has not refreshed recently: check the banner above.';
            if (this.coverageInterrupted()) return 'Monitoring coverage is interrupted, so an empty board does not mean nothing was sent.';
            if (this.stationMode() === 'observation') return 'This station is in observation only. Orders appear here when Quinos sends them; none needs action.';
            return 'New orders appear here within seconds of being collected from Quinos.';
        },

        stationOf(card) { return this.stations.find((x) => card.station && x.id === card.station.id) || null; },
        thresholds(card) { return this.stationOf(card)?.thresholds || this.defaults; },
        prepThresholds(card) { return this.stationOf(card)?.prep_thresholds || this.prepDefaults; },
        // Phase 5A: each item keeps the workflow mode it was created with; the station setting applies to new work.
        tracks(card) {
            if (!this.phase4) return false;
            const items = (card.items || []).filter((i) => i.progress);
            if (items.length) return items.some((i) => i.progress.tracking);
            const s = this.stationOf(card); return s ? s.tracks_preparation !== false : true;
        },
        recoveryText(r) {
            const names = { pending: 'requested', authorised: 'authorised', handed_off: 'handed off', outcome_unknown: 'outcome unknown',
                receipt_reported: 'copy reported received', confirmed: 'recovery confirmed', closed: 'closed' };
            return Object.entries(r.counts || {}).map(([k, n]) => n + ' ' + (names[k] || k)).join(' · ');
        },
        workflowNote(card) {
            const w = ((card.items || [])[0] || {}).progress?.workflow;
            if (!this.phase4 || !w || card.unassigned) return null;
            if (!w.recorded) return 'Mode not recorded: follows the current station setting';
            if (w.station_now && w.station_now !== w.mode) return w.mode === 'preparation' ? 'Kept: preparation tracking (as created)' : 'Kept: acknowledgement only (as created)';
            return null;
        },
        elapsed(item) {
            if (!item.eligible_at) return null;
            return (this.serverNow() - Date.parse(item.eligible_at)) / 1000;
        },
        liveState(item, card) {
            if (this.pending[item.work_item_id]) return 'saving';
            if (['cancel_notice', 'cancelled', 'acknowledged', 'preparing', 'ready', 'untimed'].includes(item.state)) return item.state;
            const e = this.elapsed(item);
            if (e === null) return 'untimed';
            if (e < 0) return 'scheduled';
            if (item.timing_basis === 'outside_coverage' || item.timing_basis === 'unavailable') return 'untimed';
            const t = this.thresholds(card);
            if (e >= t.overdue) return 'overdue';
            if (e >= t.warning) return 'warning';
            return 'normal';
        },
        // Preparation time against an approved threshold only (none configured: no warning is invented).
        prepElapsed(item) {
            const at = item.progress?.prep_started_at;
            return at ? (this.serverNow() - Date.parse(at)) / 1000 : null;
        },
        prepLate(item, card) {
            if (this.liveState(item, card) !== 'preparing') return null;
            const t = this.prepThresholds(card);
            const e = this.prepElapsed(item);
            if (e === null) return null;
            if (t.overdue > 0 && e >= t.overdue) return 'prep_overdue';
            if (t.warning > 0 && e >= t.warning) return 'prep_warning';
            return null;
        },
        cardState(card) {
            let worst = null;
            for (const i of this.flat(card)) {
                const s = this.liveState(i, card);
                if (s === 'saving') continue;
                if (worst === null || (STATE_RANK[s] ?? 0) > (STATE_RANK[worst] ?? 0)) worst = s;
            }
            return worst ?? 'saving';
        },
        // A card needs nothing more from the station: everything ready or voided, or acknowledged where preparation is not tracked.
        isDone(card) {
            const s = this.cardState(card);
            return SETTLED.includes(s) || (s === 'acknowledged' && !this.tracks(card));
        },
        matches(card) {
            const states = this.flat(card).map((i) => this.liveState(i, card));
            switch (this.status) {
                case 'active': return !this.isDone(card);
                case 'waiting': return states.some((s) => WAITING.includes(s) || s === 'scheduled');
                case 'preparing': return states.some((s) => s === 'acknowledged' || s === 'preparing');
                case 'ready': return card.items.some((i) => (i.progress?.ready || 0) > 0) || this.cardState(card) === 'ready';
                case 'cancel_notice': return states.includes('cancel_notice') || this.flat(card).some((i) => i.cancel);
                default: return true;
            }
        },
        setStatus(s) { this.status = s; },
        flat(card) {
            const out = [];
            for (const i of card.items) { out.push(i); for (const c of [...i.children, ...i.instructions]) out.push(c); }
            return out;
        },
        cardElapsed(card) {
            const times = this.flat(card).filter((i) => i.eligible_at && WAITING.includes(i.state)).map((i) => this.elapsed(i));
            return times.length ? Math.max(...times) : null;
        },

        visibleCards() {
            let list = this.cards;
            if (this.mode === 'supervisor' && this.filter !== 'all' && this.filter !== 'unassigned') {
                list = list.filter((c) => c.station && String(c.station.id) === this.filter);
            }
            list = list.filter((c) => this.matches(c));
            const rank = (c) => (this.isDone(c) ? 0 : (this.cardState(c) === 'cancel_notice' ? 3 : (WAITING.includes(this.cardState(c)) ? 2 : 1)));
            return [...list].sort((a, b) => {
                const ra = rank(a);
                const rb = rank(b);
                if (ra !== rb) return rb - ra;
                return String(a.eligible_at || '').localeCompare(String(b.eligible_at || ''));
            });
        },
        scheduledCards() { return this.visibleCards().filter((c) => this.cardState(c) === 'scheduled'); },

        // Items, not modifiers or instructions (those follow their item and are not portions of their own).
        counts() {
            const c = { waiting: 0, warning: 0, overdue: 0, scheduled: 0, untimed: 0, acknowledged: 0, preparing: 0, ready: 0, cancel_notice: 0, cancelled: 0 };
            for (const card of this.cards) {
                if (this.mode === 'supervisor' && this.filter !== 'all' && this.filter !== 'unassigned' && !(card.station && String(card.station.id) === this.filter)) continue;
                for (const i of card.items) {
                    const s = this.liveState(i, card);
                    if (WAITING.includes(s)) c.waiting += 1;
                    if (s in c) c[s] += 1;
                }
                for (const i of this.flat(card)) if (i !== undefined && !card.items.includes(i) && this.liveState(i, card) === 'cancel_notice') c.cancel_notice += 1;
            }
            return c;
        },
        stationCounts(st) {
            const c = { waiting: 0, warning: 0, overdue: 0 };
            for (const card of this.cards) {
                if (!card.station || card.station.id !== st.id) continue;
                for (const i of card.items) {
                    const s = this.liveState(i, card);
                    if (WAITING.includes(s)) c.waiting += 1;
                    if (s === 'warning' || s === 'overdue') c[s] += 1;
                }
            }
            return c;
        },
        screenOnline(st) {
            if (!st.screen_seen_at) return false;
            return (this.serverNow() - Date.parse(st.screen_seen_at)) / 1000 <= 60;
        },

        // ── Acknowledgement ─────────────────────────────────────────────────
        async ack(ids, via, key) {
            ids = ids.filter((id) => !this.pending[id]);
            if (!this.canAck || ids.length === 0) return;
            this.actions[key] ??= requestId(cfg.requestPrefix);
            ids.forEach((id) => { this.pending[id] = true; });
            try {
                const res = await fetch(cfg.ackUrl, {
                    method: 'POST', credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': cfg.csrf },
                    body: JSON.stringify({ ids, via, request_id: this.actions[key], version: this.version }),
                });
                if (res.status === 419 || res.status === 401) throw new Error('Signed out or the page expired: nothing was saved. Reload and sign in again.');
                const data = await res.json().catch(() => ({}));
                if (!res.ok && !data.results) throw new Error(res.status === 403 ? 'You may not acknowledge at this station.' : `Not saved (${res.status}).`);
                for (const r of data.results || []) {
                    if (r.result === 'already_acknowledged') this.notice(`Already acknowledged by ${r.by || 'someone else'} at ${this.fmtTime(r.at)}.`, 'info');
                    if (r.result === 'cancelled') this.notice('An item was voided in Quinos: nothing to acknowledge.', 'info');
                    if (r.result === 'not_permitted') this.notice('You may not acknowledge at this station.', 'error');
                    if (r.result === 'stale') this.notice(r.message || 'Changed since your screen refreshed. Check the card again.', 'error');
                }
                delete this.actions[key];
                this.version = null;
            } catch (e) {
                // Keep the request id: tapping again repeats the same request, which the server treats as one.
                this.notice(e.message || 'Not saved: connection lost. Tap again to retry.', 'error');
            } finally {
                ids.forEach((id) => { delete this.pending[id]; });
                this.poll(true);
            }
        },
        // ── Preparation (Phase 4) ───────────────────────────────────────────
        byId(card, ids) {
            const all = this.flat(card);
            return ids.map((id) => all.find((i) => i.work_item_id === id)).filter(Boolean);
        },
        remaining(item, what) {
            const p = item.progress;
            if (!p) return 0;
            return Math.max(0, Math.round(((p.active || 0) - (what === 'start' ? p.started : p.ready)) * 1000) / 1000);
        },
        async act(action, items, via, key, quantity = null) {
            items = items.filter((i) => !this.pending[i.work_item_id]);
            if (items.length === 0) return;
            this.actions[key] ??= requestId(cfg.requestPrefix);
            items.forEach((i) => { this.pending[i.work_item_id] = true; });
            try {
                const body = { action, via, request_id: this.actions[key], items: items.map((i) => ({ id: i.work_item_id, version: i.version })) };
                if (quantity !== null) body.quantity = quantity;
                const res = await fetch(cfg.progressUrl, {
                    method: 'POST', credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': cfg.csrf },
                    body: JSON.stringify(body),
                });
                if (res.status === 419 || res.status === 401) throw new Error('Signed out or the page expired: nothing was saved. Reload and sign in again.');
                if (res.status === 429) throw new Error('Too many actions from this account in one minute. Wait a moment, then tap again.');
                const data = await res.json().catch(() => ({}));
                if (!res.ok && !data.results) throw new Error(res.status === 403 ? 'You may not do this at this station.' : (data.message || `Not saved (${res.status}).`));
                const seen = new Set();
                for (const r of data.results || []) {
                    if (OK_RESULTS.includes(r.result)) continue;
                    const text = r.result === 'duplicate' ? 'Already saved (repeated tap).' : (r.result === 'not_permitted' ? 'You may not do this at this station.' : (r.message || `Not saved: ${r.result}.`));
                    if (seen.has(text)) continue;
                    seen.add(text);
                    this.notice(text, ['duplicate', 'already_ready', 'already_confirmed'].includes(r.result) ? 'info' : 'error');
                }
                delete this.actions[key];
                this.version = null;
            } catch (e) {
                this.notice(e.message || 'Not saved: connection lost. Tap again to retry.', 'error');
            } finally {
                items.forEach((i) => { delete this.pending[i.work_item_id]; });
                this.poll(true);
            }
        },
        cardAct(card, action, key) {
            const items = this.byId(card, card.action_ids?.[action] || []);
            return this.act(action, items, 'order', key + card.key);
        },

        // Supervisor correction: the form shows the state it was opened from; a change made meanwhile is refused.
        openCorrection(item, card) {
            const p = item.progress || { started: 0, ready: 0, active: item.quantity_sent };
            this.correction = { item, card, id: item.work_item_id, version: item.version, status: item.status === 'pending' ? 'acknowledged' : item.status,
                qty_started: p.started, qty_ready: p.ready, active: p.active, reason: '', resolve_review: false, error: null, saving: false, key: 'x' + item.work_item_id + '-' + item.version };
        },
        async submitCorrection() {
            const c = this.correction;
            if (!c || c.saving) return;
            if ((c.reason || '').trim().length < 5) { c.error = 'Give a reason (at least 5 characters).'; return; }
            c.saving = true;
            c.error = null;
            this.actions[c.key] ??= requestId(cfg.requestPrefix);
            try {
                const res = await fetch(cfg.correctUrl, {
                    method: 'POST', credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': cfg.csrf },
                    body: JSON.stringify({ id: c.id, version: c.version, status: c.status, qty_started: Number(c.qty_started), qty_ready: Number(c.qty_ready),
                        resolve_review: !!c.resolve_review, reason: c.reason.trim(), request_id: this.actions[c.key] }),
                });
                if (res.status === 419 || res.status === 401) throw new Error('Signed out or the page expired: nothing was saved. Reload and sign in again.');
                const data = await res.json().catch(() => ({}));
                if (['corrected', 'reopened', 'duplicate'].includes(data.result)) {
                    delete this.actions[c.key];
                    this.notice(data.result === 'reopened' ? 'Reopened. The earlier ready record stays in the history.' : 'Correction saved. The earlier record stays in the history.', 'info');
                    this.correction = null;
                    this.version = null;
                    this.poll(true);
                    return;
                }
                if (data.result === 'stale') delete this.actions[c.key];
                c.error = data.message || (res.status === 403 ? 'You may not correct progress at this station.' : `Not saved (${data.result || res.status}).`);
            } catch (e) {
                c.error = e.message || 'Not saved: connection lost. Try again.';
            } finally {
                c.saving = false;
            }
        },

        // Screen receipts: which items this screen received (first time only; no row per poll).
        async sendReceipts() {
            if (!this.receiptsOn || this.mode === 'supervisor' || !cfg.receiptsUrl) return;
            const ids = [];
            for (const card of this.cards) for (const i of this.flat(card)) {
                if (i.progress && !i.progress.screen_seen_at && !this.receiptSent.has(i.work_item_id)) ids.push(i.work_item_id);
            }
            if (ids.length === 0) return;
            const batch = ids.slice(0, 300);
            batch.forEach((id) => this.receiptSent.add(id));
            try {
                const res = await fetch(cfg.receiptsUrl, {
                    method: 'POST', credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': cfg.csrf, 'X-GFS-Background': '1' },
                    body: JSON.stringify({ ids: batch }),
                });
                if (!res.ok) throw new Error(String(res.status));
            } catch (e) {
                batch.forEach((id) => this.receiptSent.delete(id));   // retried with a later refresh
            }
        },

        notice(text, type) {
            this.noticeStack.add(type === 'error' ? 'error' : 'info', text);
        },
        dismissNotice(id) { this.noticeStack.dismiss(id); },
        holdNotice(id, reason, on) { this.noticeStack.hold(id, reason, on); },
        noticeBlurred(id, event) {
            if (!event.currentTarget.contains(event.relatedTarget)) this.holdNotice(id, 'focus', false);
        },

        // ── Formatting ──────────────────────────────────────────────────────
        fmtDuration,
        fmtTime(iso) { return fmtTime(iso, this.tz); },
        qty(n) {
            if (n === null || n === undefined) return '—';
            return Number.isInteger(n) ? String(n) : String(Math.round(n * 1000) / 1000);
        },
        stateLabel(s) {
            return { overdue: 'Overdue', warning: 'Waiting long', normal: 'Waiting', untimed: 'Waiting · time unknown', scheduled: 'Scheduled',
                acknowledged: 'Acknowledged', preparing: 'Preparing', ready: 'Ready', cancel_notice: 'CANCELLED — confirm', cancelled: 'Voided',
                saving: 'Saving…' }[s] || s;
        },
        progressText(item) {
            const p = item.progress;
            if (!p) return '';
            const notStarted = Math.max(0, Math.round((p.active - p.started) * 1000) / 1000);
            const parts = [];
            if (p.ready > 0) parts.push(`${this.qty(p.ready)} ready`);
            if (p.preparing > 0) parts.push(`${this.qty(p.preparing)} preparing`);
            if (notStarted > 0 && (p.started > 0 || item.status !== 'pending')) parts.push(`${this.qty(notStarted)} not started`);
            if (!parts.length) return '';
            // Recorded progress is never reduced when Quinos lowers the quantity afterwards.
            if (p.active <= 0) return `Cancelled after ${parts.join(' · ')} (kept on record)`;
            if (p.started > p.active) return `${parts.join(' · ')} · only ${this.qty(p.active)} still required`;
            return `${parts.join(' · ')} of ${this.qty(p.active)}`;
        },
        fullscreen() {
            const el = document.documentElement;
            if (!document.fullscreenElement && el.requestFullscreen) el.requestFullscreen().catch(() => {});
            else if (document.exitFullscreen) document.exitFullscreen().catch(() => {});
        },
    }));
}
