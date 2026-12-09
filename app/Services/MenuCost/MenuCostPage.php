<?php

namespace App\Services\MenuCost;

use App\Models\MenuCostAlert;
use App\Models\MenuCostAlertItem;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Cost-alert annotations for the Menu Engineering page, from rows the page already calculated
 * (no extra Quinos query): severity per row, the page's alert filters, summary cards and the
 * latest alert of each listed item. Reads the app database only.
 */
class MenuCostPage
{
    /** Alert filters (query parameter "cost_alert"). */
    public const FILTERS = [
        'high'           => 'High cost or worse',
        'critical'       => 'Critical only (cost above price)',
        'missing_recipe' => 'Missing recipe',
        'missing_cost'   => 'Missing cost data',
        'price_fallback' => 'Price 1 fallback',
        'increased'      => 'Cost increased',
    ];

    public function __construct(private MenuCostAlertService $alerts, private MenuCostSnapshots $snapshots, private MenuCostSettings $settings)
    {
    }

    public static function filter(?string $value): string
    {
        return array_key_exists((string) $value, self::FILTERS) ? (string) $value : '';
    }

    /**
     * @return array{evals: array<int, array>, rows: Collection, cards: array, flagged: list<int>, hasHistory: bool}
     */
    public function annotate(Collection $rows, array $f, string $filter): array
    {
        $evals = [];
        $hasHistory = false;
        try {
            $evals = $this->alerts->evaluateRows($rows, (int) $f['price_level'], (string) $f['basis']);
            $hasHistory = $this->snapshots->hasHistory((int) $f['price_level'], (string) $f['basis'], now()->startOfDay());
        } catch (Throwable) {
            // App DB unavailable: the report still works, without alert annotations.
            return ['evals' => [], 'rows' => $rows, 'cards' => [], 'flagged' => [], 'hasHistory' => false, 'unavailable' => true];
        }

        $has = fn (array $e, string $reason) => in_array($reason, $e['reasons'], true);
        $sales = $rows->filter(fn ($r) => $r['sales']);
        $cards = [
            'sales_items'  => $sales->count(),
            'above_target' => $rows->filter(fn ($r) => in_array($evals[$r['id']]['severity'], ['warning', 'high', 'critical'], true))->count(),
            'negative'     => $rows->filter(fn ($r) => $evals[$r['id']]['complete'] && $r['margin'] !== null && $r['margin'] < 0)->count(),
            'missing_data' => $rows->filter(fn ($r) => $evals[$r['id']]['severity'] === 'data_issue')->count(),
            'increased'    => $hasHistory ? $rows->filter(fn ($r) => $has($evals[$r['id']], 'cost_increase'))->count() : null,
            'unresolved'   => $this->unresolvedCount(),
        ];

        $filtered = $filter === '' ? $rows : $rows->filter(function ($r) use ($evals, $filter, $has) {
            $e = $evals[$r['id']];

            return match ($filter) {
                'high'           => in_array($e['severity'], ['high', 'critical'], true),
                'critical'       => $e['severity'] === 'critical',
                'missing_recipe' => $has($e, 'missing_recipe'),
                'missing_cost'   => (bool) array_intersect($e['reasons'], MenuCostEvaluator::COST_DATA_REASONS),
                'price_fallback' => $has($e, 'price1_fallback'),
                'increased'      => $has($e, 'cost_increase'),
                default          => true,
            };
        })->values();

        $flagged = $filtered->filter(fn ($r) => $evals[$r['id']]['severity'] !== 'ok')->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        $global = $this->settings->all();

        return ['evals' => $evals, 'rows' => $filtered, 'cards' => $cards, 'flagged' => $flagged, 'hasHistory' => $hasHistory, 'unavailable' => false,
            'thresholds' => ['warning' => $global['warning_pct'], 'high' => $global['high_pct']]];
    }

    /** Latest alert per item id (reference, delivery and workflow status). @return array<int, array> */
    public function latestAlerts(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }
        try {
            $rows = MenuCostAlertItem::query()
                ->join('menu_cost_alerts as a', 'a.id', '=', 'menu_cost_alert_items.alert_id')
                ->whereIn('menu_cost_alert_items.item_id', $itemIds)
                ->orderByDesc('a.id')
                ->get(['menu_cost_alert_items.item_id', 'a.id', 'a.reference', 'a.delivery_status', 'a.workflow_status', 'a.created_at']);
        } catch (Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->item_id] ??= [
                'id' => (int) $r->id, 'reference' => $r->reference, 'delivery' => $r->delivery_status,
                'workflow' => $r->workflow_status, 'unresolved' => in_array($r->workflow_status, MenuCostAlert::UNRESOLVED, true),
            ];
        }

        return $out;
    }

    private function unresolvedCount(): int
    {
        return MenuCostAlert::whereIn('workflow_status', MenuCostAlert::UNRESOLVED)->where('delivery_status', '!=', 'draft')->count();
    }
}
