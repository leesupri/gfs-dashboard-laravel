<?php

/*
 * Recipe Studio — Q-10 (schema) and Q-12 (grants) read-only verification.
 * See docs/recipe-studio/production-verification.md for how and when to run it.
 *
 * - Runs only SELECT and SHOW statements, through the application's own `reports_mysql`
 *   connection (the same account and host the portal uses). Any other statement is refused.
 * - Prints schema metadata, the tbl_setting price/tax configuration and three conversion
 *   factors. It prints no item names, prices, sales or staff data.
 * - Password hashes in SHOW GRANTS output are redacted and every account is shown as <account>.
 *   Error messages lose Laravel's connection details, accounts and IP addresses.
 * - Each check ends in PASS, FAIL, REVIEW (a person must judge) or INFO (recorded only).
 *   Exit code: 0 = no FAIL, 1 = at least one FAIL, 2 = wrong arguments.
 *
 * Operator procedure: docs/recipe-studio/operator-procedure.md
 * Usage inside the app container:  php quinos-readonly-check.php [--section=q10|q12|all]
 * Optional expectations (compared, never printed): RS_EXPECT_DB_HOST, RS_EXPECT_APP_HOST
 * Local test (development PC):     GFS_BASE=/path/to/project php quinos-readonly-check.php
 */

/* ── Pure helpers (no database). Tests load them with RS_VERIFY_LIBRARY_ONLY defined. ── */

/** Replace password hashes in SHOW GRANTS output. */
function rs_verify_redact(string $line): string
{
    return preg_replace(['/(PASSWORD\s+)\'[^\']*\'/i', '/\*[0-9A-F]{40}/i'], ["\$1'<redacted>'", '<redacted>'], $line);
}

/** Replace the whole account ('user'@'host' in MySQL 5.0, `user`@`host` in MariaDB / MySQL 8) with <account>. */
function rs_verify_mask(string $line): string
{
    return preg_replace('/([`\'])[^`\']*\1@([`\'])[^`\']*\2/', '<account>', $line);
}

/** A database error without the host, port, database or SQL that Laravel adds to its message. */
function rs_verify_error(Throwable $e): string
{
    $root = $e;
    while ($root->getPrevious() !== null) {
        $root = $root->getPrevious();
    }
    // Laravel appends "(Connection: …, Host: …, SQL: …)"; MySQL's own text can name the account
    // ("Access denied for user 'x'@'host'") or the server address. Remove all three.
    $message = preg_replace('/\s*\(Connection:.*$/s', '', $root->getMessage());
    $message = rs_verify_mask((string) $message);
    $message = preg_replace('/\b\d{1,3}(\.\d{1,3}){3}(:\d+)?\b/', '<host>', $message);

    return get_class($root) . ': ' . mb_substr((string) $message, 0, 200);
}

/**
 * Classify SHOW GRANTS lines. PASS: only USAGE / SELECT / SHOW VIEW (column lists allowed).
 * FAIL: any other privilege or WITH GRANT OPTION. REVIEW: unparsable line, or SELECT on *.*.
 *
 * @return array{0: string, 1: list<string>} status and redacted, masked lines
 */
function rs_verify_grants(array $lines): array
{
    $allowed = ['USAGE', 'SELECT', 'SHOW VIEW'];
    $status = 'PASS';
    $shown = [];
    foreach ($lines as $line) {
        $line = (string) $line;
        $shown[] = rs_verify_mask(rs_verify_redact($line));
        if (!preg_match('/^GRANT\s+(.+?)\s+ON\s+(\S+)\s+TO\s/i', $line, $m)) {
            $status = $status === 'FAIL' ? 'FAIL' : 'REVIEW';
            continue;
        }
        // Drop column lists such as SELECT (id, name) before splitting on commas.
        $privileges = array_map(fn ($p) => strtoupper(trim($p)), explode(',', preg_replace('/\s*\([^)]*\)/', '', $m[1])));
        $scope = str_replace('`', '', $m[2]);
        if (stripos($line, 'WITH GRANT OPTION') !== false || array_diff($privileges, $allowed)) {
            $status = 'FAIL';
            continue;
        }
        if ($scope === '*.*' && $privileges !== ['USAGE'] && $status === 'PASS') {
            $status = 'REVIEW'; // read access to every database: read-only, but broader than needed
        }
    }

    return [$status, $shown];
}

if (defined('RS_VERIFY_LIBRARY_ONLY')) {
    return;
}

$base = getenv('GFS_BASE') ?: '/var/www/html';
require $base . '/vendor/autoload.php';
$app = require $base . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$db = Illuminate\Support\Facades\DB::connection('reports_mysql');

$run = function (string $sql) use ($db): array {
    if (!preg_match('/^\s*(SELECT|SHOW)\s/i', $sql)) {
        throw new RuntimeException('Refused: only SELECT and SHOW statements are allowed.');
    }

    return $db->select($sql);
};

// Identifiers come only from the fixed lists below; they are checked, never taken from input.
$ident = function (string $name): string {
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
        throw new RuntimeException("Refused identifier: {$name}");
    }

    return $name;
};

$section = 'all';
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (!preg_match('/^--section=(q10|q12|all)$/', $arg, $m)) {
        fwrite(STDERR, "Usage: php quinos-readonly-check.php [--section=q10|q12|all]\n");
        exit(2);
    }
    $section = $m[1];
}

$results = [];
$report = function (string $id, string $status, string $text) use (&$results): void {
    $results[] = [$id, $status];
    printf("%-6s %-7s %s\n", $id, $status, $text);
};

// Expected columns (types as reported by SHOW COLUMNS on the local copy, 2026-12-10).
$expected = [
    'tbl_items' => [
        'id' => 'bigint(20)', 'code' => 'varchar(255)', 'name' => 'varchar(255)', 'category_id' => 'bigint(20)',
        'active' => 'bit(1)', 'sales' => 'tinyint(1)', 'purchased' => 'tinyint(1)', 'stocked' => 'bit(1)',
        'uom' => 'varchar(255)', 'recipeUom' => 'varchar(255)', 'purchaseUom' => 'varchar(255)',
        'inventoryToRecipeConversion' => 'float', 'purchaseToInventoryConversion' => 'float',
        'purchasePrice' => 'float', 'averageCost' => 'float', 'price1' => 'double', 'price2' => 'double',
        'production' => 'float', 'inclusive' => 'bit(1)', 'tax1' => 'tinyint(1)', 'tax2' => 'bit(1)', 'tax3' => 'bit(1)',
        'serviceCharge' => 'tinyint(1)', 'modifier' => 'bit(1)', 'combo' => 'bit(1)',
        'modifier1_id' => 'bigint(20)', 'modifier2_id' => 'bigint(20)', 'modifier3_id' => 'bigint(20)', 'modifier4_id' => 'bigint(20)',
        'page_id' => 'bigint(20)', 'partner_id' => 'bigint(20)', 'updated' => 'datetime',
    ],
    'tbl_recipes' => ['id' => 'bigint(20)', 'quantity' => 'float', 'item_id' => 'bigint(20)', 'recipe_item_id' => 'bigint(20)', 'idx' => 'int(11)'],
    'tbl_categories' => ['id' => 'bigint(20)', 'code' => 'varchar(255)', 'name' => 'varchar(255)', 'department_id' => 'bigint(20)'],
    'tbl_departments' => ['id' => 'bigint(20)', 'code' => 'varchar(255)', 'name' => 'varchar(255)'],
    'tbl_pages' => ['id' => 'bigint(20)', 'name' => 'varchar(255)', 'forcedModifier' => 'bit(1)', 'active' => 'bit(1)'],
    'tbl_purchase_invoice_lines' => ['id' => 'bigint(20)', 'item_id' => 'bigint(20)', 'purchase_invoice_id' => 'bigint(20)',
        'quantity' => 'float', 'unitPrice' => 'float', 'purchaseUom' => 'varchar(255)', 'purchaseConversion' => 'float'],
    'tbl_purchase_invoices' => ['id' => 'bigint(20)', 'date' => 'datetime', 'partner_id' => 'bigint(20)'],
    'tbl_partners' => ['id' => 'bigint(20)', 'code' => 'varchar(255)', 'name' => 'varchar(255)', 'supplier' => 'bit(1)'],
    'tbl_productions' => ['id' => 'bigint(20)', 'date' => 'datetime', 'warehouse_id' => 'bigint(20)'],
    'tbl_production_lines' => ['id' => 'bigint(20)', 'item_id' => 'bigint(20)', 'production_id' => 'bigint(20)',
        'parent_id' => 'bigint(20)', 'quantity' => 'float', 'unitCost' => 'float'],
    'tbl_setting' => ['dineInPriceLevel' => 'bigint(20)', 'dineInServiceChargeRate' => 'float', 'tax1Rate' => 'float',
        'tax2Rate' => 'float', 'tax3Rate' => 'float', 'compoundTax' => 'bit(1)', 'taxOnServiceCharge' => 'bit(1)',
        'rounding' => 'float', 'decimalCurrency' => 'bit(1)'],
];

// Indexes the Phase 1–2 queries rely on: table => leading column.
$indexes = [
    ['tbl_recipes', 'recipe_item_id'], ['tbl_recipes', 'item_id'],
    ['tbl_purchase_invoice_lines', 'item_id'], ['tbl_purchase_invoice_lines', 'purchase_invoice_id'],
    ['tbl_purchase_invoices', 'date'], ['tbl_production_lines', 'parent_id'], ['tbl_production_lines', 'item_id'],
];

echo "Recipe Studio read-only verification ({$section}) — ", date('Y-m-d H:i:s T'), PHP_EOL, str_repeat('-', 72), PHP_EOL;

try {

// ── C-00: which Laravel configuration is in use (values compared, secrets never printed) ──
$cfg = config('database.connections.reports_mysql');
$emulate = $cfg['options'][PDO::ATTR_EMULATE_PREPARES] ?? null;
$expectDbHost = getenv('RS_EXPECT_DB_HOST') ?: null;
$expectAppHost = getenv('RS_EXPECT_APP_HOST') ?: null;
$dbHostMatch = $expectDbHost === null ? 'not checked' : ((string) $cfg['host'] === $expectDbHost ? 'yes' : 'no');
$appHostMatch = $expectAppHost === null ? 'not checked' : (parse_url((string) config('app.url'), PHP_URL_HOST) === $expectAppHost ? 'yes' : 'no');
$configOk = app()->environment('production') && app()->configurationIsCached() && $cfg['database'] === 'db_gundaling'
    && strtolower((string) $cfg['charset']) === 'latin1' && $emulate === true && $cfg['strict'] === false
    && $dbHostMatch !== 'no' && $appHostMatch !== 'no';
$report('C-00', $configOk ? 'PASS' : 'REVIEW', sprintf(
    'environment %s, config cached %s, database %s, charset %s, collation %s, strict %s, emulate prepares %s, DB host matches expected: %s, APP_URL host matches expected: %s',
    app()->environment(), app()->configurationIsCached() ? 'yes' : 'no', $cfg['database'], $cfg['charset'],
    $cfg['collation'] ?: 'server default', var_export($cfg['strict'], true), var_export($emulate, true), $dbHostMatch, $appHostMatch));

if ($section !== 'q12') {
// ── Q-10 ───────────────────────────────────────────────────────────────────────
$version = (string) $run('SELECT VERSION() AS v')[0]->v;
$report('C-01', str_starts_with($version, '5.0.') ? 'PASS' : 'REVIEW', "server version {$version} (production expected 5.0.21)");

$vars = [];
foreach ($run("SHOW VARIABLES LIKE 'character_set_%'") as $r) { $vars[$r->Variable_name] = $r->Value; }
foreach ($run("SHOW VARIABLES LIKE 'collation_%'") as $r) { $vars[$r->Variable_name] = $r->Value; }
$charset = $vars['character_set_database'] ?? '?';
$report('C-02', $charset === 'latin1' ? 'PASS' : 'REVIEW', sprintf('database charset %s, collation %s, connection %s (expected latin1 / latin1_swedish_ci)',
    $charset, $vars['collation_database'] ?? '?', $vars['character_set_connection'] ?? '?'));

$missingTables = $missingCols = $typeDiffs = [];
foreach ($expected as $table => $cols) {
    if (!$run("SHOW TABLES LIKE '" . $ident($table) . "'")) { $missingTables[] = $table; continue; }
    $have = [];
    foreach ($run('SHOW COLUMNS FROM `' . $ident($table) . '`') as $c) { $have[$c->Field] = strtolower((string) $c->Type); }
    foreach ($cols as $col => $type) {
        if (!isset($have[$col])) { $missingCols[] = "{$table}.{$col}"; }
        elseif ($have[$col] !== strtolower($type)) { $typeDiffs[] = "{$table}.{$col} is {$have[$col]} (local {$type})"; }
    }
}
$report('C-03', $missingTables ? 'FAIL' : 'PASS', $missingTables ? 'missing tables: ' . implode(', ', $missingTables) : count($expected) . ' expected tables present');
$report('C-04', $missingCols ? 'FAIL' : 'PASS', $missingCols ? 'missing columns: ' . implode(', ', $missingCols) : 'all expected columns present');
$report('C-05', $typeDiffs ? 'REVIEW' : 'PASS', $typeDiffs ? 'type differences: ' . implode('; ', $typeDiffs) : 'all column types match the local copy');

$noIndex = [];
foreach ($indexes as [$table, $col]) {
    if (in_array($table, $missingTables, true)) { continue; }
    $lead = [];
    foreach ($run('SHOW INDEX FROM `' . $ident($table) . '`') as $i) { if ((int) $i->Seq_in_index === 1) { $lead[] = $i->Column_name; } }
    if (!in_array($col, $lead, true)) { $noIndex[] = "{$table}({$col})"; }
}
$report('C-06', $noIndex ? 'FAIL' : 'PASS', $noIndex ? 'no index leading on: ' . implode(', ', $noIndex) . ' (performance risk)' : 'required indexes present');

$settings = $run('SELECT COUNT(*) AS n FROM tbl_setting')[0]->n ?? 0;
if ((int) $settings === 1) {
    $s = $run('SELECT dineInPriceLevel, takeAwayPriceLevel, deliveryPriceLevel, tabPriceLevel, dineInServiceChargeRate,
        tax1Rate, tax2Rate, tax3Rate, compoundTax+0 AS compoundTax, taxOnServiceCharge+0 AS taxOnServiceCharge,
        rounding, decimalCurrency+0 AS decimalCurrency FROM tbl_setting')[0];
    $report('C-07', 'INFO', 'tbl_setting: ' . implode(', ', array_map(fn ($k, $v) => "{$k}={$v}", array_keys((array) $s), (array) $s)));
} else {
    $report('C-07', 'REVIEW', "tbl_setting has {$settings} rows (expected 1)");
}

$floats = $run('SELECT inventoryToRecipeConversion AS f, CAST(inventoryToRecipeConversion AS DECIMAL(30,10)) AS d
    FROM tbl_items WHERE inventoryToRecipeConversion NOT IN (0, 1) ORDER BY id LIMIT 3');
$castOk = $floats !== [];
foreach ($floats as $f) { $castOk = $castOk && is_numeric($f->d) && abs((float) $f->d - (float) $f->f) < 1e-6 * max(1, abs((float) $f->f)); }
$report('C-08', $castOk ? 'PASS' : 'FAIL', 'CAST(float AS DECIMAL(30,10)) ' . ($castOk ? 'works' : 'did not return matching values')
    . ($floats ? '; float column arrives in PHP as ' . gettype($floats[0]->f) . ' (' . var_export($floats[0]->f, true) . ' / ' . $floats[0]->d . ')' : ''));

foreach (['tbl_items', 'tbl_recipes', 'tbl_purchase_invoice_lines'] as $t) {
    $st = $run("SHOW TABLE STATUS LIKE '" . $ident($t) . "'")[0] ?? null;
    $report('C-09', 'INFO', "{$t}: engine " . ($st->Engine ?? '?') . ', collation ' . ($st->Collation ?? '?') . ', rows ~' . ($st->Rows ?? '?'));
}

}

if ($section !== 'q10') {
// ── Q-12 ───────────────────────────────────────────────────────────────────────
$account = (string) ($run('SELECT CURRENT_USER() AS u')[0]->u ?? '');
$accountUser = strstr($account, '@', true);
$report('G-01', 'INFO', 'account in use: <account> (host part ' . (str_contains($account, '@%') ? 'is a wildcard' : 'is specific')
    . '); matches the configured reporting user: ' . ($accountUser !== false && $accountUser === (string) $cfg['username'] ? 'yes' : 'no'));

try {
    $grantRows = $run('SHOW GRANTS FOR CURRENT_USER()');
} catch (Throwable $e) {
    $grantRows = $run('SHOW GRANTS');   // older servers: the same grants, for the current session account
}
[$grantStatus, $grantLines] = rs_verify_grants(array_map(fn ($row) => (string) array_values((array) $row)[0], $grantRows));
$report('G-02', $grantStatus, $grantStatus === 'PASS' ? 'only USAGE / SELECT / SHOW VIEW privileges' : 'privileges need attention (see lines below)');
foreach ($grantLines as $g) { echo '         ', $g, PHP_EOL; }
}

} catch (Throwable $e) {
    $report('ERROR', 'FAIL', rs_verify_error($e));
}

echo str_repeat('-', 72), PHP_EOL;
$fails = count(array_filter($results, fn ($r) => $r[1] === 'FAIL'));
$reviews = count(array_filter($results, fn ($r) => $r[1] === 'REVIEW'));
echo "Summary: {$fails} FAIL, {$reviews} REVIEW. Check the output for anything sensitive before sharing it.", PHP_EOL;
exit($fails > 0 ? 1 : 0);
