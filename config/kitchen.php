<?php

/*
|--------------------------------------------------------------------------
| Kitchen Operations Monitor (docs/kitchen-operations/)
|--------------------------------------------------------------------------
|
| Phase 1: read-only shadow collector. Every automatic feature is OFF by default.
| Quinos is only ever read (SELECT), through a connection cloned from reports_mysql.
|
| Gates G1-G3 (docs/kitchen-operations/production-verification.md) must be signed off
| before KITCHEN_ALLOW_PRODUCTION_SOURCE or KITCHEN_COLLECTOR_ENABLED is set in production.
*/

return [

    // Application-database connection that holds the kitchen_* tables.
    'app_connection' => env('KITCHEN_APP_CONNECTION', 'mysql'),

    'collector' => [
        // Scheduled collection (kitchen:collect --scheduled). Manual --once runs ignore this flag
        // but are still subject to every source guard below.
        'enabled' => (bool) env('KITCHEN_COLLECTOR_ENABLED', false),

        // Quinos connection the collector clones (read-only account, SELECT only).
        'source_connection' => env('KITCHEN_SOURCE_CONNECTION', 'reports_mysql'),

        // Gate: may the collector read a Quinos server while APP_ENV=production? Requires G1-G3.
        'allow_production_source' => (bool) env('KITCHEN_ALLOW_PRODUCTION_SOURCE', false),

        // Outside production, the Quinos host must be one of these (the local copy).
        'allowed_dev_source_hosts' => array_values(array_filter(array_map('trim',
            explode(',', (string) env('KITCHEN_ALLOWED_SOURCE_HOSTS', '127.0.0.1,localhost,::1'))))),

        // Refuse to read Quinos unless its account holds SELECT-only grants (MySQL / MariaDB).
        'require_select_only_grants' => true,

        'connect_timeout_seconds' => 3,
        'loop_seconds' => 50,
        'lock_seconds' => 120,
        'lock_store' => env('KITCHEN_LOCK_STORE'),   // null: the default cache store

        // Phase 6C.2D: new records (sales lines, bills, kitchen orders and lines, activity events, links) are
        // inserted this many to a statement, inside the cycle's transaction. A plain INSERT: a record that already
        // exists fails the cycle; nothing is ignored or overwritten. Not an .env setting.
        'write_chunk' => 250,

        'intervals' => [
            'active' => 5,      // activity in the last cycle, within trading hours
            'idle' => 15,       // no activity for idle_after_seconds
            'off_hours' => 60,  // outside trading hours
        ],
        'idle_after_seconds' => 120,
        'trading_hours' => ['start' => '07:00', 'end' => '23:00'],

        'backoff' => [
            'initial_seconds' => 5,
            'max_seconds' => 300,
            'circuit_after_failures' => 5,
            'probe_seconds' => 60,
        ],

        'batch' => [
            'kitchen_orders' => 500,
            'kitchen_lines' => 1000,
            'sales_lines' => 1000,
            'activity_logs' => 1000,
            'pk_list' => 500,
        ],

        // Bounded reconciliation: rows that commit after a higher id was already seen.
        'reconcile' => [
            'lookback_ids' => 200,
            'every_cycles' => 1,
        ],

        // Open kitchen records are re-read by primary key, in tiers by age.
        'recheck' => [
            'fast_max_age_hours' => 24,
            'fast_every_seconds' => 30,
            'slow_every_seconds' => 900,
            'daily_after_days' => 14,
        ],

        // Phase 6E.4B (Part C): bills already closed are re-read by primary key (tbl_sales PRIMARY), at most `per_cycle` a
        // cycle, each when it is due: a quarter of its age since closing, at least `min_interval_seconds` and at most
        // `max_interval_seconds` apart, for `lookback_hours` after closing. A changed version or values re-read its lines
        // (tbl_sales_lines `sales_id` index); within `lines_within_seconds` of closing the lines are re-read on every
        // check, because a line edit need not change the bill row. Candidates are the last `id_span` stored bills (unique
        // index), so the selection never scans the whole table. When one bill is due, those due within `coalesce_seconds`
        // are read with it, so the 5 s active cycle makes about one query a minute, not one per bill.
        // docs/kitchen-operations/collector-reconciliation-policy.md
        'closed_bill_recheck' => [
            'enabled' => (bool) env('KITCHEN_CLOSED_BILL_RECHECK', true),
            'lookback_hours' => 24,
            'min_interval_seconds' => 300,
            'max_interval_seconds' => 3600,
            'per_cycle' => 25,
            'lines_within_seconds' => 3600,
            'id_span' => 2000,
            'coalesce_seconds' => 60,
        ],

        'slow_cycle_seconds' => 300,

        // Coverage ends when the time since the last successful cycle exceeds this.
        'coverage_max_lag_seconds' => 300,

        // Phase 6C.2B: a row whose source time is this much earlier than the start of the current coverage period
        // was created while the collector was not monitoring (outage catch-up, or history before monitoring began).
        // It is stored as observed late, so no live workflow timing (acknowledgement, Expo) is applied to it.
        'catch_up_tolerance_seconds' => (int) env('KITCHEN_CATCH_UP_TOLERANCE_SECONDS', 900),
    ],

    'matching' => [
        'rule_version' => 1,
        'pass1_window_seconds' => 120,
        'pass1_extended_window_seconds' => 1800,
        'pass2_window_seconds' => 60,
        'pass3_window_seconds' => 600,
    ],

    'integrity' => [
        'grace_seconds' => (int) env('KITCHEN_INTEGRITY_GRACE_SECONDS', 300),
        // Phase 6C.2F: a duplicate kitchen record needs a twin of the same quantity sent within this many seconds.
        'duplicate_window_seconds' => (int) env('KITCHEN_INTEGRITY_DUPLICATE_WINDOW_SECONDS', 300),
        // Phase 6C.2F: Quinos removes bumped kitchen orders after about this many days; a range read later than that is
        // never used to judge what existed (historical reassessment).
        'cleanup_days' => (int) env('KITCHEN_INTEGRITY_CLEANUP_DAYS', 7),
        // Phase 6E.4B (Part D): a shared delay of the kitchen-record stream relative to the sales lines. When kitchen records
        // are measurably arriving late (linked records seen at least `stream_delay_min_seconds` after their sales lines, or
        // no kitchen record at all while orders on two or more bills continue), a missing record waits for verification
        // for that delay, at most `stream_delay_escalation_seconds` beyond the grace period, and is then raised whatever
        // the delay: a genuine send failure is never held longer than grace plus escalation. Measured over the last
        // `stream_delay_window_seconds`.
        'stream_delay_min_seconds' => (int) env('KITCHEN_STREAM_DELAY_MIN_SECONDS', 60),
        'stream_delay_escalation_seconds' => (int) env('KITCHEN_STREAM_DELAY_ESCALATION_SECONDS', 900),
        'stream_delay_window_seconds' => (int) env('KITCHEN_STREAM_DELAY_WINDOW_SECONDS', 1200),
        // Phase 6E.4B.1 (Part C): on the Order Investigation page only, an item line with no kitchen record yet is shown as
        // "normal processing" for this many seconds after the portal first saw it, then as "awaiting kitchen record" until
        // the grace period ends. Informational: no finding, no alert, no extra query; the integrity rules and their
        // thresholds are unchanged. Kept below grace_seconds.
        'awaiting_after_seconds' => 120,
    ],

    /*
    | Phase 1A: Exception Management Centre (docs/kitchen-operations/exception-management.md, 7).
    | Detection reads the application database only. Notifications do not exist yet.
    */
    'exceptions' => [
        // Scheduled detection (kitchen:check --scheduled). Manual kitchen:check runs ignore it.
        'detection_enabled' => (bool) env('KITCHEN_EXCEPTION_DETECTION_ENABLED', false),
        // Email or other alerts: not implemented in Phase 1A and always off.
        'notifications_enabled' => false,
        // Only snapshots first seen within this many hours are re-evaluated by a check run.
        'check_lookback_hours' => 24,
        // A condition still holding is written as a new observation at most this often
        // (last_observed_at is updated every run). Keeps kitchen_exception_observations small.
        'observation_interval_seconds' => 900,
        // More than `threshold` new exceptions of one code within `window_minutes` are folded under one BURST parent.
        'burst' => ['threshold' => 10, 'window_minutes' => 15],
        // Related exceptions: same bill, or same item on the same terminal within this window.
        'related_window_minutes' => 30,
        // Recurrence after these resolutions is recorded silently (no Recurred queue entry).
        'silent_recurrence_resolutions' => ['config_intended', 'not_required'],
        // Phase 6D reliability (business clarification, 25 Dec 2026): at these Quinos categories the cashier may take
        // payment directly, without a separate Send Order. A missing-record finding on such an item, on a bill that was
        // closed with no kitchen send recorded after the item was keyed, is annotated "consistent with accepted direct
        // payment" in the Exception Centre and the reports. The finding is never resolved, excluded or re-coded by it, and
        // it is not a confirmed printer failure. Default: category 41 (Gelato). Empty = no annotation.
        // Phase 6E.4B.1 (Part B): staff observations (append-only statements on exception, incident and investigation pages).
        // The same person recording the same observation for the same bill, send, station and item within this many seconds
        // is treated as an accidental repeat and not stored twice. A different observation is always stored.
        'staff_observation_repeat_seconds' => 120,
        'direct_payment_category_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('KITCHEN_DIRECT_PAYMENT_CATEGORIES', '41'))))),
    ],

    /*
    | Phase 2: station routing and configuration integrity (station-routing.md, order-integrity.md 2).
    | Every check reads the local configuration snapshots and the portal station mapping only.
    | There is no switch here: the checks run when kitchen:check runs (manually, or with the
    | scheduled flag above), and nothing is ever written to Quinos.
    */
    'routing' => [
        // Configuration evidence older than this is reported as stale (the collector reads it on its slow cycle).
        // Defaults; a supervisor can change both on the Monitor settings page (kitchen_settings, audited).
        'stale_after_seconds' => (int) env('KITCHEN_CONFIG_STALE_AFTER_SECONDS', 3600),
        // A configuration change this close to a send makes the routing at send time uncertain (order-integrity.md, 3.2).
        'change_window_seconds' => (int) env('KITCHEN_CONFIG_CHANGE_WINDOW_SECONDS', 120),
        // Phase 6C.2B: Quinos terminals keep the printer and item configuration they loaded at start-up. After an
        // observed change, the previous routing stays a candidate this long (0 = off), unless the sending terminal
        // has shown the new routing since. A supervisor can change it on the Monitor settings page.
        'terminal_cache_seconds' => (int) env('KITCHEN_TERMINAL_CACHE_SECONDS', 43200),
        // Kitchen records used as evidence of a printer's Kitchen Display flag during an outage must be at least
        // this far from the send (terminal clocks differ by several minutes).
        'evidence_tolerance_seconds' => (int) env('KITCHEN_ROUTING_EVIDENCE_TOLERANCE_SECONDS', 900),
        // Items listed in one configuration exception's details (all affected items are still subjects).
        'max_detail_items' => 200,
        // Rows per page on the routing diagnostics and printer pages.
        'per_page' => 50,
    ],

    /*
    | Phase 3: Live Kitchen Monitor and station acknowledgement (phase3-implementation.md).
    | Screens poll the APPLICATION database only; Quinos is read by the collector alone, so any
    | number of screens adds no Quinos query. Acknowledgement is a portal record: it never sets
    | a Quinos `completed` or employee field and never means that paper printed.
    | The values below are defaults; kitchen.monitor.configure can override them in the portal
    | (thresholds also per station). There is no automatic alert: no email, no sound.
    */
    'monitor' => [
        'ack' => [
            'warning_seconds' => (int) env('KITCHEN_MONITOR_ACK_WARNING_SECONDS', 120),
            'overdue_seconds' => (int) env('KITCHEN_MONITOR_ACK_OVERDUE_SECONDS', 300),
        ],
        'refresh_seconds' => (int) env('KITCHEN_MONITOR_REFRESH_SECONDS', 5),
        'hidden_refresh_seconds' => (int) env('KITCHEN_MONITOR_HIDDEN_REFRESH_SECONDS', 60),
        'acknowledged_visible_minutes' => 15,
        'window_hours' => 12,
        // Phase 6C.2C: work items reconciled together (bounded memory after a long catch-up; no effect on results).
        'reconcile_chunk' => 500,
        // A line first seen in the first cycle of a coverage period (after a gap, or the first
        // collection) counts as sent while monitored only if its send time is this close.
        'timing_tolerance_seconds' => 120,
        // A screen counts as connected while it polled within this many seconds (cache only).
        'screen_seen_seconds' => 60,
        // Cards per page of a feed response (Phase 6D: further cards are on further pages, never hidden).
        'max_cards' => 200,
        // Phase 6D (FeedGate): an unchanged poll is answered without rebuilding the board for at most this many seconds
        // after it was built, unless a kitchen record changed or a warning, overdue or visibility moment came first.
        'feed_reuse_seconds' => 30,
        // Phase 5A: seconds a settings change waits for another to finish (MySQL / MariaDB named lock), then it is
        // refused and writes nothing. Fixed here, clamped to 1-30 s (SettingsWriteLock).
        'settings_lock_seconds' => 10,

        // ── Phase 4: preparation workflow (phase4-implementation.md) ──
        // Stations track Acknowledged → Preparing → Ready (1) or acknowledgement only, as in Phase 3 (0).
        // Phase 6C.2B: station operating mode for stations without an explicit one (1 observation only, 2 acknowledgement
        // only, 3 full workflow). Observation only is the conservative default for newly configured stations.
        'operating_mode' => (int) env('KITCHEN_MONITOR_OPERATING_MODE', 1),
        'track_preparation' => 1,
        // Preparation thresholds from preparation start. 0 = no threshold: none is invented without an approved standard.
        'prep' => [
            'warning_seconds' => (int) env('KITCHEN_MONITOR_PREP_WARNING_SECONDS', 0),
            'overdue_seconds' => (int) env('KITCHEN_MONITOR_PREP_OVERDUE_SECONDS', 0),
        ],
        // A cancellation notice that needs a station's confirmation and has none after this many seconds raises an exception.
        'cancel_ack_overdue_seconds' => (int) env('KITCHEN_MONITOR_CANCEL_ACK_OVERDUE_SECONDS', 120),
        // Ready orders stay on the station view this long; afterwards they are in the station history.
        'ready_visible_minutes' => 15,
        // Station screens confirm which items they received (one stored receipt per item, not per poll).
        'screen_receipts' => 1,
        // Overdue orders at one station group under MONITOR_CAUSE when within this many minutes of each other (rolling).
        'cause_window_minutes' => 15,
        // Rate limits per staff member and endpoint (several screens on one login share them).
        'feed_per_minute' => (int) env('KITCHEN_MONITOR_FEED_PER_MINUTE', 240),
        'action_per_minute' => (int) env('KITCHEN_MONITOR_ACTION_PER_MINUTE', 120),
    ],

    // ── Phase 6A: Expo coordination (phase6a-implementation.md) ──
    // Derived from station work items at read time: no second preparation workflow. Per-station values can be
    // overridden in Monitor settings; each work item records the values in force when it was created.
    'expo' => [
        // 1: a station's items are released on their own (for example beverages). 0: together with the rest of the send.
        'release_independently' => 0,
        // Acknowledgement-only stations: 1 = acknowledgement completes the station's responsibility (never shown as food
        // readiness); 0 = the line is listed as "check at the pass" and the send is not declared ready for collection.
        'ack_completes_station' => 0,
        // Historical display boundary: a group whose last change (ready, acknowledged) is older than this leaves the main
        // board and is listed under Outstanding until the monitor window ends. Never collection or service confirmation:
        // collection is not recorded before Phase 6B, so ageing alone never removes outstanding ready work.
        'display_boundary_minutes' => 120,
        // Fully cancelled or excluded groups stay on the board this long after the cancellation was seen.
        'cancelled_visible_minutes' => 10,
        // Visual collection thresholds (PROPOSED, not approved): Ready 0-5 min, Waiting for collection 5-10 min,
        // Collection overdue beyond 10 min. Display only: no exception is raised until collection tracking exists.
        'collection_waiting_minutes' => 5,
        'collection_overdue_minutes' => 10,
        // EXPO_COORDINATION_INCOMPLETE (informational; bill closed in Quinos with kitchen work still open). OFF: where
        // guests pay before the food is ready (take-away, counter service) every order would raise it. A business
        // decision (section 13). Reported only after the bill has been seen closed for the grace period.
        'closed_bill_check' => 0,
        'closed_bill_grace_minutes' => 15,
        // Groups per page of a feed response (Phase 6D: further groups are on further pages, never hidden).
        'max_groups' => 200,
        // Phase 6D (FeedGate): the Expo, collection and runner boards hold no computed time deadline, so an unchanged
        // poll reuses the board for at most this many seconds (their timers run in the browser from recorded times).
        'feed_reuse_seconds' => 10,
        'feed_per_minute' => (int) env('KITCHEN_EXPO_FEED_PER_MINUTE', 240),
    ],

    // ── Phase 6B: collection, runner and serving (phase6b-implementation.md) ──
    // Portal records only: nothing is written to Quinos, and collection or service is never inferred from payment,
    // bill closure, elapsed time, source cleanup or a Quinos bump.
    'service' => [
        // Per station (Monitor settings): 1 full service, 2 direct service, 3 takeaway. Recorded on each work item at creation.
        'workflow' => 1,
        // Full service is the default. Order type => service mode, e.g. ['TAKE AWAY' => 'takeaway']. EMPTY by default.
        // Keys must be VERIFIED Quinos order types: compared exactly (trimmed, case-sensitive) with the type Quinos recorded
        // on the order; kitchen:check lists mapped types never seen in collected orders (decision 2026-12-23).
        'order_type_modes' => [],
        // Independent release of ready items of a partly ready order: only for stations given 1 explicitly (station-level
        // setting in Monitor settings). This default is never applied system-wide (decision 2026-12-23).
        'release_partial_groups' => 0,
        // Supervisor direct-service override (direct service of a full-service or takeaway item): OFF. When enabled it
        // still needs kitchen.service.direct_override (granted by hand), a personal sign-in and a reason (decision 2026-12-23).
        'direct_override_enabled' => false,
        'collected_visible_minutes' => 5,
        // Visual delivery thresholds: 5 and 10 minutes, configurable (decision 2026-12-23). Visual only.
        'delivery_waiting_minutes' => 5,
        'delivery_overdue_minutes' => 10,
        // Time-based exceptions: 0 = off (decision 2026-12-23: they remain disabled).
        'collection_exception_minutes' => 0,
        'delivery_exception_minutes' => 0,
        // Fixed rules, not settings (decisions recorded 2026-12-23, phase6b-implementation.md 21.7): a shared screen may name only
        // authorised staff assigned to every station of the item (that choice is recorded as "selected on a shared screen",
        // not a verified identity); withdrawn food never returns to service by itself; nothing here adjusts inventory or
        // records waste.
        // Runner page: recent history shown (hours) and items per section.
        'recent_hours' => 4,
        'max_items' => 200,
        'feed_per_minute' => (int) env('KITCHEN_SERVICE_FEED_PER_MINUTE', 240),
        'action_per_minute' => (int) env('KITCHEN_SERVICE_ACTION_PER_MINUTE', 120),
        // Contention policy for collection and serving actions (phase6b-implementation.md, 21.1): each attempt waits at most
        // this long for a row lock (SESSION setting on MySQL/MariaDB, restored afterwards; never a global variable), at most
        // this many attempts in total, and a retry starts only if it can still finish inside the overall budget. Past that the
        // screen says "busy, nothing was saved, try again" and keeps the same request id, so a retry never saves twice.
        'lock_wait_seconds' => 2,
        'max_attempts' => 2,
        'contention_budget_seconds' => 5,
    ],

    'investigation' => [
        // Bounded live Quinos lookup (exception-management.md, 9.2): not available in Phase 1A.
        'live_lookup_enabled' => false,
        // Text searches (table, item, terminal, employee) need a date range of at most this many days.
        'max_range_days' => 31,
        // A search collects at most this many bills before paging; the page asks to narrow it.
        'max_candidate_bills' => 500,
        'per_page' => 20,
        'timeline_per_page' => 50,
        // Sales lines shown per bill group before the page asks to narrow the view.
        'max_lines' => 400,
    ],

    'retention' => [
        // Proposed retention target for snapshots, history, exceptions and findings (database-design.md, 2.8).
        // Nothing is pruned in Phase 1A: the System Health page only measures growth against it.
        'proposed_days' => 400,
    ],

    'clocks' => [
        // An offset counts as known when its certain lower bound exceeds this.
        'known_threshold_seconds' => 5,
    ],

    // ── Phase 5: Recovery Management Centre (phase5-implementation.md) ──
    'recovery' => [
        // Physical printing of portal recovery tickets. OFF: the document is rendered and the handoff is
        // simulated (recorded, never sent anywhere). ON only after a supervised acceptance test; even then
        // the browser print dialog is opened by a person, never automatically, and no printer command,
        // raw ESC/POS or spooler call is ever made by the server.
        'physical_printing' => (bool) env('KITCHEN_RECOVERY_PHYSICAL_PRINTING', false),
        // The person who requested a recovery may not authorise it (supervisor authorisation).
        'allow_self_authorise' => false,   // fixed: not an environment setting
        // Phase 5A: a new copy of lines whose last copy was authorised or handed off less than this long ago is refused.
        // Only kitchen.recovery.override may request one sooner, explicitly and with a reason (audited). Fixed: not an
        // environment setting. There is never an automatic retry.
        'cooldown_seconds' => 120,
        // A handed-off attempt with no physical receipt statement after this long becomes "outcome unknown".
        'outcome_unknown_after_minutes' => max(1, (int) env('KITCHEN_RECOVERY_OUTCOME_UNKNOWN_MINUTES', 10)),
        // Item blocks per printed page; every page repeats the duplicate warning and the reference.
        'items_per_page' => 8,
        'per_page' => 25,
        // Searches by table or station are bounded to this many days.
        'search_days' => 14,
    ],

    'analytics' => [
        // Where a PORTAL operational day starts (HH:MM, Asia/Jakarta) for send-date and activity windows. 00:00 = calendar
        // day. A cutoff such as 04:00 has been PROPOSED (orders and service after midnight counted with the previous day)
        // but is NOT active: it needs verification first, and it is always labelled a portal-defined operational day,
        // never the Quinos business date (analytics-architecture.md, section 4).
        'operational_day_starts_at' => '00:00',
    ],

    'exports' => [
        // Phase 6D: the export safety measure is the row volume, not the number of days: one table of a Kitchen Reports
        // workbook holds at most this many rows (a larger selection is refused whole before the file is written).
        // Measured peak memory at 50,000 rows stays under the 96 MB target (phase6d-implementation.md, Part B).
        'max_rows' => 60000,
        // Phase 6C.4: an optional ceiling on the cells of one workbook. null = none. The request's own memory_limit is
        // never raised: while writing, a workbook about to reach it is refused whole, never cut short.
        'max_cells' => null,
    ],

    'migrations' => [
        // The kitchen migrations (database/migrations/kitchen) refuse APP_ENV=production unless set.
        'allow_production' => (bool) env('KITCHEN_ALLOW_PRODUCTION_MIGRATIONS', false),
        // App-database hosts the kitchen migrations must never touch from a development machine.
        'forbidden_hosts' => array_values(array_filter(array_map('trim',
            explode(',', (string) env('KITCHEN_FORBIDDEN_MIGRATION_HOSTS', 'gfs_mysql'))))),
    ],
];
