<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The production verification scripts (docs/recipe-studio/verify/) are run by an operator against
 * production Quinos. They must only read, must never leak a password hash or the account name, and
 * must classify grants correctly. No database is used here: the pure helpers are loaded with
 * RS_VERIFY_LIBRARY_ONLY, which returns before Laravel is booted.
 */
class RecipeStudioVerificationScriptsTest extends TestCase
{
    private const DIR = __DIR__ . '/../../docs/recipe-studio/verify/';

    private const SCHEMA_SCRIPT = self::DIR . 'quinos-readonly-check.php';

    private const Q09_SCRIPT = self::DIR . 'q09-hand-costing.php';

    public static function setUpBeforeClass(): void
    {
        if (!defined('RS_VERIFY_LIBRARY_ONLY')) {
            define('RS_VERIFY_LIBRARY_ONLY', true);
        }
        require_once self::SCHEMA_SCRIPT;
        require_once self::Q09_SCRIPT;
    }

    /** @return array<string, array{0: list<string>, 1: string}> */
    public static function grantCases(): array
    {
        $hash = "'*0123456789ABCDEF0123456789ABCDEF01234567'";

        return [
            'usage and select on the database' => [["GRANT USAGE ON *.* TO 'report'@'%' IDENTIFIED BY PASSWORD {$hash}", "GRANT SELECT ON `db_gundaling`.* TO 'report'@'%'"], 'PASS'],
            'select and show view' => [["GRANT SELECT, SHOW VIEW ON `db_gundaling`.* TO 'report'@'%'"], 'PASS'],
            'column-level select' => [["GRANT SELECT (id, name) ON `db_gundaling`.`tbl_items` TO 'report'@'%'"], 'PASS'],
            'mariadb backtick quoting' => [['GRANT SELECT ON `db_gundaling`.* TO `report`@`localhost`'], 'PASS'],
            'insert' => [["GRANT SELECT, INSERT ON `db_gundaling`.* TO 'report'@'%'"], 'FAIL'],
            'update on one table' => [["GRANT UPDATE ON `db_gundaling`.`tbl_items` TO 'report'@'%'"], 'FAIL'],
            'all privileges' => [["GRANT ALL PRIVILEGES ON *.* TO 'report'@'%' WITH GRANT OPTION"], 'FAIL'],
            'temporary tables' => [["GRANT SELECT, CREATE TEMPORARY TABLES ON `db_gundaling`.* TO 'report'@'%'"], 'FAIL'],
            'grant option alone' => [["GRANT SELECT ON `db_gundaling`.* TO 'report'@'%' WITH GRANT OPTION"], 'FAIL'],
            'select on every database' => [["GRANT SELECT ON *.* TO 'report'@'%'"], 'REVIEW'],
            'unparsable line' => [['something unexpected'], 'REVIEW'],
            'fail is never downgraded' => [["GRANT DELETE ON `db_gundaling`.* TO 'report'@'%'", 'something unexpected', "GRANT SELECT ON *.* TO 'report'@'%'"], 'FAIL'],
        ];
    }

    #[DataProvider('grantCases')]
    public function test_grants_are_classified(array $lines, string $expected): void
    {
        [$status] = rs_verify_grants($lines);

        $this->assertSame($expected, $status);
    }

    public function test_password_hashes_and_account_names_never_appear(): void
    {
        $hash = '*0123456789ABCDEF0123456789ABCDEF01234567';
        [, $shown] = rs_verify_grants([
            "GRANT USAGE ON *.* TO 'reportuser'@'10.0.0.5' IDENTIFIED BY PASSWORD '{$hash}'",
            'GRANT SELECT ON `db_gundaling`.* TO `reportuser`@`localhost`',
        ]);
        $text = implode("\n", $shown);

        $this->assertStringNotContainsString($hash, $text);
        $this->assertDoesNotMatchRegularExpression('/\*[0-9A-F]{40}/i', $text);
        // The whole account is replaced: no fragment of the user name and no host.
        $this->assertStringNotContainsString('reportuser', $text);
        $this->assertStringNotContainsString("'re", $text);
        $this->assertStringNotContainsString('10.0.0.5', $text);
        $this->assertStringNotContainsString('localhost', $text);
        $this->assertSame(2, substr_count($text, 'TO <account>'));
        $this->assertStringContainsString("PASSWORD '<redacted>'", $text);
    }

    /** @return array<string, array{0: Throwable}> */
    public static function databaseErrors(): array
    {
        $pdo = new \PDOException("SQLSTATE[HY000] [1045] Access denied for user 'reportuser'@'10.0.0.5' (using password: YES)");
        $laravel = new \RuntimeException(
            "SQLSTATE[HY000] [2002] Connection refused (Connection: reports_mysql, Host: 192.168.2.78, Port: 3306, Database: db_gundaling, SQL: select 1)",
            0,
            new \PDOException('SQLSTATE[HY000] [2002] Connection refused to 192.168.2.78:3306 (Connection: reports_mysql, Host: 192.168.2.78)'),
        );

        return ['access denied names the account' => [$pdo], 'laravel wrapper adds connection details' => [$laravel]];
    }

    #[DataProvider('databaseErrors')]
    public function test_database_errors_are_sanitized(\Throwable $e): void
    {
        foreach (['rs_verify_error', 'rs_q09_error'] as $sanitize) {
            $text = $sanitize($e);

            $this->assertStringStartsWith('PDOException: SQLSTATE[HY000]', $text, $sanitize);
            foreach (['reportuser', '10.0.0.5', '192.168.2.78', 'Connection:', 'Host:', 'db_gundaling', 'SQL:'] as $secret) {
                $this->assertStringNotContainsString($secret, $text, "{$sanitize} leaks {$secret}");
            }
        }
    }

    public function test_q09_hypotheses_read_production_three_ways(): void
    {
        // Batch 120 for a run whose production is 4 inventory units; 1 inventory unit = 1000 recipe units.
        $h = rs_q09_hypotheses(120.0, 4.0, 1000.0);

        $this->assertEqualsWithDelta(30.0, $h['H1'], 1e-9);
        $this->assertEqualsWithDelta(30000.0, $h['H2'], 1e-9);
        $this->assertSame(120.0, $h['H3']);
        $this->assertNull(rs_q09_hypotheses(120.0, 0.0, 1000.0)['H1']);
        $this->assertEqualsWithDelta(10.0, rs_q09_deviation(30.0, 33.0), 1e-9);
        $this->assertNull(rs_q09_deviation(null, 33.0));
        $this->assertNull(rs_q09_deviation(30.0, 0.0));
    }

    public function test_q09_summary_is_sanitized_and_never_claims_proof(): void
    {
        $measure = [
            'item_id' => 4711, 'complete' => true, 'single_level' => true, 'lines' => 5, 'batch' => 123456.78,
            'production' => 4.0, 'conversion' => 1000.0, 'average_cost' => 31975.0,
            'record' => ['age_days' => 12, 'negative' => 3, 'zero' => 0, 'positive' => 1, 'recomputed_unit_cost' => 31.975, 'unit_cost' => 31.975],
        ];
        $text = implode("\n", rs_q09_summary($measure, 10.0));

        // No id, quantity or money appears; only the one-way reference.
        foreach (['4711', '123456', '123,456', '31975', '31,975', '31.975', '1000'] as $private) {
            $this->assertStringNotContainsString($private, $text, "summary leaks {$private}");
        }
        $this->assertStringContainsString('Q09 item reference: ' . rs_q09_reference(4711), $text);
        $this->assertDoesNotMatchRegularExpression('/\b4711\b/', rs_q09_reference(4711));

        // H1 = 30864.20 vs 31975 → +3.6 %: within 10 %, and the closest reading; still not proof.
        $this->assertStringContainsString('H1 batch / production (inventory units per run) vs averageCost: +3.6% (within threshold)', $text);
        $this->assertStringContainsString('Closest hypothesis: H1', $text);
        $this->assertStringContainsString('Investigation threshold: 10%', $text);
        $this->assertStringContainsString('ingredient lines: 3 consumption (negative), 0 zero, 1 positive (CHECK', $text);
        $this->assertStringContainsString('Product unitCost recomputed with the Quinos formula vs stored: +0.0%', $text);
        $this->assertStringContainsString('averageCost vs product unitCost x conversion: +0.0% (0 means averageCost was set by this production)', $text);
        $this->assertStringContainsString('It is NOT proof of the costing semantics', $text);

        // A tighter threshold turns the same difference into an investigation.
        $strict = implode("\n", rs_q09_summary($measure, 2.5));
        $this->assertStringContainsString('+3.6% (ABOVE threshold: investigate)', $strict);
        $this->assertStringContainsString('Investigation threshold: 2.5%', $strict);

        $none = implode("\n", rs_q09_summary(['record' => null, 'production' => 0.0] + $measure, 10.0));
        $this->assertStringContainsString('Production record: none found', $none);
        $this->assertStringContainsString('vs averageCost: n/a', $none);
    }

    public function test_scripts_only_read(): void
    {
        $scripts = [
            self::SCHEMA_SCRIPT => ['SELECT|SHOW', "preg_match('/^\\s*(SELECT|SHOW)\\s/i', \$sql)"],
            self::Q09_SCRIPT => ['SELECT', "preg_match('/^\\s*SELECT\\s/i', \$sql)"],
        ];
        foreach ($scripts as $file => [$allowed, $guard]) {
            $code = file_get_contents($file);

            // The database handle is only ever used through select().
            preg_match_all('/\$db->(\w+)\(/', $code, $calls);
            $this->assertSame(['select'], array_values(array_unique($calls[1])), basename($file));

            foreach (['DB::statement', 'unprepared(', '->insert(', '->update(', '->delete(', 'Schema::', 'DB::table('] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $code, basename($file) . " uses {$forbidden}");
            }

            // Every statement passed to $run starts with an allowed verb…
            preg_match_all('/\$run\(\s*[\'"]\s*(\w+)/', $code, $verbs);
            $this->assertNotEmpty($verbs[1], basename($file));
            foreach ($verbs[1] as $verb) {
                $this->assertMatchesRegularExpression('/^(' . $allowed . ')$/i', $verb, basename($file));
            }
            // …and $run refuses anything else at runtime.
            $this->assertStringContainsString($guard, $code, basename($file) . ' has no runtime SELECT guard');
        }
    }

    public function test_q09_breakdown_decomposes_the_difference_exactly(): void
    {
        // Product: 1 kg = 1000 g, production 4 kg per run. Recipe per run: A 2000 g at 100/kg (50 per kg of output),
        // B 3 pcs at 50 (37.5), C 8 pcs at 12.5 (25). H1 = 112.5 per kg. Record: output 4000 g, quantities in recipe
        // units (consumption negative), unitCost per inventory unit, valued −qty × unitCost ÷ conversion as Quinos does.
        $recipe = [
            ['idx' => 0, 'item_id' => 777, 'qty' => 2000.0, 'conversion' => 1000.0, 'average' => 100.0],
            ['idx' => 1, 'item_id' => 888, 'qty' => 3.0, 'conversion' => 1.0, 'average' => 50.0],
            ['idx' => 2, 'item_id' => 555, 'qty' => 8.0, 'conversion' => 1.0, 'average' => 12.5],
        ];
        // 20 % more of everything (yield), B 20 % dearer then, one extra item; averageCost moved later to 160.
        $record = [
            ['item_id' => 777, 'qty' => -2400.0, 'unit_cost' => 100.0, 'conversion' => 1000.0],
            ['item_id' => 888, 'qty' => -3.6, 'unit_cost' => 60.0, 'conversion' => 1.0],
            ['item_id' => 555, 'qty' => -9.6, 'unit_cost' => 12.5, 'conversion' => 1.0],
            ['item_id' => 999, 'qty' => -4.0, 'unit_cost' => 10.0, 'conversion' => 1.0],
        ];
        $in = ['recipe' => $recipe, 'record' => $record, 'production' => 4.0, 'conversion' => 1000.0, 'h1' => 112.5,
            'output' => 4000.0, 'stored_unit_cost' => 0.154, 'average_cost' => 160.0];
        $text = implode("\n", rs_q09_breakdown($in));

        $this->assertStringContainsString('position 0: quantity +20.0%; price +0.0%; gap +8.9 pts', $text);
        $this->assertStringContainsString('position 1: quantity +20.0%; price +20.0%; gap +14.7 pts', $text);
        $this->assertStringContainsString('record lines not in the recipe: 1; gap +8.9 pts', $text);
        $this->assertStringContainsString('production yield (common quantity factor +20.0% on every line): +20.0 pts', $text);
        $this->assertStringContainsString('ingredient quantities beyond that (hand edits, or recipe quantities changed since): +0.0 pts', $text);
        $this->assertStringContainsString('ingredient prices (then vs today): +8.0 pts', $text);
        $this->assertStringContainsString('recipe lines added or removed since the production: +8.9 pts', $text);
        $this->assertStringContainsString('conversion factors changed since, or the record edited after saving: +0.0 pts', $text);
        $this->assertStringContainsString('averageCost changed after this production: +5.3 pts', $text);
        $this->assertStringContainsString('total: +42.2 pts (= averageCost vs H1)', $text);   // (160 − 112.5) ÷ 112.5
        foreach (['777', '888', '999', '555', '2000', '2400', '4000', '112.5', '160', '154'] as $private) {
            $this->assertStringNotContainsString($private, $text, "breakdown leaks {$private}");
        }

        // The stored product cost differs from the revaluation: conversion factors changed or the record was edited.
        $shifted = implode("\n", rs_q09_breakdown(['stored_unit_cost' => 0.150] + $in));
        $this->assertStringContainsString('conversion factors changed since, or the record edited after saving: -3.6 pts', $shifted);
        $this->assertStringContainsString('averageCost changed after this production: +8.9 pts', $shifted);
        $this->assertStringContainsString('total: +42.2 pts', $shifted);

        // Missing and zero lines; fewer than three consumed lines: yield is not separable.
        $sparse = implode("\n", rs_q09_breakdown(['record' => [['item_id' => 888, 'qty' => 0.0, 'unit_cost' => 50.0, 'conversion' => 1.0]],
            'stored_unit_cost' => 0.0, 'average_cost' => 0.0] + $in));
        $this->assertStringContainsString('position 0: not in the production record; gap -44.4 pts', $sparse);
        $this->assertStringContainsString('position 1: recorded quantity 0; gap -33.3 pts', $sparse);
        $this->assertStringContainsString('production yield: not separable (fewer than 3 consumed lines)', $sparse);
        $this->assertStringContainsString('recipe lines added or removed since the production: -66.7 pts', $sparse);
        $this->assertStringContainsString('total: -100.0 pts', $sparse);
        $positive = implode("\n", rs_q09_breakdown(['record' => [['item_id' => 888, 'qty' => 3.0, 'unit_cost' => 50.0, 'conversion' => 1.0]]] + $in));
        $this->assertStringContainsString('position 1: recorded as an addition, not consumption (CHECK); gap -66.7 pts', $positive);

        $this->assertSame(['negative' => 2, 'zero' => 1, 'positive' => 1],
            rs_q09_sign_counts([['qty' => -1.0], ['qty' => -2.0], ['qty' => 0.0], ['qty' => 3.0]]));
        $this->assertSame(['Line breakdown: n/a (no usable production record or H1)'], rs_q09_breakdown(['h1' => null] + $in));
        $this->assertSame(['Line breakdown: n/a (no usable production record or H1)'], rs_q09_breakdown(['record' => []] + $in));
    }

    public function test_q09_hand_inputs_are_raw_and_fixed_format(): void
    {
        // The independent check in operator-procedure.md §11.5 parses these lines with invariant culture:
        // no grouping separators, '.' as decimal point, full precision, NULL kept visible.
        $this->assertSame('0.1534', rs_q09_raw(0.1534));
        $this->assertSame('1234567.891', rs_q09_raw(1234567.891));
        $this->assertSame('1000', rs_q09_raw('1000'));
        $this->assertSame('-2.5', rs_q09_raw(-2.5));
        $this->assertSame('NULL', rs_q09_raw(null));
        $this->assertEqualsWithDelta(1.0E-5, (float) rs_q09_raw(0.00001), 1e-15);

        $lines = rs_q09_hand_inputs(
            ['production' => 4.0, 'conversion' => 1000.0, 'average' => 33201.6],
            [['idx' => 0, 'item_id' => 11, 'qty' => 5000.0, 'conversion' => 1000.0, 'average' => null]],
            ['qty' => 6000.0, 'unit_cost' => 33.2016],
            [['item_id' => 11, 'qty' => -5250.5, 'unit_cost' => 31669.4, 'conversion' => 1000.0]],
        );
        $this->assertSame([
            'HAND-CALCULATION INPUTS (raw database values, for operator-procedure.md section 11; PRIVATE)',
            'HC ITEM production=4 conversion=1000 average=33201.6',
            'HC RECIPE pos=0 item=11 qty=5000 conversion=1000 average=NULL',
            'HC OUTPUT qty=6000 unitCost=33.2016',
            'HC LINE item=11 qty=-5250.5 unitCost=31669.4 conversion=1000',
        ], $lines);
        // Without a production record there are no OUTPUT or LINE lines.
        $this->assertCount(2, rs_q09_hand_inputs(['production' => 4, 'conversion' => 1, 'average' => 1], [], null, []));
    }

    public function test_operator_procedure_lists_the_current_script_hashes(): void
    {
        // The operator verifies the transferred files against these hashes; a script edit without
        // updating docs/recipe-studio/operator-procedure.md would make the procedure stop at section 2.
        $procedure = file_get_contents(__DIR__ . '/../../docs/recipe-studio/operator-procedure.md');

        foreach ([self::SCHEMA_SCRIPT, self::Q09_SCRIPT] as $script) {
            $hash = strtoupper(hash_file('sha256', $script));
            $this->assertSame(2, substr_count($procedure, $hash), basename($script) . ' hash missing or stale in operator-procedure.md (table, session variables)');
        }
        $this->assertStringNotContainsString('HASH_', $procedure);
    }

    public function test_library_mode_does_not_boot_the_application(): void
    {
        // setUpBeforeClass already included the schema script in library mode: if it had booted,
        // it would have required vendor/autoload.php from /var/www/html and failed here.
        $this->assertTrue(function_exists('rs_verify_grants'));
        $this->assertTrue(function_exists('rs_verify_redact'));
        $this->assertTrue(function_exists('rs_verify_mask'));
        $this->assertTrue(function_exists('rs_q09_summary'));
    }
}
