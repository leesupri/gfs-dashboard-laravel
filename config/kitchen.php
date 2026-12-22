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

        'slow_cycle_seconds' => 300,

        // Coverage ends when the time since the last successful cycle exceeds this.
        'coverage_max_lag_seconds' => 300,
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
        // A line first seen in the first cycle of a coverage period (after a gap, or the first
        // collection) counts as sent while monitored only if its send time is this close.
        'timing_tolerance_seconds' => 120,
        // A screen counts as connected while it polled within this many seconds (cache only).
        'screen_seen_seconds' => 60,
        // Cards per feed response before the screen asks to filter.
        'max_cards' => 200,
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

    'migrations' => [
        // The kitchen migrations (database/migrations/kitchen) refuse APP_ENV=production unless set.
        'allow_production' => (bool) env('KITCHEN_ALLOW_PRODUCTION_MIGRATIONS', false),
        // App-database hosts the kitchen migrations must never touch from a development machine.
        'forbidden_hosts' => array_values(array_filter(array_map('trim',
            explode(',', (string) env('KITCHEN_FORBIDDEN_MIGRATION_HOSTS', 'gfs_mysql'))))),
    ],
];
