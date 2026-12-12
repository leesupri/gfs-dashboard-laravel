<?php

/*
 * Recipe Studio — Q-09 hand-costing helper (read-only).
 * See docs/recipe-studio/production-verification.md, section Q-09.
 *
 *   php q09-hand-costing.php --candidates              ranked list of suitable produced items (PRIVATE: names)
 *   php q09-hand-costing.php ITEM_ID                   full worksheet input            (PRIVATE: names, costs)
 *   php q09-hand-costing.php ITEM_ID --summary         sanitized ratios only, safe to record
 *   optional: --threshold=10                           investigation threshold in percent (Q-19, default 10)
 *
 * SELECT only, by primary or indexed keys, bounded. The operator still checks the arithmetic by hand
 * and confirms the meaning of "production" with the Quinos operator: a small difference between
 * the hand calculation and averageCost is NOT proof of the costing semantics (Q-19).
 *
 * Exit code: 0 = done, 1 = item not found or database error, 2 = wrong arguments.
 * Operator procedure: docs/recipe-studio/operator-procedure.md
 * Local test (development PC):  GFS_BASE=/path/to/project php q09-hand-costing.php --candidates
 */

/* ── Pure helpers (no database). Tests load them with RS_VERIFY_LIBRARY_ONLY defined. ── */

/** Cost per inventory unit under each reading of `production`. @return array{H1: ?float, H2: ?float, H3: float} */
function rs_q09_hypotheses(float $batch, float $production, float $conversion): array
{
    return [
        'H1' => $production > 0 ? $batch / $production : null,                                       // inventory units per run
        'H2' => ($production > 0 && $conversion > 0) ? $batch / ($production / $conversion) : null,   // recipe units per run
        'H3' => $batch,                                                                               // production ignored
    ];
}

/** Percentage by which $reference differs from $value, or null when either is unusable. */
function rs_q09_deviation(?float $value, float $reference): ?float
{
    return ($value !== null && $value > 0 && $reference > 0) ? ($reference / $value - 1) * 100 : null;
}

/** A non-reversible short reference, so the sanitized record can be matched to the private worksheet. */
function rs_q09_reference(int $itemId): string
{
    return substr(hash('sha256', 'rs-q09:' . $itemId), 0, 10);
}

/** Signed percentage for the sanitized record, or n/a. */
function rs_q09_pct(?float $d): string
{
    return $d === null ? 'n/a' : sprintf('%+.1f%%', $d);
}

/** Key of the hypothesis with the smallest absolute deviation, or null when none is usable. */
function rs_q09_closest(array $deviations): ?string
{
    $usable = array_filter($deviations, fn ($d) => $d !== null);
    if ($usable === []) {
        return null;
    }
    $abs = array_map('abs', $usable);

    return (string) array_search(min($abs), $abs, true);
}

/**
 * Sanitized lines about the latest production record. @return list<string>
 *
 * @param ?array{age_days: int, negative: int, zero: int, positive: int, recomputed_unit_cost: ?float, unit_cost: float} $r
 */
function rs_q09_record_lines(?array $r, float $conversion, float $averageCost): array
{
    if ($r === null) {
        return ['Production record: none found'];
    }

    return [
        sprintf('Latest production record: %d days old; ingredient lines: %d consumption (negative), %d zero, %d positive%s',
            $r['age_days'], $r['negative'], $r['zero'], $r['positive'],
            $r['positive'] > 0 ? ' (CHECK: a positive line adds stock and lowers the product cost)' : ''),
        'Product unitCost recomputed with the Quinos formula vs stored: '
            . rs_q09_pct($r['recomputed_unit_cost'] === null ? null : rs_q09_deviation($r['recomputed_unit_cost'], $r['unit_cost'])),
        'averageCost vs product unitCost x conversion: ' . rs_q09_pct(rs_q09_deviation($r['unit_cost'] * $conversion, $averageCost))
            . ' (0 means averageCost was set by this production)',
    ];
}

/**
 * Sanitized summary: ratios, flags and counts only. No names, codes, ids, quantities or money.
 *
 * @param array{item_id: int, complete: bool, single_level: bool, lines: int, batch: float, production: float,
 *              conversion: float, average_cost: float, record: ?array{age_days: int, negative: int, zero: int,
 *              positive: int, recomputed_unit_cost: ?float, unit_cost: float}, line_gaps?: list<string>} $m
 * @return list<string>
 */
function rs_q09_summary(array $m, float $threshold): array
{
    $yesNo = fn (bool $b) => $b ? 'yes' : 'no';
    $band = function (?float $d) use ($threshold): string {
        if ($d === null) {
            return '';
        }

        return abs($d) <= $threshold ? ' (within threshold)' : ' (ABOVE threshold: investigate)';
    };
    $h = rs_q09_hypotheses($m['batch'], $m['production'], $m['conversion']);
    $dev = array_map(fn ($v) => rs_q09_deviation($v, $m['average_cost']), $h);
    $fmt = fn (string $k) => rs_q09_pct($dev[$k]) . $band($dev[$k]);

    return [
        'Q09 item reference: ' . rs_q09_reference($m['item_id']),
        sprintf('Recipe lines: %d; batch cost complete: %s; single level: %s; production <> 1: %s; conversion <> 1: %s',
            $m['lines'], $m['complete'] ? 'yes' : 'NO', $yesNo($m['single_level']),
            $yesNo($m['production'] != 1.0), $yesNo($m['conversion'] != 1.0)),
        sprintf('Investigation threshold: %s%%', rtrim(rtrim(number_format($threshold, 2, '.', ''), '0'), '.')),
        'H1 batch / production (inventory units per run) vs averageCost: ' . $fmt('H1'),
        'H2 batch / (production / conversion) (recipe units) vs averageCost: ' . $fmt('H2'),
        'H3 batch (production ignored) vs averageCost: ' . $fmt('H3'),
        'Closest hypothesis: ' . (rs_q09_closest($dev) ?? 'n/a'),
        ...rs_q09_record_lines($m['record'], $m['conversion'], $m['average_cost']),
        ...($m['line_gaps'] ?? []),
        'Note: a difference within the threshold only means no investigation is needed. It is NOT proof of the'
            . ' costing semantics; Q09-1 and Q09-2 need the hand calculation and the Quinos operator\'s confirmation.',
    ];
}

/**
 * Production-record ingredient lines per item, as Quinos's ProductionService.save values them:
 * quantities are in the ingredient's recipe units and stored negative for consumption; unitCost is the
 * ingredient's cost per inventory unit when the line was made. cost = −quantity × unitCost ÷ conversion.
 *
 * @param list<array{item_id: int, qty: float, unit_cost: float, conversion: float}> $record
 * @return array<int, array{consumed: float, cost: float}>
 */
function rs_q09_aggregate_record(array $record): array
{
    $out = [];
    foreach ($record as $r) {
        $id = (int) $r['item_id'];
        $c = (float) $r['conversion'] > 0 ? (float) $r['conversion'] : 1.0;
        $out[$id]['consumed'] = ($out[$id]['consumed'] ?? 0.0) - (float) $r['qty'];
        $out[$id]['cost'] = ($out[$id]['cost'] ?? 0.0) - (float) $r['qty'] * (float) $r['unit_cost'] / $c;
    }

    return $out;
}

/** Counts of consumption (negative), zero and positive ingredient lines. @return array{negative: int, zero: int, positive: int} */
function rs_q09_sign_counts(array $record): array
{
    $n = ['negative' => 0, 'zero' => 0, 'positive' => 0];
    foreach ($record as $r) {
        $q = (float) $r['qty'];
        $n[$q < 0 ? 'negative' : ($q > 0 ? 'positive' : 'zero')]++;
    }

    return $n;
}

/** Median of a non-empty list. */
function rs_q09_median(array $values): float
{
    sort($values);
    $n = count($values);

    return $n % 2 ? (float) $values[intdiv($n, 2)] : ((float) $values[$n / 2 - 1] + (float) $values[$n / 2]) / 2;
}

/**
 * Sanitized, exact decomposition of (averageCost − H1) against the latest production record, in points of H1.
 *
 * Per inventory unit of product output (Qinv = output ÷ product conversion), for each recipe line i:
 *   plan  x_i = recipe qty ÷ production            today's price π_i = averageCost_i ÷ conversion_i
 *   actual y_i = consumed ÷ Qinv                   price then    ρ_i = line unitCost ÷ conversion_i
 * (quantities in the ingredient's recipe units, prices per recipe unit; as ProductionService.save values them)
 *   H1 = Σ x·π over all recipe lines;   recorded = Σ y·ρ over all record lines = recomputed product unitCost × conversion
 * The categories add up exactly:
 *   yield      (k − 1)·Σ x·π (matched)   k = median of y/x over ≥ 3 consumed lines (else k = 1): a common factor on
 *                                        every line = the output differed from the plan
 *   quantity   Σ (y − k·x)·π (matched)  line-specific: hand edits at production, or recipe quantities changed since
 *   price      Σ y·(ρ − π) (matched)     ingredient cost then vs today
 *   lines      Σ y·ρ (extra) − Σ x·π (missing)   ingredients added to or removed from the recipe since, or swapped
 *   conversion stored unitCost·c − recomputed unitCost·c   conversion factors changed since, or the record was edited after saving
 *   later      averageCost − stored unitCost·c             averageCost changed after this production
 *
 * @param array{recipe: list<array{idx: int, item_id: int, qty: float, conversion: float, average: float}>,
 *              record: list<array{item_id: int, qty: float, unit_cost: float, conversion: float}>,
 *              production: float, conversion: float, h1: ?float, output: float, stored_unit_cost: float, average_cost: float} $in
 * @return list<string>
 */
function rs_q09_breakdown(array $in): array
{
    $P = $in['production'];
    $c = $in['conversion'];
    $h1 = $in['h1'];
    if ($P <= 0 || $c <= 0 || $in['output'] <= 0 || $h1 === null || $h1 <= 0 || $in['record'] === []) {
        return ['Line breakdown: n/a (no usable production record or H1)'];
    }
    $qInv = $in['output'] / $c;
    $rec = rs_q09_aggregate_record($in['record']);
    $pts = fn (float $v) => $v / $h1 * 100;
    $lines = [];
    $matched = [];
    $sum = ['yield' => 0.0, 'quantity' => 0.0, 'price' => 0.0, 'lines' => 0.0];
    foreach ($in['recipe'] as $l) {
        $ci = (float) $l['conversion'] > 0 ? (float) $l['conversion'] : 1.0;
        $x = (float) $l['qty'] / $P;
        $pi = (float) $l['average'] / $ci;
        $id = (int) $l['item_id'];
        if (!isset($rec[$id])) {
            $sum['lines'] -= $x * $pi;
            $lines[] = sprintf('  position %d: not in the production record; gap %+.1f pts', (int) $l['idx'], $pts(-$x * $pi));
            continue;
        }
        $y = $rec[$id]['consumed'] / $qInv;
        $yRho = $rec[$id]['cost'] / $qInv;                        // Σ consumed × unitCost ÷ conversion, per output
        $rho = $rec[$id]['consumed'] != 0.0 ? $rec[$id]['cost'] / $rec[$id]['consumed'] : $pi;
        $matched[] = ['idx' => (int) $l['idx'], 'x' => $x, 'y' => $y, 'pi' => $pi, 'rho' => $rho, 'yRho' => $yRho];
        unset($rec[$id]);
    }
    $ratios = array_map(fn ($m) => $m['y'] / $m['x'], array_filter($matched, fn ($m) => $m['x'] > 0 && $m['y'] > 0 && $m['pi'] > 0));
    // A common factor needs at least three consumed lines; with fewer, yield cannot be told apart from edits.
    $separable = count($ratios) >= 3;
    $k = $separable ? rs_q09_median(array_values($ratios)) : 1.0;
    foreach ($matched as $m) {
        $sum['yield'] += ($k - 1) * $m['x'] * $m['pi'];
        $sum['quantity'] += ($m['y'] - $k * $m['x']) * $m['pi'];
        $sum['price'] += $m['yRho'] - $m['y'] * $m['pi'];
        if ($m['y'] <= 0) {
            $what = $m['y'] < 0 ? 'recorded as an addition, not consumption (CHECK)' : 'recorded quantity 0';
            $lines[] = sprintf('  position %d: %s; gap %+.1f pts', $m['idx'], $what, $pts($m['yRho'] - $m['x'] * $m['pi']));
            continue;
        }
        $lines[] = sprintf('  position %d: quantity %s; price %s; gap %+.1f pts', $m['idx'],
            rs_q09_pct(rs_q09_deviation($m['x'], $m['y'])), rs_q09_pct(rs_q09_deviation($m['pi'], $m['rho'])),
            $pts($m['yRho'] - $m['x'] * $m['pi']));
    }
    if ($rec !== []) {
        $extra = array_sum(array_column($rec, 'cost')) / $qInv;
        $sum['lines'] += $extra;
        $lines[] = sprintf('  record lines not in the recipe: %d; gap %+.1f pts', count($rec), $pts($extra));
    }
    $recomputed = array_sum(array_map(fn ($m) => $m['yRho'], $matched)) + ($rec !== [] ? $extra : 0.0);
    $conversion = $in['stored_unit_cost'] * $c - $recomputed;
    $later = $in['average_cost'] - $in['stored_unit_cost'] * $c;
    $total = array_sum($sum) + $conversion + $later;

    return [
        'Line breakdown against the latest production record (recipe position; quantity = consumed per output vs recipe /'
            . ' production; price = unit cost used then vs today\'s average; gap in points of H1):',
        ...$lines,
        'Decomposition of averageCost vs H1 (points of H1; the parts add up):',
        $separable
            ? sprintf('  production yield (common quantity factor %s on every line): %+.1f pts', rs_q09_pct(($k - 1) * 100), $pts($sum['yield']))
            : '  production yield: not separable (fewer than 3 consumed lines); included in the quantities below',
        sprintf('  ingredient quantities beyond that (hand edits, or recipe quantities changed since): %+.1f pts', $pts($sum['quantity'])),
        sprintf('  ingredient prices (then vs today): %+.1f pts', $pts($sum['price'])),
        sprintf('  recipe lines added or removed since the production: %+.1f pts', $pts($sum['lines'])),
        sprintf('  conversion factors changed since, or the record edited after saving: %+.1f pts', $pts($conversion)),
        sprintf('  averageCost changed after this production: %+.1f pts', $pts($later)),
        sprintf('  total: %+.1f pts (= averageCost vs H1)', $pts($total)),
    ];
}

/** A raw number for the hand-calculation inputs: up to 15 significant digits, no grouping, '.' as decimal point. */
function rs_q09_raw(mixed $v): string
{
    return $v === null ? 'NULL' : sprintf('%.15G', (float) $v);
}

/**
 * The hand-calculation inputs (PRIVATE), one fixed-format line each, read by the independent check in
 * operator-procedure.md section 11. Raw database values, so rounding in the worksheet cannot hide a difference.
 *
 * @param array{production: mixed, conversion: mixed, average: mixed} $item
 * @param list<array{idx: int, item_id: int, qty: mixed, conversion: mixed, average: mixed}> $recipe
 * @param ?array{qty: mixed, unit_cost: mixed} $output  the latest production's product line, or null
 * @param list<array{item_id: int, qty: mixed, unit_cost: mixed, conversion: mixed}> $record
 * @return list<string>
 */
function rs_q09_hand_inputs(array $item, array $recipe, ?array $output, array $record): array
{
    $out = ['HAND-CALCULATION INPUTS (raw database values, for operator-procedure.md section 11; PRIVATE)',
        sprintf('HC ITEM production=%s conversion=%s average=%s',
            rs_q09_raw($item['production']), rs_q09_raw($item['conversion']), rs_q09_raw($item['average']))];
    foreach ($recipe as $l) {
        $out[] = sprintf('HC RECIPE pos=%d item=%d qty=%s conversion=%s average=%s', $l['idx'], $l['item_id'],
            rs_q09_raw($l['qty']), rs_q09_raw($l['conversion']), rs_q09_raw($l['average']));
    }
    if ($output !== null) {
        $out[] = sprintf('HC OUTPUT qty=%s unitCost=%s', rs_q09_raw($output['qty']), rs_q09_raw($output['unit_cost']));
        foreach ($record as $l) {
            $out[] = sprintf('HC LINE item=%d qty=%s unitCost=%s conversion=%s', $l['item_id'],
                rs_q09_raw($l['qty']), rs_q09_raw($l['unit_cost']), rs_q09_raw($l['conversion']));
        }
    }

    return $out;
}

/** A database error without the host, port, database or SQL that Laravel adds to its message. */
function rs_q09_error(Throwable $e): string
{
    $root = $e;
    while ($root->getPrevious() !== null) {
        $root = $root->getPrevious();
    }

    // Same rules as rs_verify_error in quinos-readonly-check.php: no Laravel connection suffix,
    // no 'account'@'host', no IP address.
    $message = (string) preg_replace('/\s*\(Connection:.*$/s', '', $root->getMessage());
    $message = (string) preg_replace('/([`\'])[^`\']*\1@([`\'])[^`\']*\2/', '<account>', $message);
    $message = (string) preg_replace('/\b\d{1,3}(\.\d{1,3}){3}(:\d+)?\b/', '<host>', $message);

    return get_class($root) . ': ' . mb_substr($message, 0, 200);
}

if (defined('RS_VERIFY_LIBRARY_ONLY')) {
    return;
}

/* ── Run ──────────────────────────────────────────────────────────────────────── */

$base = getenv('GFS_BASE') ?: '/var/www/html';
require $base . '/vendor/autoload.php';
$app = require $base . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$db = Illuminate\Support\Facades\DB::connection('reports_mysql');
$run = function (string $sql, array $bindings = []) use ($db): array {
    if (!preg_match('/^\s*SELECT\s/i', $sql)) {
        throw new RuntimeException('Refused: only SELECT statements are allowed.');
    }

    return $db->select($sql, $bindings);
};
$in = fn (array $ids) => implode(',', array_fill(0, count($ids), '?'));
$n = fn ($v, int $d = 4) => $v === null ? 'NULL' : number_format((float) $v, $d, '.', ',');

$args = array_slice($argv ?? [], 1);
$candidates = in_array('--candidates', $args, true);
$summary = in_array('--summary', $args, true);
$threshold = 10.0;
$itemId = null;
foreach ($args as $a) {
    if (preg_match('/^--threshold=(\d{1,2}(\.\d+)?)$/', $a, $m)) { $threshold = (float) $m[1]; }
    elseif (ctype_digit($a)) { $itemId = (int) $a; }
    elseif (!in_array($a, ['--candidates', '--summary'], true)) { $itemId = -1; }
}
if (!$candidates && ($itemId === null || $itemId < 1)) {
    fwrite(STDERR, "Usage: php q09-hand-costing.php --candidates | ITEM_ID [--summary] [--threshold=10]\n");
    exit(2);
}

/** Recipe lines of the given owners with each ingredient's conversion and average cost, grouped by owner. */
$linesOf = function (array $ownerIds) use ($run, $in): array {
    $out = [];
    foreach (array_chunk($ownerIds, 200) as $chunk) {
        foreach ($run('SELECT r.recipe_item_id AS owner, r.idx, r.item_id, r.quantity, i.code, i.name, i.uom, i.recipeUom,
                i.inventoryToRecipeConversion AS c, i.averageCost AS a
            FROM tbl_recipes r LEFT JOIN tbl_items i ON i.id = r.item_id
            WHERE r.recipe_item_id IN (' . $in($chunk) . ') ORDER BY r.recipe_item_id, r.idx', $chunk) as $l) {
            $out[(int) $l->owner][] = $l;
        }
    }

    return $out;
};
/** Ingredient ids that own a recipe themselves (so the parent is not single level). */
$producedOf = function (array $ids) use ($run, $in): array {
    $out = [];
    foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
        foreach ($run('SELECT DISTINCT recipe_item_id AS id FROM tbl_recipes WHERE recipe_item_id IN (' . $in($chunk) . ')', $chunk) as $r) {
            $out[(int) $r->id] = true;
        }
    }

    return $out;
};
$batchOf = function (array $lines): array {
    $batch = 0.0;
    $complete = $lines !== [];
    foreach ($lines as $l) {
        $cost = ((float) $l->c > 0 && (float) $l->a > 0 && (float) $l->quantity > 0) ? (float) $l->quantity / (float) $l->c * (float) $l->a : null;
        $complete = $complete && $cost !== null;
        $batch += $cost ?? 0.0;
    }

    return [$batch, $complete];
};

try {
    if ($candidates) {
        // Produced items where the readings of `production` disagree (production and conversion both <> 1).
        $items = $run('SELECT DISTINCT i.id, i.code, i.name, i.production, i.uom, i.recipeUom, i.inventoryToRecipeConversion AS c
            FROM tbl_items i JOIN tbl_recipes r ON r.recipe_item_id = i.id
            WHERE i.stocked = 1 AND i.averageCost > 0 AND i.production > 0 AND i.production <> 1
              AND i.inventoryToRecipeConversion > 0 AND i.inventoryToRecipeConversion <> 1
            ORDER BY i.id LIMIT 200');
        $ids = array_map(fn ($i) => (int) $i->id, $items);
        $lines = $ids ? $linesOf($ids) : [];
        $produced = $producedOf(array_merge([], ...array_map(fn ($ls) => array_map(fn ($l) => (int) $l->item_id, $ls), array_values($lines))));
        $last = [];
        foreach (array_chunk($ids, 200) as $chunk) {
            foreach ($run('SELECT pl.item_id, MAX(p.date) AS last_date FROM tbl_production_lines pl
                JOIN tbl_productions p ON p.id = pl.production_id
                WHERE pl.parent_id IS NULL AND pl.item_id IN (' . $in($chunk) . ') GROUP BY pl.item_id', $chunk) as $r) {
                $last[(int) $r->item_id] = (string) $r->last_date;
            }
        }
        $rows = [];
        foreach ($items as $i) {
            $ls = $lines[(int) $i->id] ?? [];
            [, $complete] = $batchOf($ls);
            $single = !array_filter($ls, fn ($l) => isset($produced[(int) $l->item_id]));
            $rows[] = [$complete && $single && isset($last[(int) $i->id]), $complete, $last[(int) $i->id] ?? '', $i, $single];
        }
        usort($rows, fn ($a, $b) => [$b[0], $b[1], $b[2]] <=> [$a[0], $a[1], $a[2]]);
        echo "Suitable first: complete batch cost, single level, recent production. PRIVATE output.\n";
        foreach (array_slice($rows, 0, 15) as [$ok, $complete, $date, $i, $single]) {
            printf("%-8s %-12s %-34s %s complete=%s single=%s last production=%s production=%s %s->%s x%s\n",
                $i->id, mb_substr((string) $i->code, 0, 12), mb_substr((string) $i->name, 0, 34), $ok ? 'SUITABLE ' : '         ',
                $complete ? 'yes' : 'no', $single ? 'yes' : 'no', $date ?: 'none', $i->production, $i->uom, $i->recipeUom, $i->c);
        }
        exit(0);
    }

    $item = $run('SELECT id, code, name, uom, recipeUom, inventoryToRecipeConversion AS c, production, averageCost AS a
        FROM tbl_items WHERE id = ?', [$itemId])[0] ?? null;
    if (!$item) {
        fwrite(STDERR, "Item not found.\n");
        exit(1);
    }
    $ls = $linesOf([$itemId])[$itemId] ?? [];
    [$batch, $complete] = $batchOf($ls);
    $produced = $producedOf(array_map(fn ($l) => (int) $l->item_id, $ls));
    $single = !array_filter($ls, fn ($l) => isset($produced[(int) $l->item_id]));

    $prod = $run('SELECT p.id, p.date, pl.id AS line_id, pl.quantity, pl.unitCost
        FROM tbl_production_lines pl JOIN tbl_productions p ON p.id = pl.production_id
        WHERE pl.item_id = ? AND pl.parent_id IS NULL ORDER BY p.date DESC LIMIT 3', [$itemId]);
    $ing = $prod ? $run('SELECT item_id, quantity, unitCost FROM tbl_production_lines WHERE parent_id = ?', [$prod[0]->line_id]) : [];
    // Ingredient conversions, to value the record as ProductionService.save does (quantity in recipe units).
    $ingConv = [];
    foreach (array_chunk(array_values(array_unique(array_map(fn ($l) => (int) $l->item_id, $ing))), 200) as $chunk) {
        foreach ($run('SELECT id, inventoryToRecipeConversion AS c FROM tbl_items WHERE id IN (' . $in($chunk) . ')', $chunk) as $r) {
            $ingConv[(int) $r->id] = (float) $r->c;
        }
    }
    $recordLines = array_map(fn ($l) => ['item_id' => (int) $l->item_id, 'qty' => (float) $l->quantity,
        'unit_cost' => (float) $l->unitCost, 'conversion' => $ingConv[(int) $l->item_id] ?? 0.0], $ing);
    $output = $prod ? (float) $prod[0]->quantity : 0.0;               // recipe units of the product
    $recordCost = array_sum(array_column(rs_q09_aggregate_record($recordLines), 'cost'));
    $record = null;
    if ($prod && $output > 0) {
        $record = [
            'age_days' => (int) floor((time() - strtotime((string) $prod[0]->date)) / 86400),
            'unit_cost' => (float) $prod[0]->unitCost,
            'recomputed_unit_cost' => $recordLines !== [] ? $recordCost / $output : null,
        ] + rs_q09_sign_counts($recordLines);
    }
    $lineGaps = rs_q09_breakdown([
        'recipe' => array_map(fn ($l) => ['idx' => (int) $l->idx, 'item_id' => (int) $l->item_id, 'qty' => (float) $l->quantity,
            'conversion' => (float) $l->c, 'average' => (float) $l->a], $ls),
        'record' => $recordLines,
        'production' => (float) $item->production,
        'conversion' => (float) $item->c,
        'h1' => rs_q09_hypotheses($batch, (float) $item->production, (float) $item->c)['H1'],
        'output' => $output,
        'stored_unit_cost' => $prod ? (float) $prod[0]->unitCost : 0.0,
        'average_cost' => (float) $item->a,
    ]);

    if ($summary) {
        echo implode(PHP_EOL, rs_q09_summary([
            'item_id' => $itemId, 'complete' => $complete, 'single_level' => $single, 'lines' => count($ls), 'batch' => $batch,
            'production' => (float) $item->production, 'conversion' => (float) $item->c, 'average_cost' => (float) $item->a,
            'record' => $record, 'line_gaps' => $lineGaps,
        ], $threshold)), PHP_EOL;
        exit(0);
    }

    // Full worksheet input: PRIVATE (names, quantities, costs).
    echo "Q09 item reference (for the sanitized record): " . rs_q09_reference($itemId) . "\n";
    echo "W2 ITEM {$item->id} {$item->code} {$item->name}\n";
    echo "   uom={$item->uom} recipeUom={$item->recipeUom} conversion={$item->c} production={$item->production} averageCost=" . $n($item->a) . "\n\n";
    echo "W3 RECIPE LINES (recipe qty in the ingredient's recipe UOM)\n";
    foreach ($ls as $l) {
        $inv = (float) $l->c > 0 ? (float) $l->quantity / (float) $l->c : null;
        $cost = ($inv !== null && (float) $l->a > 0) ? $inv * (float) $l->a : null;
        printf("   %-3s item %-8s %-10s %-30s qty=%s %s / %s = %s %s x avg %s = %s%s\n", $l->idx, $l->item_id, $l->code, mb_substr((string) $l->name, 0, 30),
            $n($l->quantity), $l->recipeUom, $l->c, $n($inv, 6), $l->uom, $n($l->a), $n($cost), isset($produced[(int) $l->item_id]) ? '  (has its own recipe)' : '');
    }
    echo '   Batch cost B = ' . $n($batch) . ($complete ? '' : '  (INCOMPLETE: a line has no conversion or average cost)') . "\n\n";
    echo "HYPOTHESES (cost per inventory unit; compare with averageCost " . $n($item->a) . ")\n";
    foreach (rs_q09_hypotheses($batch, (float) $item->production, (float) $item->c) as $k => $v) {
        $d = rs_q09_deviation($v, (float) $item->a);
        printf("   %s = %s  (averageCost %s)\n", $k, $n($v), $d === null ? 'n/a' : sprintf('%+.1f%%', $d));
    }
    echo "\nW4 LATEST PRODUCTION RECORDS (product lines; output qty in recipe units, unitCost per recipe unit)\n";
    foreach ($prod as $r) {
        echo "   production {$r->id} on {$r->date}: output qty={$r->quantity} unitCost=" . $n($r->unitCost) . "\n";
    }
    if ($prod) {
        echo "W5 INGREDIENT LINES of production {$prod[0]->id} (qty in recipe units, negative = consumed; unitCost per inventory unit)\n";
        foreach ($recordLines as $l) {
            echo "   item {$l['item_id']}: qty={$l['qty']} unitCost=" . $n($l['unit_cost']) . " conversion={$l['conversion']}"
                . ' value=' . $n(-$l['qty'] * $l['unit_cost'] / ($l['conversion'] > 0 ? $l['conversion'] : 1.0)) . "\n";
        }
        if ($record) {
            echo '   K = sum of values = ' . $n($recordCost) . '   K / output = ' . $n($record['recomputed_unit_cost'])
                . '   product unitCost (stored) = ' . $n($record['unit_cost']) . '   x conversion = ' . $n($record['unit_cost'] * (float) $item->c) . "\n";
        }
    }
    echo "\n" . implode("\n", $lineGaps) . "\n\n";
    echo implode("\n", rs_q09_hand_inputs(
        ['production' => $item->production, 'conversion' => $item->c, 'average' => $item->a],
        array_map(fn ($l) => ['idx' => (int) $l->idx, 'item_id' => (int) $l->item_id, 'qty' => $l->quantity,
            'conversion' => $l->c, 'average' => $l->a], $ls),
        $prod ? ['qty' => $prod[0]->quantity, 'unit_cost' => $prod[0]->unitCost] : null,
        $recordLines,
    )) . "\n";
    echo "\nNext: operator-procedure.md section 11: the independent check, the hand checks and the Item Engineering export.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR ' . rs_q09_error($e) . PHP_EOL);
    exit(1);
}
