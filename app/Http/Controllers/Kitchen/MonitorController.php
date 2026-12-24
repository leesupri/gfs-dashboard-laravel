<?php

namespace App\Http\Controllers\Kitchen;

use App\Models\Kitchen\KitchenSettingChange;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Models\Kitchen\WorkItem;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationEvent;
use App\Models\Kitchen\StationStaff;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Kitchen\Monitor\Acknowledgement;
use App\Services\Kitchen\Monitor\KitchenSettings;
use App\Services\Kitchen\Monitor\MonitorFeed;
use App\Services\Kitchen\Monitor\Preparation;
use App\Services\Kitchen\Monitor\Quantity;
use App\Services\Kitchen\Monitor\SourceEvidence;
use App\Services\Kitchen\Monitor\StaleSetting;
use App\Services\Kitchen\Monitor\StationAccess;
use App\Services\Kitchen\Monitor\WorkItemBuilder;
use App\Services\Kitchen\Support\FeedGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Live Kitchen Monitor (phase3-implementation.md). Every page and endpoint reads and writes the
 * application database only: polling never reaches Quinos, and acknowledgement never writes it.
 * Station access is enforced here for pages, the feed, acknowledgement and (Phase 4) every
 * preparation, cancellation, correction and receipt endpoint alike: a permission alone is not
 * enough, the item's station must be in the member's scope.
 */
class MonitorController extends KitchenController
{
    private function access(): StationAccess
    {
        return new StationAccess($this->staff());
    }

    private function notReadyMonitor(string $title)
    {
        if ($view = $this->notReady($title)) {
            return $view;
        }

        return WorkItemBuilder::tablesReady() && KitchenSettings::tablesReady() ? null : view('kitchen.not-migrated', ['title' => $title]);
    }

    /** Supervisor view: every station, counts, search, links into investigation and exceptions. */
    public function index()
    {
        $access = $this->access();
        if (! $access->all()) {
            abort_unless($access->anyView(), 403);
            $first = $access->stationIds()[0] ?? null;
            if ($first !== null) {
                return redirect()->route('kitchen.monitor.station', $first);
            }

            return view('kitchen.monitor.none');
        }
        if ($view = $this->notReadyMonitor('Live Kitchen Monitor')) {
            return $view;
        }

        return view('kitchen.monitor.supervisor', $this->pageData($access, null));
    }

    /** Station view: large cards and acknowledgement, optionally full screen (?display=1). */
    public function station(Request $request, int $station)
    {
        $access = $this->access();
        abort_unless($access->anyView(), 403);
        if ($view = $this->notReadyMonitor('Station monitor')) {
            return $view;
        }
        $s = Station::query()->findOrFail($station);
        abort_unless($access->canView($s->id), 403);
        $data = $this->pageData($access, $s);

        return view($request->boolean('display') ? 'kitchen.monitor.display' : 'kitchen.monitor.station', $data);
    }

    /** JSON feed for the screens. Local database only; repeated polls with an unchanged version get a tiny reply. */
    public function feed(Request $request, MonitorFeed $feed, FeedGate $gate): JsonResponse
    {
        $access = $this->access();
        abort_unless($access->anyView(), 403);
        abort_unless(WorkItemBuilder::tablesReady(), 503);
        $data = $request->validate(['station' => ['required', 'string', 'max:20'], 'q' => ['nullable', 'string', 'max:80'],
            'since' => ['nullable', 'string', 'max:200'], 'screen' => ['nullable', 'boolean'], 'page' => ['nullable', 'integer', 'min:1', 'max:10000']]);
        $now = Carbon::now()->format('Y-m-d H:i:s');

        if ($data['station'] === 'all' || $data['station'] === 'unassigned') {
            abort_unless($access->all(), 403);
            $ids = $access->stationIds();
            $opt = ['unassigned' => true, 'station' => $data['station'] === 'unassigned' ? 0 : null];
        } else {
            abort_unless(ctype_digit($data['station']) && $access->canView((int) $data['station']), 403);
            $ids = [(int) $data['station']];
            $opt = ['unassigned' => false];
            if ($request->boolean('screen')) {
                MonitorFeed::screenPolled((int) $data['station'], $now);
            }
        }

        // Lines the collector stored but did not place yet (for example before this phase was migrated).
        if (WorkItemBuilder::behind()) {
            Cache::lock('kitchen.monitor.sync', 15)->get(fn () => (new WorkItemBuilder((int) config('kitchen.monitor.timing_tolerance_seconds', 120)))->sync($now));
        }

        $staff = $this->staff();
        $build = $opt + [
            'q' => $access->all() ? ($data['q'] ?? null) : null,
            'viewer_id' => $staff->id,
            'ack_station_ids' => array_values(array_filter($ids, fn ($id) => $access->canAcknowledgeAt($id))),
            'actions' => collect($ids)->mapWithKeys(fn ($id) => [$id => $access->actionsAt((int) $id)])->all(),
            'links' => ['investigation' => $staff->hasAccess(self::PERM_INVESTIGATE), 'exceptions' => $staff->hasAccess(self::PERM_VIEW),
                'recovery' => $staff->hasAccess(\App\Services\Kitchen\Recovery\RecoveryService::PERM_VIEW)],
            'page' => (int) ($data['page'] ?? 1),
        ];
        $headers = ['Cache-Control' => 'no-store, private', 'X-Kitchen-Source' => 'application-database'];

        // Phase 6D: the version check before the board is built (FeedGate). The scope is what THIS request resolved
        // (viewer, stations, permissions, filters, page): a token never matches another viewer or scope.
        $scope = FeedGate::scope('monitor', (int) $staff->id, ['stations' => $ids, 'opt' => $build]);
        $generation = $gate->generation();
        $nowC = Carbon::parse($now);
        $reuse = max(1, (int) config('kitchen.monitor.feed_reuse_seconds', 30));
        if ($gate->reusable($data['since'] ?? null, $scope, $generation, $nowC->getTimestamp(), $reuse)) {
            return response()->json(['unchanged' => true, 'version' => $data['since'], 'server_time' => $nowC->toIso8601String(), 'health' => $feed->health($nowC),
                'screen_seen' => collect($ids)->mapWithKeys(fn ($id) => [(string) $id => MonitorFeed::screenSeen((int) $id)])->all()], 200, $headers);
        }

        $result = $feed->build($ids, $build, $now);
        $hash = $result['version'];
        $result['version'] = $gate->token($scope, $generation, $hash, $result['next_change_at'], $nowC->getTimestamp(), $reuse);
        unset($result['next_change_at']);
        $since = FeedGate::contentHash($data['since'] ?? null);
        if ($since !== null && hash_equals($hash, $since)) {
            return response()->json(['unchanged' => true, 'version' => $result['version'], 'server_time' => $result['server_time'],
                'health' => $result['health'], 'settings' => $result['settings'], 'stations' => $result['stations']], 200, $headers);
        }

        return response()->json($result, 200, $headers);
    }

    public function acknowledge(Request $request, Acknowledgement $ack): JsonResponse
    {
        $access = $this->access();
        abort_unless($access->canAcknowledge(), 403);
        abort_unless(WorkItemBuilder::tablesReady(), 503);
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'], 'ids.*' => ['integer', 'min:1'],
            'request_id' => ['required', 'string', 'min:8', 'max:64', 'regex:/^[A-Za-z0-9\-_]+$/'],
            'via' => ['required', Rule::in(['item', 'order'])],
            'version' => ['nullable', 'string', 'max:200'],
        ]);
        // The board the screen showed: its content hash (Phase 6D tokens carry it), recorded with the acknowledgement.
        $r = $ack->acknowledge($this->staff(), $access, $data['ids'], $data['request_id'], $data['via'], FeedGate::contentHash($data['version'] ?? null), Carbon::now()->format('Y-m-d H:i:s'));
        $refused = array_filter($r['results'], fn ($x) => $x['result'] === 'not_permitted');

        return response()->json($r, $refused !== [] && $r['acknowledged'] === 0 ? 403 : 200, ['Cache-Control' => 'no-store']);
    }

    // ── Phase 4: preparation progress ────────────────────────────────────────────────

    /** Start, acknowledge-and-start, mark (partly) ready, confirm a cancellation. Application database only. */
    public function progress(Request $request, Preparation $prep): JsonResponse
    {
        $access = $this->access();
        abort_unless($access->anyView(), 403);
        abort_unless(WorkItemBuilder::tablesReady() && Acknowledgement::phase4(), 503);
        $data = $request->validate([
            'action' => ['required', Rule::in(Preparation::ACTIONS)],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.id' => ['required', 'integer', 'min:1'],
            'items.*.version' => ['nullable', 'integer', 'min:0'],
            'quantity' => ['nullable', 'numeric', 'gt:0', 'max:99999'],
            'request_id' => ['required', 'string', 'min:8', 'max:64', 'regex:/^[A-Za-z0-9\-_]+$/'],
            'via' => ['required', Rule::in(['item', 'order'])],
        ]);
        $qty = isset($data['quantity']) ? (float) $data['quantity'] : null;
        if ($qty !== null && ! Quantity::valid($qty)) {
            return response()->json(['message' => 'Quantities have at most three decimals.', 'errors' => ['quantity' => ['Invalid quantity.']]], 422);
        }
        $r = $prep->act($this->staff(), $access, $data['action'], $data['items'], $qty, $data['request_id'], $data['via'], Carbon::now()->format('Y-m-d H:i:s'));
        $refused = array_filter($r['results'], fn ($x) => $x['result'] === 'not_permitted');

        return response()->json($r, $refused !== [] && count($refused) === count($r['results']) ? 403 : 200, ['Cache-Control' => 'no-store']);
    }

    /** Supervisor correction of one item: reopen or correct, mandatory reason, stale submissions refused. */
    public function correct(Request $request, Preparation $prep): JsonResponse
    {
        $access = $this->access();
        abort_unless(WorkItemBuilder::tablesReady() && Acknowledgement::phase4(), 503);
        $data = $request->validate([
            'id' => ['required', 'integer', 'min:1'],
            'version' => ['required', 'integer', 'min:0'],
            'status' => ['required', Rule::in(['acknowledged', 'preparing', 'ready'])],
            'qty_started' => ['required', 'numeric', 'min:0', 'max:99999'],
            'qty_ready' => ['required', 'numeric', 'min:0', 'max:99999'],
            'resolve_review' => ['nullable', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
            'request_id' => ['required', 'string', 'min:8', 'max:64', 'regex:/^[A-Za-z0-9\-_]+$/'],
        ]);
        $ok = static fn ($v) => (float) $v === 0.0 || Quantity::valid($v);
        if (! $ok($data['qty_started']) || ! $ok($data['qty_ready'])) {
            return response()->json(['message' => 'Quantities have at most three decimals.'], 422);
        }
        $r = $prep->correct($this->staff(), $access, (int) $data['id'], (int) $data['version'],
            ['status' => $data['status'], 'qty_started' => (float) $data['qty_started'], 'qty_ready' => (float) $data['qty_ready'], 'resolve_review' => $request->boolean('resolve_review')],
            $data['reason'], $data['request_id'], Carbon::now()->format('Y-m-d H:i:s'));

        return response()->json($r, match ($r['result']) {
            'not_permitted' => 403, 'not_found' => 404, 'invalid', 'reason_required' => 422, default => 200,
        }, ['Cache-Control' => 'no-store']);
    }

    /** A station screen received these items (first receipt per item only; proves neither acknowledgement nor printing). */
    public function receipts(Request $request, Preparation $prep): JsonResponse
    {
        $access = $this->access();
        abort_unless($access->anyView(), 403);
        abort_unless(WorkItemBuilder::tablesReady() && Acknowledgement::phase4(), 503);
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:300'], 'ids.*' => ['integer', 'min:1']]);

        return response()->json(['recorded' => $prep->receipts($this->staff(), $access, $data['ids'], Carbon::now()->format('Y-m-d H:i:s'))], 200, ['Cache-Control' => 'no-store']);
    }

    /** Ready and cancelled work by station and day, with the separate timings. Hidden cards are never deleted: they are here. */
    public function history(Request $request)
    {
        $access = $this->access();
        abort_unless($access->anyView(), 403);
        if ($view = $this->notReadyMonitor('Station history')) {
            return $view;
        }
        if (! Acknowledgement::phase4()) {
            return view('kitchen.not-migrated', ['title' => 'Station history']);
        }
        $data = $request->validate(['station' => ['nullable', 'integer', 'min:1'], 'date' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', Rule::in(['ready', 'preparing', 'cancelled', 'review', 'recovery', 'all'])], 'q' => ['nullable', 'string', 'max:80']]);
        $canRecovery = $this->staff()->hasAccess(\App\Services\Kitchen\Recovery\RecoveryService::PERM_VIEW) && \App\Services\Kitchen\Recovery\RecoveryService::tablesReady();
        abort_if(($data['status'] ?? null) === 'recovery' && ! $canRecovery, 403);
        $ids = $access->stationIds();
        $stationId = isset($data['station']) ? (int) $data['station'] : null;
        abort_if($stationId !== null && ! $access->canView($stationId), 403);
        $date = Carbon::parse($data['date'] ?? Carbon::now()->format('Y-m-d'));
        $status = $data['status'] ?? 'ready';

        $q = WorkItem::query()->whereIn('station_key', $stationId !== null ? [$stationId] : ($ids ?: [-1]))
            ->where(fn ($q) => $q->whereBetween('eligible_at', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])
                ->orWhere(fn ($q) => $q->whereNull('eligible_at')->whereBetween('created_at', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])));
        match ($status) {
            'ready' => $q->where('status', 'ready'),
            'preparing' => $q->where('status', 'preparing'),
            'cancelled' => $q->whereNotNull('cancel_observed_at'),
            'review' => $q->where('needs_review', true),
            // Phase 5A: every item with a recovery attempt, whatever its status (also not yet acknowledged).
            'recovery' => $q->whereIn('id', \App\Models\Kitchen\RecoveryAttemptLine::query()->select('work_item_id')),
            default => $q->where('status', '!=', 'pending'),
        };
        if (($data['q'] ?? '') !== '') {
            $term = '%' . str_replace(['%', '_'], ['\\%', '\\_'], trim($data['q'])) . '%';
            $q->whereIn('source_line_id', SourceLine::query()->where('description', 'like', $term)->select('id'));
        }
        $page = $q->orderByDesc('eligible_at')->orderByDesc('id')->paginate(50)->withQueryString();
        $lines = SourceLine::query()->whereIn('id', collect($page->items())->pluck('source_line_id'))->get()->keyBy('id');
        $orders = SourceOrder::query()->whereIn('id', $lines->pluck('source_order_id')->filter()->unique())->get()->keyBy('id');
        $evidence = SourceEvidence::forLines($lines);
        $names = StaffUser::query()->whereIn('id', collect($page->items())->flatMap(fn ($w) => [$w->acknowledged_by, $w->prep_started_by, $w->ready_by, $w->cancel_ack_by, $w->screen_seen_by])->filter()->unique())
            ->pluck('name', 'id');
        $secs = static fn ($a, $b) => $a && $b ? (int) Carbon::parse($a)->diffInSeconds(Carbon::parse($b), false) : null;
        $recovery = $canRecovery ? \App\Services\Kitchen\Recovery\RecoverySummary::forWorkItems(collect($page->items())->pluck('id')->all()) : [];
        $rows = collect($page->items())->map(function (WorkItem $w) use ($lines, $orders, $evidence, $names, $secs, $recovery, $canRecovery) {
            $l = $lines->get($w->source_line_id);
            $o = $l ? $orders->get($l->source_order_id) : null;
            $e = $evidence[$w->source_line_id] ?? null;

            return [
                'w' => $w, 'line' => $l, 'order' => $o, 'evidence' => $e,
                'names' => ['ack' => $names[$w->acknowledged_by] ?? null, 'start' => $names[$w->prep_started_by] ?? null, 'ready' => $names[$w->ready_by] ?? null,
                    'cancel' => $names[$w->cancel_ack_by] ?? null, 'screen' => $names[$w->screen_seen_by] ?? null],
                // Portal-observed durations; Quinos terminal times are shown separately and never mixed in.
                'ack_wait' => $secs($w->eligible_at, $w->acknowledged_at),
                'prep' => $secs($w->prep_started_at, $w->ready_at),
                'total' => $secs($w->eligible_at, $w->ready_at),
                'recovery' => $recovery[$w->id] ?? [],
                'recovery_url' => $canRecovery && $o && $w->station_key > 0 ? route('kitchen.recovery.show', [$o->id, $w->station_key]) : null,
            ];
        });

        return view('kitchen.monitor.history', [
            'page' => $page, 'rows' => $rows, 'stations' => Station::query()->whereIn('id', $ids)->orderBy('sort_order')->orderBy('name')->get(['id', 'code', 'name']),
            'stationId' => $stationId, 'date' => $date->format('Y-m-d'), 'status' => $status, 'q' => $data['q'] ?? '',
            'canInvestigate' => $this->staff()->hasAccess(self::PERM_INVESTIGATE), 'canRecovery' => $canRecovery,
        ]);
    }

    // ── Monitoring configuration ─────────────────────────────────────────────────────

    public function settings(KitchenSettings $settings)
    {
        $access = $this->access();
        abort_unless($access->canConfigure(), 403);
        if ($view = $this->notReadyMonitor('Monitor settings')) {
            return $view;
        }
        $stations = Station::query()->orderBy('sort_order')->orderBy('name')->get();
        $staff = StationStaff::query()->with('staff:id,name,username')->where('active', true)->get()->groupBy('station_id');

        return view('kitchen.monitor.settings', [
            'definitions' => KitchenSettings::DEFINITIONS,
            'system' => collect(KitchenSettings::DEFINITIONS)->map(fn ($d, $k) => $settings->describe($k))->all(),
            'stations' => $stations,
            'stationKeys' => $perStation = array_values(array_diff(array_keys(array_filter(KitchenSettings::DEFINITIONS, fn ($d) => $d[4])), KitchenSettings::LEGACY)),
            'stationValues' => $stations->mapWithKeys(fn ($s) => [$s->id => collect($perStation)->mapWithKeys(fn ($k) => [$k => $settings->describe($k, $s->id)])->all()])->all(),
            'staff' => $staff,
            'candidates' => StaffUser::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'username'])
                ->filter(fn ($u) => $u->hasAccess(StationAccess::PERM_STATION))->values(),
            'changes' => KitchenSettingChange::query()->with('actor:id,name')->orderByDesc('id')->limit(30)->get(),
        ]);
    }

    public function updateSetting(Request $request, KitchenSettings $settings)
    {
        $staff = $this->staff();
        abort_unless($this->access()->canConfigure(), 403);
        $data = $request->validate([
            'key' => ['required', Rule::in(array_keys(KitchenSettings::DEFINITIONS))],
            'station_id' => ['nullable', 'integer', Rule::exists((string) config('kitchen.app_connection') . '.kitchen_stations', 'id')],
            'value' => ['nullable', 'integer'],
            'reset' => ['nullable', 'boolean'],
            'expected' => ['nullable', 'integer'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);
        try {
            $settings->set($staff, $data['key'], $request->boolean('reset') ? null : ($data['value'] ?? null), $data['station_id'] ?? null,
                $data['reason'], $data['expected'] ?? null);
        } catch (StaleSetting|InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Setting saved. Screens pick it up on their next refresh; the next check run uses it.');
    }

    public function assignStaff(Request $request, int $station)
    {
        $actor = $this->staff();
        abort_unless($this->access()->canConfigure(), 403);
        $s = Station::query()->findOrFail($station);
        $data = $request->validate(['staff_user_id' => ['required', 'integer', 'exists:staff_users,id']]);
        $user = StaffUser::query()->findOrFail($data['staff_user_id']);
        if (StationStaff::query()->where('station_id', $s->id)->where('staff_user_id', $user->id)->where('active', true)->exists()) {
            return back()->with('error', "{$user->name} is already assigned to {$s->name}.");
        }
        StationStaff::query()->create(['station_id' => $s->id, 'staff_user_id' => $user->id, 'active' => true, 'assigned_by' => $actor->id]);
        $this->stationEvent($s, $actor, 'staff_assigned', "{$user->name} assigned to the station view.", ['staff_user_id' => $user->id]);

        return back()->with('success', "{$user->name} can now open {$s->name} on the monitor"
            . ($user->hasAccess(StationAccess::PERM_STATION) ? '.' : ' once granted kitchen.monitor.station.'));
    }

    public function removeStaff(Request $request, int $station, int $assignment)
    {
        $actor = $this->staff();
        abort_unless($this->access()->canConfigure(), 403);
        $s = Station::query()->findOrFail($station);
        $row = StationStaff::query()->where('station_id', $s->id)->where('active', true)->findOrFail($assignment);
        $row->forceFill(['active' => false, 'removed_by' => $actor->id, 'removed_at' => Carbon::now()->format('Y-m-d H:i:s')])->save();
        $name = StaffUser::query()->whereKey($row->staff_user_id)->value('name');
        $this->stationEvent($s, $actor, 'staff_removed', "{$name} removed from the station view.", ['staff_user_id' => $row->staff_user_id]);

        return back()->with('success', "{$name} removed from {$s->name}.");
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function pageData(StationAccess $access, ?Station $station): array
    {
        $ids = $access->stationIds();

        return [
            'station' => $station,
            'stations' => Station::query()->whereIn('id', $ids)->orderBy('sort_order')->orderBy('name')->get(['id', 'code', 'name']),
            'canAck' => $station !== null ? $access->canAcknowledgeAt($station->id) : false,
            'actions' => $station !== null ? $access->actionsAt($station->id) : ['acknowledge' => false, 'start' => false, 'ready' => false, 'cancel_ack' => false, 'correct' => false],
            'phase4' => Acknowledgement::phase4(),
            'progressUrl' => route('kitchen.monitor.progress'),
            'correctUrl' => route('kitchen.monitor.correct'),
            'receiptsUrl' => route('kitchen.monitor.receipts'),
            'historyUrl' => route('kitchen.monitor.history', $station !== null ? ['station' => $station->id] : []),
            'canAll' => $access->all(),
            'canConfigure' => $access->canConfigure(),
            'feedUrl' => route('kitchen.monitor.feed'),
            'ackUrl' => route('kitchen.monitor.acknowledge'),
            'refresh' => app(KitchenSettings::class)->get('monitor.refresh_seconds'),
            'requestPrefix' => Str::random(6),
        ];
    }

    private function stationEvent(Station $s, StaffUser $actor, string $event, string $summary, array $details): void
    {
        StationEvent::query()->create(['station_id' => $s->id, 'event' => $event, 'summary' => mb_substr($summary, 0, 500), 'details' => $details,
            'actor_id' => $actor->id, 'created_at' => Carbon::now()->format('Y-m-d H:i:s')]);
        StaffAuditLog::query()->create(['actor_staff_user_id' => $actor->id, 'action' => 'kitchen_station.' . $event,
            'description' => mb_substr("Station {$s->code}: {$summary}", 0, 500)]);
    }
}
