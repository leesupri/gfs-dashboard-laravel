<?php

namespace App\Services\Kitchen\Reports;

use App\Models\Kitchen\CollectorState;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Services\Kitchen\Coverage\CoverageTracker;
use App\Services\Kitchen\Sync\KitchenSync;
use Illuminate\Support\Carbon;

/**
 * Phase 1 shadow comparison (roadmap.md, Phase 1 exit): over a period, how many Kitchen
 * Display-eligible sales lines have a linked kitchen record, how many do not, and how sure
 * the links are. It reports observations only: it raises no exception and says nothing about
 * paper tickets. Reads the application database only.
 */
final class ShadowComparison
{
    public function __construct(private readonly int $graceSeconds, private readonly int $maxLagSeconds)
    {
    }

    /** @return array<string, mixed> */
    public function report(string $from, string $to, int $examples = 10): array
    {
        $cutoff = Carbon::now()->subSeconds($this->graceSeconds)->format('Y-m-d H:i:s');
        $lines = SalesLineSnapshot::query()->whereBetween('source_created_at', [$from, $to])
            ->where('type', 1)->where('quantity', '>', 0)->whereNull('quinos_parent_id')->get();
        $eligible = $lines->filter(fn (SalesLineSnapshot $s) => ! empty($s->kds_printer_ids));
        $links = LineLink::query()->whereIn('sales_line_snapshot_id', $eligible->pluck('id'))->where('state', '!=', 'rejected')
            ->whereIn('link_kind', ['item', 'void'])->get()->groupBy('sales_line_snapshot_id');

        $coverage = new CoverageTracker($this->maxLagSeconds);
        $lastSuccess = CollectorState::query()->find(KitchenSync::LINES)?->last_success_at?->format('Y-m-d H:i:s');
        $summary = ['eligible' => 0, 'linked' => 0, 'not_linked' => 0, 'not_linked_outside_coverage' => 0, 'within_grace' => 0,
            'voided_before_send' => 0, 'routing_basis_uncertain' => 0];
        $confidence = ['high' => 0, 'medium' => 0, 'low' => 0];
        $missing = [];

        foreach ($eligible as $s) {
            $summary['eligible']++;
            if (! \App\Services\Kitchen\Routing\ConfigObservation::confirmed($s->routing_basis)) {
                $summary['routing_basis_uncertain']++;
            }
            $l = $links->get($s->id);
            if ($l !== null) {
                $summary['linked']++;
                $best = $l->sortBy(fn ($x) => ['high' => 0, 'medium' => 1, 'low' => 2][$x->confidence] ?? 3)->first();
                $confidence[$best->confidence] = ($confidence[$best->confidence] ?? 0) + 1;
                continue;
            }
            if ($s->first_seen_at->format('Y-m-d H:i:s') > $cutoff) {
                $summary['within_grace']++;
                continue;
            }
            if ($s->effectiveQuantity() <= 0) {
                $summary['voided_before_send']++;   // fully voided: may never have been sent
                continue;
            }
            if (! $coverage->covered(KitchenSync::LINES, $s->first_seen_at->format('Y-m-d H:i:s'), $lastSuccess)) {
                $summary['not_linked_outside_coverage']++;
                continue;
            }
            $summary['not_linked']++;
            if (count($missing) < $examples) {
                $missing[] = ['sales_line' => (int) $s->quinos_sales_line_id, 'bill' => (int) $s->quinos_sales_id,
                    'description' => $s->description, 'quantity' => (float) $s->quantity, 'at' => $s->source_created_at?->format('Y-m-d H:i:s'),
                    'kds_printers' => $s->kds_printer_ids, 'routing_basis' => $s->routing_basis];
            }
        }

        $kitchen = SourceLine::query()->whereBetween('source_created_at', [$from, $to])->get();

        return [
            'period' => ['from' => $from, 'to' => $to],
            'sales_lines' => $summary,
            'link_confidence' => $confidence,
            'kitchen_lines' => [
                'total' => $kitchen->count(),
                'match' => $kitchen->countBy(fn ($k) => $k->match_status ?? 'pending')->all(),
                'routing' => $kitchen->countBy(fn ($k) => $k->routing_status ?? 'unknown')->all(),
                'removed' => $kitchen->where('presence', 'removed')->count(),
                'observed_late' => $kitchen->where('observed_late', true)->count(),
            ],
            'examples_not_linked' => $missing,
        ];
    }
}
