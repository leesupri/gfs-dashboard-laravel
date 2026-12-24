<?php

namespace App\Http\Controllers\Kitchen;

use App\Models\Kitchen\Station;
use App\Services\Kitchen\Monitor\KitchenSettings;
use App\Services\Kitchen\Monitor\MonitorFeed;
use App\Services\Kitchen\Service\ServiceAccess;
use App\Services\Kitchen\Service\ServiceActions;
use App\Services\Kitchen\Service\ServiceChecker;
use App\Services\Kitchen\Service\ServiceFeed;
use App\Services\Kitchen\Support\FeedGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Expo collection view and the runner page (phase6b-implementation.md, sections 6-7). Pages and
 * feeds read the application database only; actions write portal service records only (never
 * Quinos, never a printer). Every action is checked again in ServiceActions: permission, the person
 * handling the food, station scope, the item's current state and the fingerprint the screen showed.
 */
class ServiceController extends KitchenController
{
    private function access(): ServiceAccess
    {
        return new ServiceAccess($this->staff());
    }

    private function notReadyService(string $title)
    {
        if ($view = $this->notReady($title)) {
            return $view;
        }

        return ServiceChecker::ready() && KitchenSettings::tablesReady() ? null : view('kitchen.not-migrated', ['title' => $title]);
    }

    /** Expo collection view: what is ready at the pass, what was collected, what remains. ?display=1 is the full-screen touch display. */
    public function collection(Request $request)
    {
        $access = $this->access();
        abort_unless($access->canView(), 403);
        if ($view = $this->notReadyService('Pass collection')) {
            return $view;
        }

        return view($request->boolean('display') ? 'kitchen.service.collection-display' : 'kitchen.service.collection',
            $this->pageData($access, route('kitchen.expo.collection.feed'), 'collection_view') + ['title' => 'Pass collection']);
    }

    /** Runner page: my collected items, items awaiting delivery, ready items per station, returns and recent history. Mobile first. */
    public function runner()
    {
        $access = $this->access();
        abort_unless($access->canView(), 403);
        if ($view = $this->notReadyService('Runner')) {
            return $view;
        }

        return view('kitchen.service.runner', $this->pageData($access, route('kitchen.service.feed'), 'runner') + ['title' => 'Runner']);
    }

    public function collectionFeed(Request $request, ServiceFeed $feed): JsonResponse
    {
        $access = $this->access();
        abort_unless($access->canView(), 403);
        abort_unless(ServiceChecker::ready(), 503);
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'station' => ['nullable', 'integer', 'min:1'],
            'filter' => ['nullable', Rule::in(ServiceFeed::FILTERS)],
            'since' => ['nullable', 'string', 'max:200'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $station = isset($data['station']) ? (int) $data['station'] : null;
        abort_if($station !== null && ! $access->allStations() && ! in_array($station, $access->stationIds(), true), 403);

        $opt = ['q' => $data['q'] ?? null, 'station' => $station, 'filter' => $data['filter'] ?? 'all', 'page' => (int) ($data['page'] ?? 1)];

        return $this->reply('collection', $access, $opt, $data['since'] ?? null, fn (string $now) => $feed->collection($access, $opt, $now));
    }

    public function runnerFeed(Request $request, ServiceFeed $feed): JsonResponse
    {
        $access = $this->access();
        abort_unless($access->canView(), 403);
        abort_unless(ServiceChecker::ready(), 503);
        $data = $request->validate(['since' => ['nullable', 'string', 'max:200']]);

        return $this->reply('runner', $access, [], $data['since'] ?? null, fn (string $now) => $feed->runner($access, $now));
    }

    /** One service action on one or more items: all or nothing. */
    public function act(Request $request, ServiceActions $actions): JsonResponse
    {
        $access = $this->access();
        abort_unless($access->canView(), 403);
        abort_unless(ServiceChecker::ready(), 503);
        $data = $request->validate([
            'action' => ['required', Rule::in(ServiceActions::ACTIONS)],
            'items' => ['required', 'array', 'min:1', 'max:60'],
            'items.*.line' => ['required', 'integer', 'min:1'],
            'items.*.version' => ['nullable', 'integer', 'min:0'],
            'items.*.fingerprint' => ['nullable', 'string', 'max:32'],
            'items.*.quantity' => ['nullable', 'numeric', 'min:0.001', 'max:9999'],
            'items.*.destination_table' => ['nullable', 'string', 'max:40'],
            'handler_id' => ['nullable', 'integer', 'min:1'],
            'from_holder' => ['nullable', 'integer', 'min:1'],
            'holder_id' => ['nullable', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:255'],
            'kind' => ['nullable', 'string', 'max:40'],
            'confirm' => ['nullable', 'array'],
            'confirm.*' => ['boolean'],
            'target' => ['nullable', 'array'],
            'target.*' => ['numeric', 'min:0', 'max:9999'],
            'resolve_review' => ['nullable', 'boolean'],
            'settle_excess' => ['nullable', 'boolean'],
            'already_taken' => ['nullable', 'boolean'],
            'request_id' => ['required', 'string', 'min:8', 'max:64'],
            'via' => ['nullable', Rule::in(['collection_view', 'collection_display', 'runner', 'supervisor'])],
        ]);
        $items = array_map(static fn ($i) => ['line' => (int) $i['line'], 'version' => isset($i['version']) ? (int) $i['version'] : null,
            'fingerprint' => $i['fingerprint'] ?? null, 'quantity' => isset($i['quantity']) ? (float) $i['quantity'] : null,
            'destination_table' => isset($i['destination_table']) ? (string) $i['destination_table'] : null], $data['items']);
        $opt = array_intersect_key($data, array_flip(['handler_id', 'from_holder', 'holder_id', 'reason', 'kind', 'target', 'resolve_review', 'settle_excess', 'already_taken']))
            + ['confirm' => array_filter((array) ($data['confirm'] ?? []))];

        $r = $actions->act($this->staff(), $access, $data['action'], $items, $opt, $data['request_id'], $data['via'] ?? 'runner', $this->now());
        // busy (nothing saved, retry safe) and unknown_outcome (check again with the same request id) are 409 with a JSON
        // body: never a 5xx, which a proxy may replace with its own page.
        $status = match ($r['result']) {
            'applied', 'duplicate' => 200,
            default => in_array($r['results'][0]['result'] ?? '', ['not_permitted', 'handler_not_self', 'not_on_shared_screen', 'outside_scope'], true) ? 403 : 409,
        };
        $headers = ['Cache-Control' => 'no-store, private'] + ($r['result'] === 'busy' ? ['Retry-After' => '2'] : []);

        return response()->json($r, $status, $headers);
    }

    /** Read-only: was an earlier request (by its request id) saved for these items? Reconciles an unknown outcome. */
    public function outcome(Request $request, ServiceActions $actions): JsonResponse
    {
        $access = $this->access();
        abort_unless($access->canView(), 403);
        abort_unless(ServiceChecker::ready(), 503);
        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1', 'max:60'],
            'lines.*' => ['required', 'integer', 'min:1'],
            'request_id' => ['required', 'string', 'min:8', 'max:64'],
        ]);

        return response()->json($actions->outcome($data['lines'], $data['request_id']), 200, ['Cache-Control' => 'no-store, private']);
    }

    private function now(): string
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

    /**
     * Phase 6D: the version check before the board is built (FeedGate). The scope is the viewer, the stations and every
     * service permission resolved for this request, the parameters, and the collection health (provisional while stale,
     * which a stopped collector never writes): a token never matches another viewer or scope.
     *
     * @param \Closure(string $now): array<string, mixed> $build
     */
    private function reply(string $feed, ServiceAccess $access, array $params, ?string $since, \Closure $build): JsonResponse
    {
        $headers = ['Cache-Control' => 'no-store, private', 'X-Kitchen-Source' => 'application-database'];
        $now = $this->now();
        $nowC = Carbon::parse($now);
        $health = app(MonitorFeed::class)->health($nowC);
        $provisional = in_array($health['collector']['state'], ['stale', 'unavailable'], true);
        $scope = FeedGate::scope($feed, (int) $access->staff()->id, ['params' => $params, 'stations' => $access->stationIds(), 'all' => $access->allStations(),
            'permissions' => array_map(fn (string $p) => $access->has($p), ServiceAccess::PERMISSIONS), 'links' => $access->links(), 'provisional' => $provisional]);
        $gate = app(FeedGate::class);
        $generation = $gate->generation();
        $reuse = max(1, (int) config('kitchen.expo.feed_reuse_seconds', 10));
        if ($gate->reusable($since, $scope, $generation, $nowC->getTimestamp(), $reuse)) {
            return response()->json(['unchanged' => true, 'version' => $since, 'server_time' => $nowC->toIso8601String(), 'health' => $health,
                'provisional' => $provisional], 200, $headers);
        }

        $result = $build($now);
        $hash = $result['version'];
        $result['version'] = $gate->token($scope, $generation, $hash, null, $nowC->getTimestamp(), $reuse);
        $since = FeedGate::contentHash($since);
        if ($since !== null && hash_equals($hash, $since)) {
            return response()->json(['unchanged' => true, 'version' => $result['version'], 'server_time' => $result['server_time'], 'health' => $result['health'],
                'settings' => $result['settings'], 'provisional' => $result['provisional']], 200, $headers);
        }

        return response()->json($result, 200, $headers);
    }

    /** @return array<string, mixed> */
    private function pageData(ServiceAccess $access, string $feedUrl, string $via): array
    {
        $shared = $access->sharedScreen();
        $can = [];
        foreach (array_keys(ServiceAccess::ACTION_PERMISSIONS) as $a) {
            $can[$a] = $access->can($a);
        }

        return [
            'stations' => Station::query()->whereIn('id', $access->stationIds())->orderBy('sort_order')->orderBy('name')->get(['id', 'code', 'name', 'kind']),
            'allStations' => $access->allStations(),
            'cfg' => [
                'feedUrl' => $feedUrl, 'actUrl' => route('kitchen.service.act'), 'outcomeUrl' => route('kitchen.service.outcome'), 'via' => $via, 'csrf' => csrf_token(),
                'refresh' => app(KitchenSettings::class)->get('monitor.refresh_seconds'),
                'tz' => config('app.timezone'), 'me' => ['id' => (int) $access->staff()->id, 'name' => (string) $access->staff()->name],
                'shared' => $shared, 'supervisor' => $access->supervisor(), 'seesOthers' => $access->seesOthers(), 'can' => $can,
                'displayOnly' => ! in_array(true, $can, true),
                // Shared screen: authorised station personnel who may be named for each action (they hold the permission themselves
                // and are assigned to the screen's stations; the server also checks every station of each item).
                'handlers' => $shared ? collect(['collect', 'serve', 'handover', 'return'])->mapWithKeys(fn ($a) => [$a => ServiceAccess::handlers($a, $access->stationIds())])->all() : null,
                'directOverride' => $access->canDirectOverride(),
                'returnReasons' => ServiceActions::RETURN_REASONS, 'problemKinds' => ServiceActions::PROBLEM_KINDS,
            ],
        ];
    }
}
