<?php

namespace App\Services\Kitchen\Exceptions;

use App\Models\Kitchen\ExceptionCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Phase 6E.4B.1 (Part A): the four separate facts of an investigation (phase6e4b1-incident-memory.md, section 3).
 *
 *  1. Technical finding   what the integrity check found, from its own evidence. A closure never changes it: an
 *                         inconclusive closure keeps a missing kitchen record missing, keeps its evidence and its count.
 *  2. Operational outcome what staff reported (StaffObservations), always labelled as a staff report.
 *  3. Root cause          named only by a root-cause resolution reason; otherwise "not recorded", or "undetermined"
 *                         when the investigation was closed without a determination.
 *  4. Closure             the status, the resolution reason, who decided and when.
 *
 * Nothing here says that a paper ticket printed or did not print: the portal cannot observe it.
 */
final class InvestigationOutcome
{
    /**
     * @param Collection<int, \App\Models\Kitchen\ExceptionFinding> $findings current (not superseded) technical findings
     * @param array{state: string, label: string, detail: string} $outcome StaffObservations::outcome()
     * @return list<array{key: string, label: string, value: string, detail: string, tone: string}>
     */
    public function facts(ExceptionCase $ex, Collection $findings, array $outcome): array
    {
        return [
            $this->technical($ex, $findings),
            ['key' => 'operational', 'label' => 'Operational outcome (staff reported)', 'value' => $outcome['label'], 'detail' => $outcome['detail'],
                'tone' => $outcome['state'] === 'conflict' ? 'attention' : 'muted'],
            $this->rootCause($ex),
            $this->closure($ex),
        ];
    }

    /** One line for the audit history of a closure: the facts as they stood when it was decided. */
    public function auditLine(ExceptionCase $ex, Collection $findings, array $outcome, string $reasonCode, ?string $note): string
    {
        $tech = $this->technical($ex, $findings);
        $facet = ExceptionCatalogue::RESOLUTION_FACETS[$reasonCode] ?? 'other';
        $root = $facet === 'root_cause' ? ExceptionCatalogue::RESOLUTION_REASONS[$reasonCode] : ($facet === 'undetermined' ? 'undetermined' : 'not recorded');

        return sprintf('%s. Technical finding unchanged: %s. Operational outcome (staff reported): %s. Root cause: %s.%s',
            ExceptionCatalogue::RESOLUTION_REASONS[$reasonCode] ?? $reasonCode, rtrim($tech['value'], '.'), $outcome['label'], $root,
            $note !== null ? ' Note: ' . $note : '');
    }

    private function technical(ExceptionCase $ex, Collection $findings): array
    {
        if ($ex->isIncident() && $findings->isEmpty()) {
            return ['key' => 'technical', 'label' => 'Technical finding', 'value' => 'None: a staff report is not technical evidence',
                'detail' => 'Link records to this report, or investigate the bill.', 'tone' => 'muted'];
        }
        $classes = $findings->pluck('evidence_class')->unique()->map(fn ($c) => ExceptionCatalogue::EVIDENCE_CLASSES[$c][0] ?? $c)->implode(', ');
        $holding = $ex->status === 'rejected' ? 'Rejected by a supervisor as not a problem.'
            : ($ex->condition_cleared_at !== null ? 'The condition stopped holding ' . Carbon::parse($ex->condition_cleared_at)->format('d M H:i') . '.'
                : 'The condition still held when last checked (' . Carbon::parse($ex->last_observed_at)->format('d M H:i') . ').');

        return ['key' => 'technical', 'label' => 'Technical finding', 'value' => ExceptionCatalogue::title((string) $ex->code),
            'detail' => trim(($classes !== '' ? 'Evidence: ' . $classes . '. ' : '') . $holding), 'tone' => 'muted'];
    }

    private function rootCause(ExceptionCase $ex): array
    {
        $code = (string) $ex->resolution_code;
        $facet = $ex->status === 'resolved' ? (ExceptionCatalogue::RESOLUTION_FACETS[$code] ?? 'other') : null;
        [$value, $detail] = match (true) {
            $facet === 'root_cause' => [ExceptionCatalogue::RESOLUTION_REASONS[$code], 'Named by the resolution reason.'],
            $facet === 'undetermined' => ['Undetermined', 'Closed without a determination. The finding and its evidence are kept.'],
            $ex->status === 'resolved', $ex->status === 'rejected' => ['Not recorded', 'The resolution reason does not name a cause.'],
            default => ['Not determined yet', 'Named only when a supervisor closes the investigation with a root-cause reason.'],
        };

        return ['key' => 'root_cause', 'label' => 'Root cause', 'value' => $value, 'detail' => $detail, 'tone' => 'muted'];
    }

    private function closure(ExceptionCase $ex): array
    {
        $status = ExceptionCatalogue::STATUSES[$ex->status] ?? $ex->status;
        if (! in_array($ex->status, ExceptionCatalogue::CLOSED, true)) {
            return ['key' => 'closure', 'label' => 'Investigation', 'value' => $ex->status === 'open' ? 'Open' : 'Open: ' . $status, 'detail' => 'A supervisor closes it with a reason.', 'tone' => 'muted'];
        }
        $reason = $ex->status === 'resolved' ? (ExceptionCatalogue::RESOLUTION_REASONS[$ex->resolution_code] ?? (string) $ex->resolution_code) : null;
        $by = $ex->decided_at ? trim(($ex->decider->name ?? 'a supervisor') . ', ' . Carbon::parse($ex->decided_at)->format('d M Y H:i')) : null;
        $detail = match (true) {
            $ex->resolution_code === 'inconclusive' => 'Closed as inconclusive: not a recovery, not a rejection, and the missing-record count is unchanged.',
            $ex->status === 'auto_cleared' => 'Closed by the system when the condition stopped holding.',
            default => 'Closed.',
        };

        return ['key' => 'closure', 'label' => 'Investigation', 'value' => $status . ($reason ? ': ' . $reason : ''),
            'detail' => trim(($by ? 'By ' . $by . '. ' : '') . $detail), 'tone' => 'muted'];
    }
}
