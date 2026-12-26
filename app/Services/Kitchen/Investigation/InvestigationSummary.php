<?php

namespace App\Services\Kitchen\Investigation;

use App\Models\Kitchen\ExceptionCase;
use App\Services\Kitchen\Coverage\CoverageHistory;
use App\Services\Kitchen\Exceptions\DirectPaymentPattern;
use App\Services\Kitchen\Exceptions\ExceptionCatalogue;
use App\Services\Kitchen\Exceptions\ExceptionRecorder;
use App\Services\Kitchen\Recovery\RecoveryService;
use Illuminate\Support\Carbon;

/**
 * Phase 6E.2 (RM-07): the summary at the top of a bill investigation. A read-only presenter over what
 * OrderInvestigation::build() already assembled, the recovery list and the accepted direct-payment annotation: it adds
 * no finding, changes no classification and counts nothing the other sections do not show.
 *
 * Missing kitchen records are counted from the integrity check's stored exceptions, the authority for them, with the
 * same line and modifier count as the bill incident (ExceptionRecorder::missingLines / routedModifiers). Kitchen lines
 * are never subtracted from sales lines. Only when the check has stored nothing about missing records for these bills
 * are the page's own line-level findings counted, and the summary says so.
 *
 * Headline states: investigate (an open finding needs a person), practice (every open finding matches the accepted
 * direct-payment practice; the findings stay open), not_assessable (part of the bill cannot be assessed) and clear
 * (nothing open, inside coverage). "Clear" is never a statement that paper printed.
 */
final class InvestigationSummary
{
    public const STATES = [
        'investigate' => 'Investigation required',
        'practice' => 'Consistent with accepted operational practice',
        'not_assessable' => 'Not assessable',
        'clear' => 'No issue detected',
    ];

    /** Missing-record codes and the group each is counted in. */
    private const MISSING = [
        'TXN_EXPECTED_NOT_OBSERVED' => 'expected', 'TXN_GROUP_SHORT' => 'expected',
        'TXN_PROBABLE_NOT_OBSERVED' => 'probable', 'TXN_POSSIBLE_NOT_OBSERVED' => 'possible',
    ];

    private const GROUP_LABELS = ['expected' => 'Expected, not observed', 'probable' => 'Probable missing', 'possible' => 'Possible missing'];

    private const LIVE_MISSING = ['expected_missing' => 'expected', 'probable_missing' => 'probable', 'possible_missing' => 'possible'];

    private const NOT_ASSESSABLE_KINDS = ['before_monitoring', 'unmonitored', 'routing_unavailable'];

    /** Codes the summary names on their own line; any other open finding is counted as "other". */
    private const NAMED_CODES = ['TXN_UNLOGGED_MOVE_CANDIDATE', 'TXN_DUPLICATE_KITCHEN_RECORD', 'TXN_KITCHEN_LINE_UNLINKED', 'TXN_LINK_LOW_CONFIDENCE',
        'TXN_CHANGED_AFTER_CLOSE'];

    /** Phase 6E.4B (Part E): the order in which an open finding gives the summary its next step. */
    private const NEXT_STEP_ORDER = ['TXN_EXPECTED_NOT_OBSERVED', 'TXN_GROUP_SHORT', 'TXN_PROBABLE_NOT_OBSERVED', 'TXN_CHANGED_AFTER_CLOSE',
        'TXN_UNLOGGED_MOVE_CANDIDATE', 'TXN_POSSIBLE_NOT_OBSERVED', 'TXN_DUPLICATE_KITCHEN_RECORD', 'TXN_KITCHEN_LINE_UNLINKED'];

    private const RECORD = 'kitchen record';
    private const ITEM_LINE = 'item line';
    private const FINDINGS = '#findings';
    private const IDENTITY = '#identity';

    /** @var array<string, mixed> the bill being summarised (reset by build) */
    private array $s = [];

    public function __construct(private readonly DirectPaymentPattern $directPayment)
    {
    }

    /**
     * @param array<string, mixed> $d OrderInvestigation::build() output
     * @param array<string, mixed>|null $recovery InvestigationController recovery list (null: recovery not installed)
     * @return array{state: string, headline: string, detail: string, facts: list<array<string, mixed>>,
     *               direct_payment: array<int, array<string, string>>, direct_payment_lines: array<int, array<string, mixed>>}
     */
    public function build(array $d, ?array $recovery = null, ?array $staff = null): array
    {
        $exceptions = array_values(array_map(fn ($x) => $x['exception'], $d['exceptions'] ?? []));
        $dp = $this->directPayment->assess(array_filter($exceptions, fn (ExceptionCase $e) => in_array($e->code, DirectPaymentPattern::CODES, true)));
        $isGroup = fn (ExceptionCase $e) => in_array($e->code, ExceptionCatalogue::GROUP_CODES, true);
        $isActive = fn (ExceptionCase $e) => in_array($e->status, ExceptionCatalogue::ACTIVE, true);
        $active = array_values(array_filter($exceptions, fn ($e) => $isActive($e) && ! $isGroup($e)));
        $kinds = array_count_values(array_map(fn ($f) => $f['kind'] ?? 'context', $d['findings'] ?? []));
        $pending = $d['pending_verification'] ?? ['items' => [], 'delay' => 0, 'exception' => null];

        $this->s = [
            'd' => $d, 'recovery' => $recovery, 'kinds' => $kinds, 'dp' => $dp, 'staff' => $staff,
            'active' => $active,
            'closed' => array_values(array_filter($exceptions, fn ($e) => ! $isActive($e) && ! $isGroup($e))),
            'explained' => array_values(array_filter($active, fn ($e) => isset($dp[$e->id]))),
            'needs_person' => array_values(array_filter($active, fn ($e) => $e->severity !== 'info' && ! isset($dp[$e->id]))),
            'pending' => $pending,
            'missing' => $this->missing($exceptions, $dp, $kinds, array_sum(array_column($pending['items'], 'lines'))),
            'moves' => count(array_filter($active, fn ($e) => $e->code === 'TXN_UNLOGGED_MOVE_CANDIDATE')),
            'changed' => array_values(array_filter($active, fn ($e) => $e->code === 'TXN_CHANGED_AFTER_CLOSE')),
            'duplicates' => count(array_filter($active, fn ($e) => $e->code === 'TXN_DUPLICATE_KITCHEN_RECORD')),
            'unlinked' => ($kinds['kitchen_unlinked'] ?? 0) + ($kinds['kitchen_ambiguous'] ?? 0),
            'not_assessable' => array_sum(array_intersect_key($kinds, array_flip(self::NOT_ASSESSABLE_KINDS))),
            // Phase 6E.4B.1 (Part C): inside the grace period, "awaiting" lines passed the informational threshold
            'grace' => ($kinds['grace'] ?? 0) + ($kinds['awaiting'] ?? 0),
            'awaiting' => $kinds['awaiting'] ?? 0,
        ];
        [$state, $detail] = $this->headline();
        $dpLines = [];
        $dpParents = [];
        foreach ($exceptions as $e) {
            $line = ((array) $e->details)['sales_line'] ?? null;
            if (isset($dp[$e->id]) && $line !== null) {
                $dpLines[(int) $line] = $dp[$e->id] + ['exception' => $e->id];
            }
            if (isset($dp[$e->id]) && $e->parent_exception_id !== null) {
                $dpParents[(int) $e->parent_exception_id] = ($dpParents[(int) $e->parent_exception_id] ?? 0) + 1;
            }
        }
        $snapshotLines = [];
        foreach ($d['items'] ?? [] as $row) {
            foreach (array_merge([$row], $row['children'] ?? []) as $r) {
                $snapshotLines[(int) $r['line']->id] = (int) $r['line']->quinos_sales_line_id;
            }
        }

        return ['state' => $state, 'headline' => self::STATES[$state], 'detail' => $detail,
            'facts' => array_merge($this->identityFacts(), $this->recordFacts(), $this->missingFacts(), $this->activityFacts(), $this->staffFacts(), $this->contextFacts(), $this->nextFacts($state)),
            'direct_payment' => $dp, 'direct_payment_lines' => $dpLines, 'direct_payment_parents' => $dpParents, 'snapshot_lines' => $snapshotLines];
    }

    // ── Counting ────────────────────────────────────────────────────────────────────

    /**
     * Missing kitchen records per group: lines and routed modifiers of the open exceptions; closed ones only counted.
     *
     * @param list<ExceptionCase> $exceptions
     * @return array{source: string, groups: array<string, array{lines: int, modifiers: int, exceptions: int, direct_payment: int, dp_modifiers: int}>}
     */
    private function missing(array $exceptions, array $dp, array $kinds, int $pendingLines = 0): array
    {
        $groups = [];
        $stored = 0;
        foreach ($exceptions as $e) {
            $group = self::MISSING[$e->code] ?? null;
            if ($group === null) {
                continue;
            }
            $stored++;
            if (! in_array($e->status, ExceptionCatalogue::ACTIVE, true)) {
                continue;
            }
            $details = (array) $e->details;
            $lines = ExceptionRecorder::missingLines($e->code, $details);
            $mods = ExceptionRecorder::routedModifiers((array) ($details['modifiers'] ?? []));
            $g = $groups[$group] ?? ['lines' => 0, 'modifiers' => 0, 'exceptions' => 0, 'direct_payment' => 0, 'dp_modifiers' => 0];
            $g['lines'] += $lines;
            $g['modifiers'] += $mods;
            $g['exceptions']++;
            if (isset($dp[$e->id])) {
                $g['direct_payment'] += $lines;
                $g['dp_modifiers'] += $mods;
            }
            $groups[$group] = $g;
        }
        $source = 'stored';
        if ($stored === 0) {
            // The integrity check has stored nothing about missing records here: count the page's own findings, less the
            // lines the check holds while kitchen records arrive late (Phase 6E.4B): those are shown as awaiting verification.
            foreach (self::LIVE_MISSING as $kind => $group) {
                $n = (int) ($kinds[$kind] ?? 0);
                if ($group === 'expected') {
                    $n = max(0, $n - $pendingLines);
                }
                if ($n > 0) {
                    $groups[$group] = ['lines' => $n, 'modifiers' => 0, 'exceptions' => 0, 'direct_payment' => 0, 'dp_modifiers' => 0];
                }
            }
            $source = $groups === [] ? 'none' : 'live';
        }
        $order = array_flip(array_keys(self::GROUP_LABELS));
        uksort($groups, fn ($a, $b) => $order[$a] <=> $order[$b]);

        return ['source' => $source, 'groups' => $groups];
    }

    // ── Headline ────────────────────────────────────────────────────────────────────

    /** @return array{0: string, 1: string} */
    private function headline(): array
    {
        if (($this->s['kinds']['bill_not_observed'] ?? 0) > 0) {
            return ['not_assessable', 'The collector never observed this bill, so its kitchen records cannot be assessed.'];
        }
        $reasons = $this->openReasons();
        if ($reasons !== []) {
            $missing = array_filter($this->s['missing']['groups'], fn ($g) => $g['lines'] > $g['direct_payment']) !== [];
            $tail = match (true) {
                $missing && $this->s['missing']['source'] === 'live' => ' Shown by this page; the integrity check has not recorded it yet. A missing kitchen record is not a confirmed printer failure.',
                $missing => ' A missing kitchen record is not a confirmed printer failure.',
                $this->s['moves'] > 0 => ' Not counted as missing kitchen records.',
                default => '',
            };

            return ['investigate', ucfirst(implode('; ', $reasons)) . '.' . $tail];
        }
        if ($this->s['explained'] !== []) {
            return ['practice', $this->practiceDetail()];
        }
        $why = $this->notAssessableReasons();
        if ($why !== []) {
            return ['not_assessable', 'Nothing is open, but not every record can be assessed: ' . implode('; ', $why) . '.'];
        }

        return ['clear', $this->clearDetail() . ' Paper printing is not observable.'];
    }

    /** @return list<string> what a person needs to look at, most important first */
    private function openReasons(): array
    {
        $reasons = [];
        $live = $this->s['missing']['source'] === 'live';
        foreach ($this->s['missing']['groups'] as $group => $g) {
            $lines = $g['lines'] - $g['direct_payment'];
            if ($lines > 0) {
                $reasons[] = self::missingPhrase($group, $lines, $live ? 0 : $g['modifiers'] - $g['dp_modifiers']);
            }
        }
        if ($this->s['moves'] > 0) {
            $reasons[] = self::plural($this->s['moves'], 'possible bill movement') . ' for a supervisor to decide';
        }
        if ($this->s['changed'] !== []) {
            $reasons[] = 'the bill changed after it closed, for a supervisor to review';
        }
        if ($this->s['unlinked'] > 0) {
            $reasons[] = self::plural($this->s['unlinked'], self::RECORD) . ' not linked to a sales line';
        }
        if ($this->s['duplicates'] > 0) {
            $reasons[] = self::plural($this->s['duplicates'], 'possible duplicate ' . self::RECORD);
        }
        $other = array_filter($this->s['needs_person'], fn (ExceptionCase $e) => ! isset(self::MISSING[$e->code]) && ! in_array($e->code, self::NAMED_CODES, true));
        if ($other !== []) {
            $reasons[] = self::plural(count($other), 'other open finding');
        }

        return $reasons;
    }

    private function practiceDetail(): string
    {
        $groups = $this->s['missing']['groups'];
        $lines = array_sum(array_column($groups, 'direct_payment'));
        $mods = array_sum(array_column($groups, 'dp_modifiers'));
        $n = count($this->s['explained']);

        return sprintf('%s%s without a kitchen record %s %s (category %s). Not a confirmed printer or technical failure; the %s open and counted.',
            ucfirst(self::plural($lines, 'item')), $mods > 0 ? ' (+' . self::plural($mods, 'modifier') . ')' : '',
            $lines === 1 ? 'is' : 'are', lcfirst(DirectPaymentPattern::LABEL), implode(', ', $this->categories()),
            $n === 1 ? 'finding stays' : 'findings stay');
    }

    /** ' (2 awaiting a kitchen record)' when some lines inside the grace period passed the informational threshold. */
    private function awaitingNote(): string
    {
        return $this->s['awaiting'] > 0 ? ' (' . $this->s['awaiting'] . ' awaiting a kitchen record)' : '';
    }

    /** @return list<string> */
    private function notAssessableReasons(): array
    {
        $why = [];
        if ($this->s['not_assessable'] > 0) {
            $why[] = self::plural($this->s['not_assessable'], self::ITEM_LINE) . ' outside monitoring coverage or without the routing in force at the time';
        }
        if ($this->s['grace'] > 0) {
            $why[] = self::plural($this->s['grace'], self::ITEM_LINE) . ' still inside the grace period' . $this->awaitingNote();
        }
        $pending = array_sum(array_column($this->s['pending']['items'], 'lines'));
        if ($pending > 0) {
            $why[] = self::plural($pending, self::ITEM_LINE) . ' awaiting verification while kitchen records arrive late';
        }
        // A gap or partial coverage matters only when no item line could be assessed: each line's own finding already
        // says whether it was inside coverage, so a bill whose every routed line has a kitchen record is assessed.
        $assessed = ($this->s['kinds']['linked'] ?? 0) + ($this->s['kinds']['not_expected'] ?? 0) + ($this->s['kinds']['voided'] ?? 0);
        $coverage = $this->s['d']['coverage'] ?? ['state' => 'outside', 'label' => 'Outside coverage'];
        if ($why === [] && $assessed === 0 && ($coverage['state'] !== 'covered' || ($this->s['kinds']['gaps'] ?? 0) > 0)) {
            $why[] = ($this->s['kinds']['gaps'] ?? 0) > 0 ? 'a monitoring gap overlaps the bill' : 'the bill is ' . mb_strtolower((string) $coverage['label']);
        }

        return $why;
    }

    private function clearDetail(): string
    {
        $k = $this->s['kinds'];
        $linked = $k['linked'] ?? 0;
        if ($linked > 0) {
            $partly = ($this->s['d']['coverage']['state'] ?? 'covered') !== 'covered' || ($k['gaps'] ?? 0) > 0;

            return 'Every item line routed to a Kitchen Display has a kitchen record' . ($partly ? ' (monitoring was not continuous over the bill, but every line was assessed).' : ', inside monitoring coverage.');
        }
        if (($k['not_expected'] ?? 0) > 0) {
            return 'No item on this bill was routed to a Kitchen Display, so no kitchen record was expected.';
        }
        if (($k['voided'] ?? 0) > 0) {
            return 'Every item was fully voided; no kitchen record was expected.';
        }

        return 'No item line on this bill needed a kitchen record.';
    }

    // ── Facts (only those that apply, in reading order) ────────────────────────────

    /** @return list<array<string, mixed>> */
    private function identityFacts(): array
    {
        $d = $this->s['d'];
        $id = collect($d['identity'] ?? [])->firstWhere('role', 'requested');
        $bill = $id['bill'] ?? null;
        $facts = [];
        if ($bill !== null) {
            $status = 'Open';
            if ($bill->void_check) {
                $status = 'Void-checked';
            } elseif ($bill->closed) {
                $status = 'Closed';
            }
            $business = $bill->getAttribute('source_business_date');
            $facts[] = self::fact('bill', 'Bill', '#' . $d['sales_id'] . ($bill->quinos_invoice_id ? ' · invoice ' . $bill->quinos_invoice_id : '') . ' · ' . $status,
                'Business date ' . ($business ? Carbon::parse($business)->format('d M Y') : 'not recorded'), self::IDENTITY);
            $tables = $id['tables'] ?? [];
            if (count($tables) > 1) {
                $facts[] = self::fact('table', 'Table', $tables[0] . ' to ' . end($tables), 'Original to current table', self::IDENTITY);
            } elseif ($tables !== []) {
                $facts[] = self::fact('table', 'Table', (string) $tables[0], null, self::IDENTITY);
            }
        }
        $linked = array_values(array_filter(array_map('intval', $d['bill_ids'] ?? []), fn ($b) => $b !== (int) $d['sales_id']));
        if ($linked !== []) {
            $notes = array_filter([$id['original'] ?? null, $id['current'] ?? null]);
            $facts[] = self::fact('linked', 'Linked bills', '#' . implode(', #', $linked),
                $notes === [] ? 'Linked by recorded movements or matched kitchen records' : ucfirst(implode('; ', $notes)), self::IDENTITY);
        }

        return $facts;
    }

    /** @return list<array<string, mixed>> */
    private function recordFacts(): array
    {
        $d = $this->s['d'];
        $k = $this->s['kinds'];
        $count = ['Item' => 0, 'Modifier' => 0, 'Instruction' => 0];
        $effective = 0.0;
        foreach ($d['items'] ?? [] as $row) {
            foreach (array_merge([$row], $row['children'] ?? []) as $r) {
                if (isset($count[$r['type']])) {
                    $count[$r['type']]++;
                }
                $effective += $r['type'] === 'Item' ? (float) $r['effective'] : 0.0;
            }
        }
        $parts = array_filter([
            self::plural($count['Item'], self::ITEM_LINE),
            $count['Modifier'] > 0 ? self::plural($count['Modifier'], 'modifier') : null,
            $count['Instruction'] > 0 ? self::plural($count['Instruction'], 'instruction') : null,
        ]);
        $facts = [array_sum($count) === 0
            ? self::fact('items', 'Sales items', 'None observed', null, '#items')
            : self::fact('items', 'Sales items', implode(', ', $parts), 'Effective quantity ' . OrderInvestigation::qty($effective)
                . (($d['lines_truncated'] ?? false) ? ' (only part of ' . $d['line_count'] . ' lines is shown)' : ''), '#items')];

        $orders = count($d['kitchen'] ?? []);
        $records = array_sum(array_map(fn ($o) => count($o['lines']), $d['kitchen'] ?? []));
        $notes = [];
        if (($k['linked'] ?? 0) > 0) {
            $notes[] = self::plural($k['linked'], self::ITEM_LINE) . ' linked to a kitchen record';
        }
        if (($k['not_expected'] ?? 0) > 0) {
            $notes[] = $k['not_expected'] . ' not routed to a Kitchen Display';
        }
        $facts[] = self::fact('kitchen', 'Kitchen records', $orders === 0 ? 'None observed' : self::plural($orders, 'send') . ', ' . self::plural($records, self::RECORD),
            $notes === [] ? null : ucfirst(implode('; ', $notes)), '#kitchen');

        return $facts;
    }

    /** @return list<array<string, mixed>> */
    private function missingFacts(): array
    {
        $facts = [];
        $live = $this->s['missing']['source'] === 'live';
        foreach ($this->s['missing']['groups'] as $group => $g) {
            $value = $g['modifiers'] > 0
                ? self::plural($g['lines'] + $g['modifiers'], self::RECORD) . ' (' . self::plural($g['lines'], 'item') . ', ' . self::plural($g['modifiers'], 'modifier') . ')'
                : self::plural($g['lines'], self::RECORD);
            $note = $live ? 'From this page; the integrity check has not recorded it yet' : self::plural($g['exceptions'], 'open finding');
            if ($g['direct_payment'] > 0) {
                $note .= '. ' . DirectPaymentPattern::LABEL . ($g['direct_payment'] < $g['lines'] ? ' (' . $g['direct_payment'] . ' of ' . $g['lines'] . ')' : '');
            }
            $facts[] = self::fact('missing_' . $group, self::GROUP_LABELS[$group], $value, $note . '. Not a confirmed printer failure', self::FINDINGS,
                $g['direct_payment'] >= $g['lines'] ? 'practice' : 'attention');
        }
        // Phase 6E.4B (Part E): where the missing records were expected (the Kitchen Display printers the items were routed to)
        $missingCodes = array_keys(self::MISSING);
        $stations = array_values(array_unique(array_filter(array_map(fn (ExceptionCase $e) => in_array($e->code, $missingCodes, true) ? trim((string) $e->station) : '',
            $this->s['active']))));
        if ($stations !== []) {
            $facts[] = self::fact('expected_at', 'Expected at', implode(', ', $stations), 'The Kitchen Display routing in force when the items were sent', self::FINDINGS);
        }
        $pending = $this->s['pending'];
        if ($pending['items'] !== []) {
            $lines = array_sum(array_column($pending['items'], 'lines'));
            $by = max(array_column($pending['items'], 'verify_by'));
            $facts[] = self::fact('pending', 'Verification pending', self::plural($lines, self::ITEM_LINE) . ' awaiting a kitchen record',
                sprintf('Kitchen records are arriving about %s late for every bill. Checked again automatically; still missing at %s, it is raised as a finding',
                    ExceptionRecorder::duration((int) $pending['delay']), Carbon::parse($by)->format('H:i')),
                $pending['exception'] !== null ? route('kitchen.exceptions.show', $pending['exception']) : null, 'attention');
        }
        foreach ($this->s['changed'] as $e) {
            $x = (array) $e->details;
            $facts[] = self::fact('changed_after_close', 'Changed after closing', (string) preg_replace('/^Bill \d+ changed after it closed: /', '', (string) $e->title),
                sprintf('First observed %s, after the bill was seen closed%s. For a supervisor to review; nothing is backdated',
                    isset($x['first_observed_at']) ? Carbon::parse($x['first_observed_at'])->format('d M H:i') : 'at an unknown time',
                    isset($x['closed_seen_at']) ? ' at ' . Carbon::parse($x['closed_seen_at'])->format('d M H:i') : ''),
                route('kitchen.exceptions.show', $e->id), 'attention');
        }
        if ($this->s['moves'] > 0) {
            $facts[] = self::fact('moves', 'Possible bill movements', (string) $this->s['moves'], 'A matching kitchen record is on another bill. Not counted as missing', self::FINDINGS, 'attention');
        }
        if ($this->s['unlinked'] > 0) {
            $facts[] = self::fact('unlinked', 'Unlinked kitchen records', (string) $this->s['unlinked'], 'No sales line could be matched; kept for review', self::FINDINGS, 'attention');
        }
        if ($this->s['duplicates'] > 0) {
            $facts[] = self::fact('duplicates', 'Possible duplicates', (string) $this->s['duplicates'], 'More kitchen records than sales lines for an item', '#incidents', 'attention');
        }
        $na = $this->s['not_assessable'] + $this->s['grace'];
        if (($this->s['kinds']['bill_not_observed'] ?? 0) > 0) {
            $facts[] = self::fact('not_assessable', 'Not assessable', 'Bill never observed', 'No local snapshot of the bill', self::FINDINGS, 'muted');
        } elseif ($na > 0) {
            $facts[] = self::fact('not_assessable', 'Not assessable', self::plural($na, self::ITEM_LINE),
                $this->s['grace'] > 0 ? self::plural($this->s['grace'], 'line') . ' still inside the grace period' . $this->awaitingNote() : 'Outside monitoring coverage, or the routing at the time is unknown', self::FINDINGS, 'muted');
        }
        if ($this->s['awaiting'] > 0) {
            // Informational: never an alert or a finding. The integrity check assesses the line once the grace period ends.
            $facts[] = self::fact('awaiting', 'Awaiting kitchen record', self::plural($this->s['awaiting'], self::ITEM_LINE),
                sprintf('No kitchen record yet, %s or more after the sale was first seen. Informational; assessed after the %s grace period',
                    ExceptionRecorder::duration((int) config('kitchen.integrity.awaiting_after_seconds', 120)), ExceptionRecorder::duration((int) config('kitchen.integrity.grace_seconds', 300))),
                self::FINDINGS, 'muted');
        }

        return $facts;
    }

    /** @return list<array<string, mixed>> */
    private function activityFacts(): array
    {
        $d = $this->s['d'];
        $facts = [];
        $voided = array_values(array_filter($d['cancellations'] ?? [], fn ($c) => in_array($c['kind'], ['Full void', 'Partial void'], true)));
        $voidLines = count(array_filter($d['cancellations'] ?? [], fn ($c) => $c['kind'] === 'Void line (negative quantity)'));
        if ($voided !== [] || $voidLines > 0) {
            $full = count(array_filter($voided, fn ($c) => $c['kind'] === 'Full void'));
            $notes = array_filter([$full > 0 ? $full . ' full' : null, count($voided) > $full ? (count($voided) - $full) . ' partial' : null,
                $voidLines > 0 ? self::plural($voidLines, 'void line') : null]);
            $facts[] = self::fact('cancelled', 'Cancelled', $voided === [] ? 'No voided quantity'
                : OrderInvestigation::qty(array_sum(array_column($voided, 'quantity'))) . ' on ' . self::plural(count($voided), 'line'), implode(', ', $notes), '#cancellations');
        }
        if (($d['prints'] ?? []) !== []) {
            $byLabel = array_count_values(array_column($d['prints'], 'label'));
            $facts[] = self::fact('prints', 'Print requests', implode(', ', array_map(fn ($l, $n) => $l . ($n > 1 ? ' ×' . $n : ''), array_keys($byLabel), $byLabel)),
                'Requested only. Whether paper printed is not observable', '#prints');
        }
        $recovery = $this->s['recovery'];
        if ($recovery !== null && $recovery['attempts']->isNotEmpty()) {
            $byStatus = $recovery['attempts']->countBy('status')->all();
            $facts[] = self::fact('recovery', 'Recovery', implode(', ', array_map(fn ($s, $n) => $n . ' ' . mb_strtolower(RecoveryService::STATUSES[$s] ?? $s), array_keys($byStatus), $byStatus)),
                isset($byStatus['outcome_unknown']) ? 'Outcome unknown: nothing shows that paper came out or food was made' : 'A recovery status does not show that paper came out', '#recovery');
        }

        return $facts;
    }

    /** @return list<array<string, mixed>> */
    /**
     * Phase 6E.4B.1: what staff reported about the bill, as a statement. It never changes the headline or any other fact.
     *
     * @return list<array<string, mixed>>
     */
    private function staffFacts(): array
    {
        $staff = $this->s['staff'];
        $n = $staff !== null ? $staff['rows']->count() : 0;
        if ($n === 0) {
            return [];
        }

        return [self::fact('staff_observations', 'Staff observations', $staff['outcome']['label'],
            self::plural($n, 'staff report') . '. Statements, not evidence: they change nothing else', '#staff-observations',
            $staff['outcome']['state'] === 'conflict' ? 'attention' : 'plain')];
    }

    private function contextFacts(): array
    {
        $d = $this->s['d'];
        $k = $this->s['kinds'];
        $fresh = $d['freshness'] ?? null;
        $lag = (int) config('kitchen.collector.coverage_max_lag_seconds', 300);
        $current = $fresh !== null && Carbon::parse($d['generated_at'])->diffInSeconds(Carbon::parse($fresh), true) <= $lag;
        $covered = ($d['coverage']['state'] ?? '') === 'covered' && ($k['gaps'] ?? 0) === 0;
        $span = ($d['span']['from'] ?? null) ? 'Span ' . Carbon::parse($d['span']['from'])->format('d M H:i') . ' to ' . Carbon::parse($d['span']['to'])->format('d M H:i') . '. ' : '';
        // Phase 6E.4B (Part E): each interruption over the bill with its times and cause; records from it came later by catch-up
        $gaps = array_map(fn ($g) => sprintf('Monitoring interrupted %s to %s (%s, %s)', Carbon::parse($g['from'])->format('d M H:i'), Carbon::parse($g['to'])->format('d M H:i'),
            ExceptionRecorder::duration(Carbon::parse($g['from'])->diffInSeconds(Carbon::parse($g['to']), true)), mb_strtolower(CoverageHistory::reasonLabel((string) ($g['reason'] ?? '')))),
            array_slice($d['gaps'] ?? [], 0, 3));
        $facts = [self::fact('coverage', 'Monitoring', (string) ($d['coverage']['label'] ?? 'Outside coverage') . (($k['gaps'] ?? 0) > 0 ? ', with a gap' : ''),
            $span . ($gaps === [] ? '' : implode('. ', $gaps) . '; records from then were collected afterwards, not live. ')
            . ($fresh === null ? 'The collector has not completed a cycle' : 'Collector last completed ' . Carbon::parse($fresh)->format('d M H:i') . ($current ? '' : ' (not current)')),
            null, $covered ? 'plain' : 'muted')];

        $context = [];
        if ($this->s['explained'] !== []) {
            $context[] = DirectPaymentPattern::LABEL . ': ' . self::plural(count($this->s['explained']), 'item') . ' (category ' . implode(', ', $this->categories()) . ')';
        }
        if (($k['observed_late'] ?? 0) > 0) {
            $context[] = self::plural($k['observed_late'], 'kitchen order') . ' observed late (catch-up or history import), so no live timing';
        }
        if (($d['movements'] ?? []) !== []) {
            $context[] = self::plural(count($d['movements']), 'recorded bill movement');
        }
        if ($this->s['closed'] !== []) {
            $byStatus = array_count_values(array_map(fn ($e) => ExceptionCatalogue::STATUSES[$e->status] ?? $e->status, $this->s['closed']));
            $context[] = self::plural(count($this->s['closed']), 'earlier finding') . ' no longer open ('
                . implode(', ', array_map(fn ($s, $n) => $n . ' ' . $s, array_keys($byStatus), $byStatus)) . ')';
        }
        if ($context !== []) {
            $facts[] = self::fact('context', 'Operational context', implode('. ', $context), null, null, $this->s['explained'] !== [] ? 'practice' : 'plain');
        }
        $facts[] = self::fact('paper', 'Paper printing', 'Not observable', 'Quinos does not record printing results', null, 'muted');

        return $facts;
    }

    /**
     * Phase 6E.4B (Part E): the one next step for a manager, from the catalogue's first step for the most important open
     * finding. None when nothing is open; while records are only awaiting verification the step is to wait for the recheck.
     *
     * @return list<array<string, mixed>>
     */
    private function nextFacts(string $state): array
    {
        if ($state === 'investigate') {
            $codes = array_map(fn (ExceptionCase $e) => $e->code, $this->s['needs_person']);
            $code = null;
            foreach (self::NEXT_STEP_ORDER as $c) {
                if (in_array($c, $codes, true)) {
                    $code = $c;
                    break;
                }
            }
            $code ??= $codes[0] ?? null;
            $step = $code !== null ? (ExceptionCatalogue::steps($code)[0] ?? null) : null;
            if ($step === null && $this->s['missing']['source'] === 'live') {
                $step = 'Ask the station whether the items reached it; the integrity check records the finding on its next run.';
            }

            return $step === null ? [] : [self::fact('next', 'Next step', $step, null, self::FINDINGS, 'attention')];
        }
        if ($state === 'practice') {
            return [self::fact('next', 'Next step', 'None required: the items follow the accepted practice. The findings stay open for the record.', null, self::FINDINGS)];
        }
        if ($this->s['pending']['items'] !== []) {
            return [self::fact('next', 'Next step', 'Nothing yet: the bill is checked again automatically. Ask the station only if a ticket is reported missing.', null, null)];
        }

        return [];
    }

    // ── Helpers ─────────────────────────────────────────────────────────────────────

    /** @return list<string> */
    private function categories(): array
    {
        $names = array_map(fn (ExceptionCase $e) => $this->s['dp'][$e->id]['category'] ?? null, $this->s['explained']);

        return array_values(array_unique(array_filter($names))) ?: ['configured'];
    }

    /** @return array{key: string, label: string, value: string, note: ?string, href: ?string, tone: string} */
    private static function fact(string $key, string $label, string $value, ?string $note = null, ?string $href = null, string $tone = 'plain'): array
    {
        return ['key' => $key, 'label' => $label, 'value' => $value, 'note' => $note, 'href' => $href, 'tone' => $tone];
    }

    private static function missingPhrase(string $group, int $lines, int $mods): string
    {
        $noun = ['expected' => 'expected kitchen record', 'probable' => 'probable missing kitchen record', 'possible' => 'possible missing kitchen record'][$group];
        $phrase = self::plural($lines + $mods, $noun);
        if ($mods > 0) {
            $phrase .= ' (' . self::plural($lines, 'item') . ', ' . self::plural($mods, 'modifier') . ')';
        }

        return $group === 'expected' ? $phrase . ' not observed' : $phrase;
    }

    private static function plural(int $n, string $noun): string
    {
        return $n . ' ' . ($n === 1 ? $noun : $noun . 's');
    }
}
