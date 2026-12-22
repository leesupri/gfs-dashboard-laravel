<?php

namespace App\Services\Kitchen\Exceptions;

/**
 * Codes, statuses, transitions, resolution reasons and evidence classes of the Exception
 * Management Centre (exception-management.md, 4 and 7; order-integrity.md, 3.6).
 * Wording rule: "expected kitchen record not observed", never "unsent order".
 */
final class ExceptionCatalogue
{
    /** code => [title, check_type, severity, explanation] */
    public const CODES = [
        'TXN_EXPECTED_NOT_OBSERVED' => ['Expected kitchen record not observed', 'transaction', 'warning',
            'A saved sales line routed to a Kitchen Display printer has no matching kitchen record after the grace period, inside monitoring coverage.'],
        'TXN_GROUP_SHORT' => ['Kitchen records short for a repeated item', 'transaction', 'warning',
            'A bill has more sales lines of this item than kitchen lines. Which line is missing cannot be determined.'],
        'TXN_DUPLICATE_KITCHEN_RECORD' => ['Possible duplicate kitchen record', 'transaction', 'warning',
            'A bill has more kitchen lines of this item than sales lines: possible duplicate preparation.'],
        'TXN_QUANTITY_MISMATCH' => ['Kitchen quantity differs from the bill', 'transaction', 'review',
            'The kitchen records were matched, but their total quantity differs from the sales lines.'],
        'TXN_LINK_LOW_CONFIDENCE' => ['Ambiguous kitchen match', 'transaction', 'review',
            'A kitchen line has several equally good sales-line candidates, or was matched only by the same table (pass 3).'],
        'TXN_KITCHEN_LINE_UNLINKED' => ['Kitchen record without a sales line', 'transaction', 'warning',
            'A kitchen line has no sales-line candidate (for example a test record, or a line removed from the bill).'],
        'TXN_SOURCE_REMOVED_UNEXPECTEDLY' => ['Kitchen record removed unexpectedly', 'transaction', 'warning',
            'Quinos removed a kitchen record that its 7-day cleanup would not remove (not bumped, or younger than 7 days). The local copy is kept.'],
        'ROUTING_STATION_UNRESOLVED' => ['Kitchen station string not resolved', 'routing', 'review',
            'The station string on kitchen lines does not map to exactly one printer in the configuration snapshot at send time.'],
        'COL_COVERAGE_GAP' => ['Monitoring coverage gap', 'coverage', 'warning',
            'The collector did not monitor Quinos for longer than the coverage limit. Missing records in the gap cannot be assessed.'],
        'COL_COLLECTOR_STALE' => ['Collector not running', 'coverage', 'error',
            'No successful collection for longer than the coverage limit. Monitoring is currently not reliable.'],
        'BURST' => ['Burst of exceptions', 'burst', 'error',
            'Many exceptions of one type in a short time. This usually means a collector, Quinos or configuration problem rather than separate failures.'],
    ];

    public const SEVERITIES = ['error' => 'Error', 'warning' => 'Warning', 'review' => 'Review', 'info' => 'Info'];

    public const STATUSES = [
        'open' => 'Open', 'investigating' => 'Investigating', 'confirmed' => 'Confirmed',
        'rejected' => 'Rejected', 'resolved' => 'Resolved', 'auto_cleared' => 'AutoCleared',
    ];

    public const ACTIVE = ['open', 'investigating', 'confirmed'];
    public const CLOSED = ['rejected', 'resolved', 'auto_cleared'];

    /**
     * Staff transitions: target => [allowed from statuses, permission level, reason required].
     * 'work' = kitchen.exceptions.work, 'decide' = kitchen.exceptions.decide (supervisor).
     * auto_cleared is set by the system only (from open).
     */
    public const TRANSITIONS = [
        'investigating' => [['open'], 'work', false],
        'confirmed' => [['investigating'], 'decide', false],
        'rejected' => [['open', 'investigating'], 'decide', true],
        'resolved' => [['investigating', 'confirmed'], 'decide', true],
        'open' => [['resolved', 'rejected', 'auto_cleared'], 'decide', true],   // reopen
    ];

    public const RESOLUTION_REASONS = [
        'late_sync' => 'Late sync (record arrived later)',
        'prepared_from_paper' => 'Prepared from the paper ticket',
        'not_required' => 'Not required (no preparation)',
        'config_corrected' => 'Configuration corrected',
        'config_intended' => 'Configuration is intended',
        'pos_operator_error' => 'POS operator error',
        'printer_fault' => 'Printer fault',
        'paper_ticket_lost' => 'Paper ticket lost',
        'item_voided' => 'Item voided',
        'duplicate_prepared' => 'Duplicate prepared',
        'test_transaction' => 'Test transaction',
        'removed_by_quinos_cleanup' => 'Removed by Quinos cleanup',
        'cannot_determine' => 'Cannot determine',
        'other' => 'Other',
    ];

    /** Resolution reasons that need a note in any case. */
    public const NOTE_REQUIRED_REASONS = ['other', 'cannot_determine'];

    public const INCIDENT_CATEGORIES = [
        'missing_item' => 'Item never arrived',
        'late_item' => 'Item late',
        'wrong_item' => 'Wrong item prepared',
        'duplicate_prepared' => 'Item prepared twice',
        'wrong_station' => 'Wrong station',
        'paper_ticket_missing' => 'Paper ticket missing',
        'paper_ticket_unreadable' => 'Paper ticket unreadable',
        'printer_fault' => 'Printer fault',
        'screen_fault' => 'Screen fault',
        'other' => 'Other',
    ];

    public const EVIDENCE_CLASSES = [
        'confirmed' => ['Confirmed', 'Directly recorded evidence'],
        'inferred' => ['Inferred', 'Derived from recorded evidence by a versioned rule'],
        'uncertain' => ['Uncertain', 'Ambiguous or insufficient matching evidence'],
        'outside_coverage' => ['Outside coverage', 'The collector was not reliably monitoring this period'],
        'unavailable' => ['Unavailable', 'The source does not provide this information'],
    ];

    public const ORIGINS = ['integrity_check' => 'Integrity check', 'collector' => 'Collector', 'manual' => 'Staff report', 'system' => 'System grouping'];

    public static function title(string $code): string
    {
        if (str_starts_with($code, 'INCIDENT_')) {
            return 'Staff report: ' . (self::INCIDENT_CATEGORIES[strtolower(substr($code, 9))] ?? 'Incident');
        }

        return self::CODES[$code][0] ?? $code;
    }

    public static function explanation(string $code): ?string
    {
        return self::CODES[$code][3] ?? null;
    }

    /** @return list<string> codes a person can filter by (incidents included) */
    public static function filterCodes(): array
    {
        $codes = array_keys(self::CODES);
        foreach (array_keys(self::INCIDENT_CATEGORIES) as $c) {
            $codes[] = 'INCIDENT_' . strtoupper($c);
        }

        return $codes;
    }
}
