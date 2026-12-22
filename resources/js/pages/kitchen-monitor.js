// resources/js/pages/kitchen-monitor.js
//
// Live Kitchen Monitor (docs/kitchen-operations/phase3-implementation.md).
// Polls the portal's own feed (application database only; never Quinos):
//  - one request at a time: a poll never starts while another is in flight;
//  - the next poll is scheduled only after the previous one finished;
//  - a hidden tab polls slowly (hidden_refresh_seconds); a visible tab refreshes at once;
//  - after a failure the last good data stays on screen, marked as not current, with the
//    time of the last successful refresh; retries back off up to 60 s;
//  - an unchanged feed version gets a tiny reply (health and counts only).
// Elapsed times tick every second from the server clock (offset corrected), never the
// device clock alone.

const STATE_RANK = { overdue: 6, warning: 5, normal: 4, untimed: 3, scheduled: 2, acknowledged: 1, cancelled: 0 };
const WAITING = ['normal', 'warning', 'overdue', 'untimed'];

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
        refresh: cfg.refresh || 5,
        tz: cfg.tz || null,
        hiddenRefresh: 60,
        cards: [],
        stations: [],
        unassigned: null,
        health: null,
        defaults: { warning: 120, overdue: 300 },
        version: null,
        truncated: false,
        cardTotal: 0,
        loaded: false,
        lastOk: null,           // client time of the last successful refresh
        failures: 0,
        error: null,
        inFlight: false,
        offset: 0,              // server clock - client clock (ms)
        tick: Date.now(),
        q: '',
        filter: cfg.mode === 'supervisor' ? 'all' : String(cfg.station),
        showDone: cfg.mode === 'supervisor',
        pending: {},            // work item id -> true while an acknowledgement is being sent
        actions: {},            // action key -> request id (a retried tap reuses its id)
        notices: [],
        timer: null,
        controller: null,

        init() {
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

        async poll(force = false) {
            if (this.inFlight) return;        // never overlap
            clearTimeout(this.timer);
            this.inFlight = true;
            this.controller = new AbortController();
            const abort = setTimeout(() => this.controller.abort(), 10000);
            const params = new URLSearchParams({ station: this.mode === 'supervisor' ? (this.filter === 'unassigned' ? 'unassigned' : 'all') : this.station });
            if (this.mode !== 'supervisor') params.set('screen', '1');
            if (this.mode === 'supervisor' && this.q.trim() !== '') params.set('q', this.q.trim());
            if (this.version && !force) params.set('since', this.version);
            const sent = Date.now();
            try {
                const res = await fetch(`${cfg.feedUrl}?${params}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: this.controller.signal });
                if (res.status === 401 || res.status === 419 || res.redirected) throw new Error('Signed out: sign in again to continue monitoring.');
                if (res.status === 403) throw new Error('Access to this station was removed.');
                if (!res.ok) throw new Error(`The portal answered ${res.status}.`);
                const data = await res.json();
                const received = Date.now();
                this.offset = Date.parse(data.server_time) - (sent + received) / 2;
                this.health = data.health;
                this.stations = data.stations || this.stations;
                if (data.settings) {
                    this.refresh = data.settings.refresh_seconds || this.refresh;
                    this.hiddenRefresh = data.settings.hidden_refresh_seconds || this.hiddenRefresh;
                    this.defaults = data.settings.default_thresholds || this.defaults;
                }
                if (!data.unchanged) {
                    this.cards = data.cards || [];
                    this.unassigned = data.unassigned;
                    this.truncated = !!data.truncated;
                    this.cardTotal = data.card_total || 0;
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

        search() {
            this.version = null;
            this.poll(true);
        },

        setFilter(f) {
            const refetch = (f === 'unassigned') !== (this.filter === 'unassigned');
            this.filter = f;
            if (refetch) { this.version = null; this.poll(true); }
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

        thresholds(card) {
            const s = this.stations.find((x) => card.station && x.id === card.station.id);
            return s?.thresholds || this.defaults;
        },
        elapsed(item) {
            if (!item.eligible_at) return null;
            return (this.serverNow() - Date.parse(item.eligible_at)) / 1000;
        },
        liveState(item, card) {
            if (this.pending[item.work_item_id] && item.state !== 'acknowledged') return 'acknowledging';
            if (['cancelled', 'acknowledged', 'untimed'].includes(item.state)) return item.state;
            const e = this.elapsed(item);
            if (e === null) return 'untimed';
            if (e < 0) return 'scheduled';
            if (item.timing_basis === 'outside_coverage' || item.timing_basis === 'unavailable') return 'untimed';
            const t = this.thresholds(card);
            if (e >= t.overdue) return 'overdue';
            if (e >= t.warning) return 'warning';
            return 'normal';
        },
        cardState(card) {
            let worst = 'cancelled';
            let anyPending = false;
            for (const i of this.flat(card)) {
                const s = this.liveState(i, card);
                if (!['acknowledged', 'cancelled'].includes(s)) anyPending = true;
                if (s === 'acknowledging') continue;
                if ((STATE_RANK[s] ?? 0) > (STATE_RANK[worst] ?? 0)) worst = s;
            }
            if (!anyPending) return this.flat(card).some((i) => i.state === 'acknowledged' || this.pending[i.work_item_id]) ? 'acknowledged' : 'cancelled';
            return worst;
        },
        flat(card) {
            const out = [];
            for (const i of card.items) { out.push(i); for (const c of [...i.children, ...i.instructions]) out.push(c); }
            return out;
        },
        cardElapsed(card) {
            const times = this.flat(card).filter((i) => i.eligible_at && !['acknowledged', 'cancelled'].includes(i.state)).map((i) => this.elapsed(i));
            return times.length ? Math.max(...times) : null;
        },

        visibleCards() {
            let list = this.cards;
            if (this.mode === 'supervisor' && this.filter !== 'all' && this.filter !== 'unassigned') {
                list = list.filter((c) => c.station && String(c.station.id) === this.filter);
            }
            if (!this.showDone) list = list.filter((c) => !['acknowledged', 'cancelled'].includes(this.cardState(c)));
            return [...list].sort((a, b) => {
                const wa = WAITING.includes(this.cardState(a)) ? 1 : 0;
                const wb = WAITING.includes(this.cardState(b)) ? 1 : 0;
                if (wa !== wb) return wb - wa;
                return String(a.eligible_at || '').localeCompare(String(b.eligible_at || ''));
            });
        },
        scheduledCards() { return this.visibleCards().filter((c) => this.cardState(c) === 'scheduled'); },

        counts() {
            const c = { waiting: 0, warning: 0, overdue: 0, scheduled: 0, untimed: 0, acknowledged: 0 };
            for (const card of this.cards) {
                if (this.mode === 'supervisor' && this.filter !== 'all' && this.filter !== 'unassigned' && !(card.station && String(card.station.id) === this.filter)) continue;
                for (const i of this.flat(card)) {
                    const s = this.liveState(i, card);
                    if (WAITING.includes(s)) c.waiting += 1;
                    if (s in c) c[s] += 1;
                }
            }
            return c;
        },
        stationCounts(st) {
            const c = { waiting: 0, warning: 0, overdue: 0 };
            for (const card of this.cards) {
                if (!card.station || card.station.id !== st.id) continue;
                for (const i of this.flat(card)) {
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
                if (res.status === 419) throw new Error('Your session expired. Reload the page and sign in again.');
                const data = await res.json().catch(() => ({}));
                if (!res.ok && !data.results) throw new Error(res.status === 403 ? 'You may not acknowledge at this station.' : `Not saved (${res.status}).`);
                for (const r of data.results || []) {
                    if (r.result === 'already_acknowledged') this.notice(`Already acknowledged by ${r.by || 'someone else'} at ${this.fmtTime(r.at)}.`, 'info');
                    if (r.result === 'cancelled') this.notice('An item was voided in Quinos: nothing to acknowledge.', 'info');
                    if (r.result === 'not_permitted') this.notice('You may not acknowledge at this station.', 'error');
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
        notice(text, type) {
            const id = Date.now() + Math.random();
            this.notices.push({ id, text, type });
            setTimeout(() => { this.notices = this.notices.filter((n) => n.id !== id); }, 6000);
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
                acknowledged: 'Acknowledged', cancelled: 'Voided', acknowledging: 'Saving…' }[s] || s;
        },
        fullscreen() {
            const el = document.documentElement;
            if (!document.fullscreenElement && el.requestFullscreen) el.requestFullscreen().catch(() => {});
            else if (document.exitFullscreen) document.exitFullscreen().catch(() => {});
        },
    }));
}
