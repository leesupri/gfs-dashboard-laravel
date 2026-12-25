// resources/js/pages/kitchen-service.js
//
// Pass collection view and runner page (docs/kitchen-operations/phase6b-implementation.md, sections 6-7).
// Polls the portal's own service feeds (application database only; never Quinos), with the monitor's rules:
//  - one request at a time; the next poll is scheduled only after the previous one finished;
//  - a hidden tab polls slowly, a visible tab refreshes at once, a reconnect refreshes once;
//  - after a failure the last good data stays on screen, marked as not current; retries back off;
//  - an unchanged feed version gets a tiny reply.
// Actions: every submission carries the version and fingerprint of each item AS SHOWN, and one request id.
// The server saves all or nothing: a stale selection (newly cancelled, changed or already collected
// portions) is refused and the sheet is refreshed with what is current; changed items are marked and must be
// checked again. A repeated submission (double tap, retry after a lost reply) reuses the same request id and
// is recognised, never applied twice. No checkbox passes a cancellation, quantity, permission or destination
// rule: while collection from Quinos is stale, new collection is blocked and food already taken is recorded
// only as provisional (with a note, for a supervisor); after a table change the runner names the table.

function qty(n) {
    if (n === null || n === undefined) return '—';
    const v = Number(n);
    return Number.isInteger(v) ? String(v) : String(Math.round(v * 1000) / 1000);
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

function fmtDuration(s) {
    if (s === null || s === undefined || !Number.isFinite(s)) return '—';
    s = Math.max(0, Math.floor(s));
    if (s < 60) return `${s}s`;
    const m = Math.floor(s / 60);
    if (m < 60) return `${m} min`;
    return `${Math.floor(m / 60)}h ${String(m % 60).padStart(2, '0')}m`;
}

// The reply did not say whether the request was saved. The same request id is kept, so sending it again is safe.
import { DURATION } from '../notifications';

const UNCONFIRMED = 'Could not confirm whether this was saved. Try again: the same request can never be saved twice.';

function requestId() {
    try { return crypto.randomUUID(); } catch (e) { return `r-${Date.now()}-${Math.random().toString(36).slice(2, 12)}`; }
}

const ACTION_LABEL = {
    collect: 'Collect', serve: 'Served', handover: 'Handed over', serve_direct: 'Served directly', return: 'Return to pass',
    release: 'Fit to deliver again', withdraw: 'Withdraw return', problem: 'Report a problem', incorrect_delivery: 'Incorrect delivery',
    complaint: 'Guest complaint', resolve: 'Resolve review', correct: 'Correct record',
};

const CONFIRM_TEXT = {
    checked_at_pass: 'I checked the food at the pass (a station records acknowledgement only).',
    direct_confirmed: 'The food was served directly to the guest (no collection step).',
    fit_to_deliver: 'Checked at the pass: the returned food may be delivered again.',
    settle_excess: 'The portions beyond the active quantity were reviewed.',
};

// Actions that need the person handling the food on a shared screen.
const HANDLED = ['collect', 'serve', 'handover', 'serve_direct', 'return', 'problem', 'incorrect_delivery', 'complaint'];
// Refusals after which the sheet is refreshed and every item checked again against what is current.
const REVALIDATE = ['stale', 'source_stale', 'cancellation_conflict', 'source_uncertain', 'destination_conflict', 'not_found', 'nothing_to_collect',
    'nothing_in_hand', 'quantity_exceeds', 'holder_changed', 'not_yours', 'supervisor_review', 'not_releasable', 'nothing_returned'];
const QUANTITY = { collect: 'waiting', serve_direct: 'waiting', serve: 'in_hand', handover: 'in_hand', return: 'in_hand', release: 'return_pending', withdraw: 'return_pending' };

export default function registerKitchenService(Alpine) {
    Alpine.data('kitchenService', (cfg) => ({
        cfg,
        view: cfg.via === 'runner' ? 'runner' : 'collection',
        refresh: cfg.refresh || 5,
        hiddenRefresh: 60,
        data: null,
        version: null,
        page: 1,                // Phase 6D: collection orders are reachable page by page
        loaded: false,
        lastOk: null,
        failures: 0,
        error: null,
        inFlight: false,
        offset: 0,
        tick: Date.now(),
        timer: null,
        filters: { q: '', station: '', filter: 'all' },
        selected: {},           // line -> true (collection view)
        sheet: null,            // the open action sheet
        toast: null,
        handlerId: '',          // shared screen: the person handling the food (kept between actions until cleared)

        init() {
            try { this.handlerId = sessionStorage.getItem('gfs-service-handler') || ''; } catch (e) { /* private mode */ }
            this.poll();
            setInterval(() => { this.tick = Date.now(); }, 1000);
            document.addEventListener('visibilitychange', () => { if (!document.hidden) this.poll(true); else this.schedule(); });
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
            const p = new URLSearchParams();
            if (this.view === 'collection') for (const [k, v] of Object.entries(this.filters)) if (String(v).trim() !== '' && !(k === 'filter' && v === 'all')) p.set(k, String(v).trim());
            if (this.view === 'collection' && this.page > 1) p.set('page', String(this.page));
            if (this.version && !force) p.set('since', this.version);
            return p;
        },
        async poll(force = false) {
            if (this.inFlight) return;
            clearTimeout(this.timer);
            this.inFlight = true;
            const controller = new AbortController();
            const abort = setTimeout(() => controller.abort(), 10000);
            const sent = Date.now();
            try {
                const res = await fetch(`${cfg.feedUrl}?${this.params(force)}`, { headers: { Accept: 'application/json', 'X-GFS-Background': '1' }, credentials: 'same-origin', signal: controller.signal });
                if (res.status === 401 || res.status === 419 || res.redirected) throw new Error('Signed out: sign in again to continue.');
                if (res.status === 403) throw new Error('Access to this page (or this filter) was removed.');
                if (!res.ok) throw new Error(`The portal answered ${res.status}.`);
                const d = await res.json();
                const received = Date.now();
                this.offset = Date.parse(d.server_time) - (sent + received) / 2;
                if (d.settings) {
                    this.refresh = d.settings.refresh_seconds || this.refresh;
                    this.hiddenRefresh = d.settings.hidden_refresh_seconds || this.hiddenRefresh;
                }
                if (!d.unchanged) {
                    this.data = d;
                    this.page = d.page || 1;
                    this.pruneSelection();
                } else if (this.data) {
                    this.data.health = d.health;
                    this.data.provisional = d.provisional;
                }
                this.version = d.version;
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
        apply() { this.page = 1; this.version = null; this.poll(true); },
        goPage(n) {
            const next = Math.min(this.data?.pages || 1, Math.max(1, n));
            if (next === this.page) return;
            this.page = next; this.version = null; this.poll(true);
        },
        setFilter(f) { this.filters.filter = f; this.apply(); },

        // ── Time and state ──────────────────────────────────────────────────
        serverNow() { return this.tick + this.offset; },
        dataAge() { return this.lastOk === null ? null : (this.tick - this.lastOk) / 1000; },
        isStale() { const a = this.dataAge(); return a === null || a > Math.max(3 * this.refresh, 20); },
        notCurrent() { return this.isStale() || !!this.data?.provisional || !!this.error; },
        elapsed(iso) { return iso ? (this.serverNow() - Date.parse(iso)) / 1000 : null; },
        minutes(iso) { const e = this.elapsed(iso); return e === null ? null : Math.max(0, Math.floor(e / 60)); },
        qty, fmtDuration, fmtTime(iso) { return fmtTime(iso, cfg.tz); },
        groups() { return this.data?.groups || []; },
        thresholds() { return this.data?.settings?.thresholds || { waiting: 5, overdue: 10, delivery_waiting: 5, delivery_overdue: 10 }; },
        waitLevel(i) {
            if (!i.ready_since || Number(i.service.waiting) <= 0) return null;
            const m = this.minutes(i.ready_since); const t = this.thresholds();
            return m >= t.overdue ? 'overdue' : (m >= t.waiting ? 'waiting' : 'ready');
        },
        deliveryLevel(i) {
            if (!i.collected_at || Number(i.service.in_hand) <= 0) return null;
            const m = this.minutes(i.collected_at); const t = this.thresholds();
            return m >= t.delivery_overdue ? 'overdue' : (m >= t.delivery_waiting ? 'waiting' : 'in_hand');
        },
        tableLabel(g) {
            const now = g.table.now; const was = g.table.at_send;
            if (now && was && now !== was) return `${now} (was ${was})`;
            return now || was || '—';
        },
        stateTone(s) {
            return {
                ready_for_collection: 'border-green-600 bg-green-50 text-green-900', partially_collected: 'border-sky-500 bg-sky-50 text-sky-900',
                collected: 'border-indigo-400 bg-indigo-50 text-indigo-900', partially_served: 'border-sky-500 bg-sky-50 text-sky-900',
                served: 'border-gray-300 bg-white text-gray-700', handed_over: 'border-gray-300 bg-white text-gray-700',
                returned_to_pass: 'border-amber-500 bg-amber-50 text-amber-900', supervisor_review: 'border-red-500 bg-red-50 text-red-900',
                not_ready: 'border-dashed border-gray-300 bg-white text-gray-700', cancelled: 'border-dashed border-gray-300 bg-white text-gray-500',
            }[s] || 'border-gray-300 bg-white';
        },
        stateIcon(s) {
            return { ready_for_collection: '✓', partially_collected: '◑', collected: '⇢', partially_served: '◕', served: '✓✓', handed_over: '✓✓',
                returned_to_pass: '↩', supervisor_review: '!', not_ready: '…', cancelled: '–' }[s] || '•';
        },

        // ── Selection (collection view) ─────────────────────────────────────
        items() { return this.groups().flatMap((g) => g.items.map((i) => ({ ...i, group: g }))); },
        findItem(line) { return this.items().find((i) => i.line === line) || null; },
        selectable(i) { return !!i.actions.collect && !i.actions.provisional_only; },
        toggle(i) { if (!this.selectable(i)) return; this.selected = { ...this.selected, [i.line]: !this.selected[i.line] }; },
        isSelected(i) { return !!this.selected[i.line]; },
        selectedItems() { return this.items().filter((i) => this.selected[i.line] && this.selectable(i)); },
        selectAll(g) {
            const s = { ...this.selected };
            for (const i of g.items) if (this.selectable(i)) s[i.line] = true;
            this.selected = s;
        },
        clearSelection() { this.selected = {}; },
        // A newly cancelled, changed or already collected item leaves the selection when the feed refreshes.
        pruneSelection() {
            const keep = {};
            for (const i of this.items()) if (this.selected[i.line] && this.selectable(i)) keep[i.line] = true;
            this.selected = keep;
        },

        // ── Action sheet ────────────────────────────────────────────────────
        label(a) { return ACTION_LABEL[a] || a; },
        open(action, list, extra = {}) {
            const items = (Array.isArray(list) ? list : [list]).map((i) => this.sheetItem(action, i));
            this.sheet = {
                action, items, requestId: requestId(), busy: false, error: null, results: null,
                reason: '', kind: '', confirm: {}, needConfirm: this.initialConfirm(action, items), settle: false, resolveReview: false,
                fromHolder: extra.fromHolder || '', target: extra.target || null, bulk: items.length > 1,
                // Collection stale: only food ALREADY taken can be recorded, as provisional, with a note (never a normal collection).
                alreadyTaken: !!extra.alreadyTaken, offerTaken: !!extra.alreadyTaken,
            };
            this.$nextTick(() => document.getElementById('ks-sheet')?.focus());
        },
        sheetItem(action, i) {
            const field = QUANTITY[action];
            const mine = i.holders ? (i.holders.find((h) => h.id === cfg.me.id)?.quantity ?? null) : null;
            let max = field ? Number(i.service[field]) : null;
            if ((action === 'serve' || action === 'handover' || action === 'return') && !cfg.seesOthers && mine !== null) max = Number(mine);
            return { line: i.line, description: i.description, version: i.service.version, fingerprint: i.service.fingerprint, max,
                quantity: max, table: i.group ? this.tableLabel(i.group) : '', order: i.group ? i.group.send.order_no : null, gate: i.service.gate,
                confirm: i.service.confirm, modifiers: i.modifiers, instructions: i.instructions, cancellation: i.cancellation,
                stations: (i.stations || []).map((st) => st.id).filter(Boolean), changed: false,
                // After a table change: the table it was served at, named per item (the bill's table now), never a bare checkbox.
                needDest: false, destTable: '', destFree: false, destConfirmed: false };
        },
        initialConfirm(action, items) {
            const need = new Set();
            if (action === 'collect' || action === 'serve_direct') for (const it of items) if (it.confirm && it.gate !== 'source_stale') need.add(it.confirm);
            if (action === 'serve_direct') need.add('direct_confirmed');
            if (action === 'release') need.add('fit_to_deliver');
            return [...need];
        },
        confirmText(k) { return CONFIRM_TEXT[k] || k; },
        needsHandler() { return cfg.shared && this.sheet && HANDLED.includes(this.sheet.action); },
        // Shared screen: authorised station personnel only, assigned to every station of every item in the sheet.
        handlers() {
            if (!cfg.handlers || !this.sheet) return [];
            const a = this.sheet.action;
            const key = a === 'serve_direct' ? 'serve' : (['problem', 'incorrect_delivery', 'complaint'].includes(a) ? 'return' : a);
            const need = [...new Set(this.sheet.items.flatMap((it) => it.stations || []))];
            return (cfg.handlers[key] || []).filter((h) => need.every((sid) => (h.stations || []).includes(sid)));
        },
        needsReason() { return this.sheet && (['withdraw', 'incorrect_delivery', 'complaint', 'correct', 'resolve'].includes(this.sheet.action) || this.sheet.alreadyTaken); },
        sheetTotal() { return this.sheet ? this.sheet.items.reduce((s, i) => s + (Number(i.quantity) || 0), 0) : 0; },
        canSubmit() {
            const s = this.sheet;
            if (!s || s.busy) return false;
            if (this.needsHandler() && !this.handlerId) return false;
            if (s.action === 'return' && !s.kind) return false;
            if (s.action === 'problem' && !s.kind) return false;
            if ((this.needsReason() || (s.action === 'return' && s.kind === 'other')) && s.reason.trim().length < 3) return false;
            for (const k of s.needConfirm) if (!s.confirm[k]) return false;
            if (this.needsHandler() && this.handlerId && !this.handlers().some((h) => String(h.id) === String(this.handlerId))) return false;
            for (const it of s.items) if (it.max !== null && (Number(it.quantity) <= 0 || Number(it.quantity) > it.max + 1e-9)) return false;
            for (const it of s.items) if (it.needDest && (!it.destConfirmed || !String(it.destTable).trim())) return false;
            return true;
        },
        close() { this.sheet = null; },
        async submit() {
            const s = this.sheet;
            if (!this.canSubmit()) return;
            s.busy = true; s.error = null;
            if (cfg.shared && this.handlerId) { try { sessionStorage.setItem('gfs-service-handler', this.handlerId); } catch (e) { /* ignore */ } }
            const body = {
                action: s.action, request_id: s.requestId, via: cfg.via,
                items: s.items.map((it) => ({ line: it.line, version: it.version, fingerprint: it.fingerprint,
                    quantity: it.max === null ? null : (Math.abs(Number(it.quantity) - it.max) < 1e-9 ? null : Number(it.quantity)),
                    ...(it.needDest && it.destConfirmed ? { destination_table: String(it.destTable).trim() } : {}) })),
                confirm: s.confirm,
            };
            if (this.needsHandler()) body.handler_id = Number(this.handlerId);
            if (s.reason.trim()) body.reason = s.reason.trim();
            if (s.kind) body.kind = s.kind;
            if (s.fromHolder) body.from_holder = Number(s.fromHolder);
            if (s.action === 'resolve' && s.settle) body.settle_excess = true;
            if (s.alreadyTaken && (s.action === 'collect' || s.action === 'serve_direct')) body.already_taken = true;
            if (s.action === 'correct') { body.target = s.target; body.resolve_review = !!s.resolveReview; }
            try {
                const res = await fetch(cfg.actUrl, { method: 'POST', credentials: 'same-origin',
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': cfg.csrf || '' },
                    body: JSON.stringify(body) });
                if (res.status === 419 || res.status === 401) throw new Error('Signed out or the page expired: reload and sign in again. Nothing was saved.');
                if (res.status === 429) throw new Error('Too many actions in a minute: wait a moment. Nothing was saved.');
                const r = await res.json().catch(() => ({}));
                if (res.status === 422) throw new Error(Object.values(r.errors || {}).flat()[0] || 'Check the values. Nothing was saved.');
                // A server error or an unreadable reply does not say whether it was saved: never claim "nothing was saved".
                if (res.status >= 500 || !r.result) throw new Error(UNCONFIRMED);
                if (r.result === 'applied' || r.result === 'duplicate') { this.saved(s, r); return; }
                if (r.result === 'busy') {
                    // Nothing was saved (the items were held by another request): same request id, retry is safe.
                    s.results = r.results || [];
                    s.error = r.message || 'Busy: nothing was saved. Try again.';
                    return;
                }
                if (r.result === 'unknown_outcome') {
                    // Never resent automatically: look the request id up (read-only) and say what is known.
                    s.error = 'Checking whether it was saved...';
                    const o = await this.outcome(s);
                    if (o && o.result === 'applied') { this.saved(s, { ...o, result: 'applied', reconciled: true, applied: (o.results || []).length }); return; }
                    s.results = [];
                    s.error = o && o.result === 'not_saved' ? 'Not saved (checked). Send it again: it cannot be saved twice.' : (r.message || UNCONFIRMED);
                    return;
                }
                // Refused: nothing was saved. Show why, ask for what is missing, refresh what is current.
                s.results = r.results || [];
                s.error = r.message || 'Nothing was saved.';
                const ask = s.results.map((x) => x.confirm).filter((k) => k && k !== 'destination_table');
                for (const k of ask) if (!s.needConfirm.includes(k)) s.needConfirm.push(k);
                if (s.results.some((x) => x.record_as_taken)) s.offerTaken = true;
                const dest = {};
                for (const x of s.results) if (x.confirm === 'destination_table') dest[x.line] = x;
                if (s.results.some((x) => REVALIDATE.includes(x.result))) {
                    // Revalidate: refresh, rebuild every item from what is current, mark what changed, drop what is gone.
                    this.version = null;
                    await this.poll(true);
                    s.items = s.items.map((it) => {
                        const now = this.findItem(it.line);
                        if (!now) return { ...it, max: 0, quantity: 0 };
                        const fresh = this.sheetItem(s.action, now);
                        return { ...fresh, quantity: Math.min(Number(it.quantity), fresh.max ?? Infinity), changed: fresh.fingerprint !== it.fingerprint,
                            needDest: it.needDest, destTable: it.destTable, destFree: it.destFree, destConfirmed: false };
                    }).filter((it) => it.max === null || it.max > 0);
                    s.requestId = requestId();   // a new decision on new data
                }
                s.items = s.items.map((it) => dest[it.line] ? { ...it, needDest: true, destFree: dest[it.line].result === 'destination_required',
                    destTable: dest[it.line].table_now || it.destTable || '', destConfirmed: false } : it);
            } catch (e) {
                // The reply was lost or refused before the server: the same request id makes a retry safe.
                s.error = e.message || UNCONFIRMED;
            } finally {
                if (this.sheet) this.sheet.busy = false;
            }
        },
        saved(s, r) {
            this.toast = { ok: true, text: r.result === 'duplicate' ? 'Already saved (nothing saved twice).'
                : r.reconciled ? `${this.label(s.action)}: saved (confirmed after the connection dropped).`
                    : `${this.label(s.action)}: saved for ${r.applied} item(s)${r.provisional ? ' as PROVISIONAL (collection from Quinos is stale; not verified)' : ''}.` };
            this.sheet = null;
            this.clearSelection();
            this.apply();
            setTimeout(() => { this.toast = null; }, DURATION.success);   // Phase 6E.3B: the portal's success time
        },
        // Read-only reconciliation of an unknown outcome: up to 3 lookups of the same request id, never a resend.
        async outcome(s) {
            for (let i = 0; i < 3; i++) {
                await new Promise((ok) => setTimeout(ok, 1200 * (i + 1)));
                try {
                    const res = await fetch(cfg.outcomeUrl, { method: 'POST', credentials: 'same-origin',
                        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': cfg.csrf || '', 'X-GFS-Background': '1' },
                        body: JSON.stringify({ lines: s.items.map((it) => it.line), request_id: s.requestId }) });
                    if (res.ok) return await res.json();
                } catch (e) { /* try again */ }
            }
            return null;
        },
        resultText(line) {
            const r = this.sheet?.results?.find((x) => x.line === line);
            return r ? r.message : null;
        },
        fullscreen() {
            const el = document.documentElement;
            if (document.fullscreenElement) document.exitFullscreen?.();
            else el.requestFullscreen?.().catch(() => {});
        },
    }));
}
