<?php

namespace App\Http\Controllers\Kitchen;

use App\Models\Kitchen\Station;
use App\Services\Kitchen\Expo\CoordinationChecker;
use App\Services\Kitchen\Expo\ExpoAccess;
use App\Services\Kitchen\Expo\ExpoFeed;
use App\Services\Kitchen\Monitor\MonitorFeed;
use App\Services\Kitchen\Support\FeedGate;
use App\Services\Kitchen\Monitor\KitchenSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Expo Display and Supervisor Coordination Mode (phase6a-implementation.md). Every page and the feed
 * read the application database only: no Quinos query, no write anywhere. Readiness is derived from
 * the station work items on each request (no second workflow). Station scope is applied in the feed
 * itself, so a station outside the viewer's scope is never described.
 */
class ExpoController extends KitchenController
{
    private function access(): ExpoAccess
    {
        return new ExpoAccess($this->staff());
    }

    private function notReadyExpo(string $title)
    {
        if ($view = $this->notReady($title)) {
            return $view;
        }

        return CoordinationChecker::ready() && KitchenSettings::tablesReady() ? null : view('kitchen.not-migrated', ['title' => $title]);
    }

    /** Operational Expo Mode: large cards, ready and partly ready first; ?display=1 is the full-screen touch display. */
    public function index(Request $request)
    {
        $access = $this->access();
        abort_unless($access->canView(), 403);
        if ($view = $this->notReadyExpo('Expo Display')) {
            return $view;
        }

        return view($request->boolean('display') ? 'kitchen.expo.display' : 'kitchen.expo.operational', $this->pageData($access, 'operational') + ['title' => 'Expo Display']);
    }

    /** Supervisor Coordination Mode: compact, station breakdown, attention lists, links to investigation and exceptions. */
    public function coordination()
    {
        $access = $this->access();
        abort_unless($access->canSupervise(), 403);
        if ($view = $this->notReadyExpo('Expo coordination')) {
            return $view;
        }

        return view('kitchen.expo.coordination', $this->pageData($access, 'supervisor') + ['title' => 'Expo coordination']);
    }

    /** JSON feed for the Expo screens. Application database only; an unchanged version gets a tiny reply. */
    public function feed(Request $request, ExpoFeed $feed, FeedGate $gate): JsonResponse
    {
        $access = $this->access();
        abort_unless($access->canView(), 403);
        abort_unless(CoordinationChecker::ready(), 503);
        $data = $request->validate([
            'mode' => ['nullable', Rule::in(['operational', 'supervisor'])],
            'q' => ['nullable', 'string', 'max:80'],
            'station' => ['nullable', 'integer', 'min:1'],
            'type' => ['nullable', 'string', 'max:40'],
            'state' => ['nullable', Rule::in(ExpoFeed::FILTER_STATES)],
            'scope' => ['nullable', Rule::in(ExpoFeed::SCOPES)],
            'since' => ['nullable', 'string', 'max:200'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $supervisor = ($data['mode'] ?? 'operational') === 'supervisor';
        abort_if($supervisor && ! $access->canSupervise(), 403);
        $ids = $access->stationIds();
        $station = isset($data['station']) ? (int) $data['station'] : null;
        // A station filter outside the scope is refused, not silently widened or narrowed.
        abort_if($station !== null && ! $access->allStations() && ! in_array($station, $ids, true), 403);

        $now = Carbon::now()->format('Y-m-d H:i:s');
        $visible = $access->allStations() ? null : $ids;
        $opt = [
            'q' => $data['q'] ?? null, 'station' => $station, 'type' => $data['type'] ?? null, 'state' => $data['state'] ?? null,
            'scope' => $data['scope'] ?? 'active', 'supervisor' => $supervisor, 'links' => $access->links(), 'page' => (int) ($data['page'] ?? 1),
        ];
        $headers = ['Cache-Control' => 'no-store, private', 'X-Kitchen-Source' => 'application-database'];

        // Phase 6D: the version check before the board is built (FeedGate). The board's content depends on the collection
        // health (provisional while stale), which a stopped collector never writes: it is part of the scope, read fresh.
        $nowC = Carbon::parse($now);
        $health = app(MonitorFeed::class)->health($nowC);
        $provisional = in_array($health['collector']['state'], ['stale', 'unavailable'], true);
        $scope = FeedGate::scope('expo', (int) $access->staff()->id, ['visible' => $visible, 'all' => $access->allStations(), 'opt' => $opt, 'provisional' => $provisional,
            'supervise' => $access->canSupervise()]);
        $generation = $gate->generation();
        $reuse = max(1, (int) config('kitchen.expo.feed_reuse_seconds', 10));
        if ($gate->reusable($data['since'] ?? null, $scope, $generation, $nowC->getTimestamp(), $reuse)) {
            return response()->json(['unchanged' => true, 'version' => $data['since'], 'server_time' => $nowC->toIso8601String(), 'health' => $health,
                'provisional' => $provisional], 200, $headers);
        }

        $result = $feed->build($visible, $opt, $now);
        $hash = $result['version'];
        $result['version'] = $gate->token($scope, $generation, $hash, null, $nowC->getTimestamp(), $reuse);
        $since = FeedGate::contentHash($data['since'] ?? null);
        if ($since !== null && hash_equals($hash, $since)) {
            return response()->json(['unchanged' => true, 'version' => $result['version'], 'server_time' => $result['server_time'],
                'health' => $result['health'], 'settings' => $result['settings'], 'provisional' => $result['provisional']], 200, $headers);
        }

        return response()->json($result, 200, $headers);
    }

    /** @return array<string, mixed> */
    private function pageData(ExpoAccess $access, string $mode): array
    {
        $ids = $access->stationIds();
        $types = \App\Models\Kitchen\SourceOrder::query()->where('source_created_at', '>=', Carbon::now()->subDays(7)->format('Y-m-d H:i:s'))
            ->whereNotNull('type')->distinct()->orderBy('type')->limit(12)->pluck('type')->filter(fn ($t) => trim((string) $t) !== '')->values()->all();

        return [
            'mode' => $mode,
            'stations' => Station::query()->whereIn('id', $ids)->orderBy('sort_order')->orderBy('name')->get(['id', 'code', 'name', 'kind']),
            'allStations' => $access->allStations(),
            'canSupervise' => $access->canSupervise(),
            'canConfigure' => $access->canConfigure(),
            'canMonitor' => (new \App\Services\Kitchen\Monitor\StationAccess($this->staff()))->anyView(),
            'feedUrl' => route('kitchen.expo.feed'),
            'refresh' => app(KitchenSettings::class)->get('monitor.refresh_seconds'),
            'types' => $types,
        ];
    }
}
