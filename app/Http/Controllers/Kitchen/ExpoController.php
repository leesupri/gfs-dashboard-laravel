<?php

namespace App\Http\Controllers\Kitchen;

use App\Models\Kitchen\Station;
use App\Services\Kitchen\Expo\CoordinationChecker;
use App\Services\Kitchen\Expo\ExpoAccess;
use App\Services\Kitchen\Expo\ExpoFeed;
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
    public function feed(Request $request, ExpoFeed $feed): JsonResponse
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
            'since' => ['nullable', 'string', 'max:40'],
        ]);
        $supervisor = ($data['mode'] ?? 'operational') === 'supervisor';
        abort_if($supervisor && ! $access->canSupervise(), 403);
        $ids = $access->stationIds();
        $station = isset($data['station']) ? (int) $data['station'] : null;
        // A station filter outside the scope is refused, not silently widened or narrowed.
        abort_if($station !== null && ! $access->allStations() && ! in_array($station, $ids, true), 403);

        $result = $feed->build($access->allStations() ? null : $ids, [
            'q' => $data['q'] ?? null, 'station' => $station, 'type' => $data['type'] ?? null, 'state' => $data['state'] ?? null,
            'scope' => $data['scope'] ?? 'active', 'supervisor' => $supervisor, 'links' => $access->links(),
        ], Carbon::now()->format('Y-m-d H:i:s'));

        $headers = ['Cache-Control' => 'no-store, private', 'X-Kitchen-Source' => 'application-database'];
        if (($data['since'] ?? null) !== null && hash_equals($result['version'], (string) $data['since'])) {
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
