<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * deploy-rollback.ps1 must not roll production back to code that connects to Quinos with other
 * settings than now (production Quinos is MySQL 5.0 with latin1; commits before the DB_REPORTS_*
 * variables hard-code utf8mb4). scripts/lib/quinos-compat.php decides by EVALUATING the target's
 * config/database.php with the current .env; Assert-GfsQuinosRollbackCompatible stops the
 * rollback before the backup, the scheduler stop and maintenance mode.
 *
 * Everything runs in disposable folders with a clean process environment: no database, no
 * Docker, and the project's .env is never read.
 */
class QuinosRollbackGuardTest extends TestCase
{
    private const PRODUCTION_ENV = "DB_REPORTS_CHARSET=latin1\nDB_REPORTS_COLLATION=latin1_swedish_ci\nDB_REPORTS_STRICT=false\nDB_REPORTS_EMULATE_PREPARES=true\n";

    /** Values that must never appear in any output. */
    private const SECRETS = ['Quinos-Secret-7f3a', '10.98.76.54', 'App-Db-Secret-91c2', 'quinos_reader_x'];

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gfs-quinos-guard-' . bin2hex(random_bytes(6));
        File::ensureDirectoryExists("{$this->dir}/config");
        File::ensureDirectoryExists("{$this->dir}/bootstrap/cache");
        File::copy(config_path('database.php'), "{$this->dir}/config/database.php");
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        $this->assertDirectoryDoesNotExist($this->dir);
        parent::tearDown();
    }

    private function legacyTarget(): string
    {
        // config/database.php as of commit 7893ca6, before the DB_REPORTS_* variables.
        return File::get(base_path('tests/Fixtures/quinos/database-before-env-settings.php.txt'));
    }

    private function currentTarget(): string
    {
        return File::get(config_path('database.php'));
    }

    /** A .env with credentials (that must never be printed) plus the given compatibility lines. */
    private function writeEnv(string $quinos): void
    {
        File::put("{$this->dir}/.env", "APP_ENV=production\nAPP_KEY=base64:" . base64_encode(str_repeat('k', 32)) . "\n"
            . "DB_CONNECTION=mysql\nDB_HOST=gfs_mysql\nDB_PASSWORD=App-Db-Secret-91c2\n"
            . "DB_REPORTS_HOST=10.98.76.54\nDB_REPORTS_USERNAME=quinos_reader_x\nDB_REPORTS_PASSWORD=Quinos-Secret-7f3a\n" . $quinos);
    }

    /** The running config cache, as config:cache would have written it for these .env lines. */
    private function writeRunningCache(array $reportsMysql): void
    {
        File::put("{$this->dir}/bootstrap/cache/config.php", '<?php return ' . var_export(['database' => ['connections' => [
            'reports_mysql' => $reportsMysql + ['driver' => 'mysql', 'host' => '10.98.76.54', 'password' => 'Quinos-Secret-7f3a'],
        ]]], true) . ';' . PHP_EOL);
    }

    /** Minimal environment: nothing inherited from this process (which has the project's .env loaded). */
    private function cleanEnv(): array
    {
        $env = ['PATH' => (string) getenv('PATH')];
        foreach (['SystemRoot', 'WINDIR', 'TEMP', 'TMP', 'COMSPEC', 'PSModulePath'] as $k) {
            if (getenv($k) !== false) {
                $env[$k] = getenv($k);
            }
        }

        return $env;
    }

    /** @return array{0: int, 1: string, 2: string} exit code, stdout, stderr */
    private function exec(array $command): array
    {
        $p = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->dir, $this->cleanEnv());
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($p);
        foreach (self::SECRETS as $s) {
            $this->assertStringNotContainsString($s, $out . $err, 'no credential or host is ever printed');
        }

        return [$code, $out, $err];
    }

    /** @return array{0: int, 1: array} exit code and decoded JSON verdict */
    private function evaluate(string $target): array
    {
        [$code, $out, $err] = $this->exec([PHP_BINARY, base_path('scripts/lib/quinos-compat.php'), "--root={$this->dir}", '--target-b64=' . base64_encode($target)]);
        $json = json_decode(trim($out), true);
        $this->assertIsArray($json, "one JSON line expected, got: {$out} {$err}");

        return [$code, $json];
    }

    // ------------------------------------------------------------------ the evaluator

    public function test_production_blocks_a_target_from_before_the_env_settings(): void
    {
        $this->writeEnv(self::PRODUCTION_ENV);
        [$code, $r] = $this->evaluate($this->legacyTarget());

        $this->assertSame(3, $code);
        $this->assertSame('incompatible', $r['verdict']);
        $this->assertTrue($r['legacy']);
        $this->assertSame('charset latin1, collation latin1_swedish_ci, strict sql_mode off, emulated prepares on', $r['current']);
        $this->assertSame('charset utf8mb4, collation utf8mb4_unicode_ci, strict sql_mode on, emulated prepares off', $r['target']);
        $this->assertSame(['charset: now latin1, target utf8mb4', 'collation: now latin1_swedish_ci, target utf8mb4_unicode_ci',
            'strict: now off, target on', 'emulate_prepares: now on, target off'], $r['differences']);

        // The same with a running config cache that matches .env (the normal production state).
        $this->writeRunningCache(['charset' => 'latin1', 'collation' => 'latin1_swedish_ci', 'strict' => false, 'options' => [\PDO::ATTR_EMULATE_PREPARES => true]]);
        [$code, $r] = $this->evaluate($this->legacyTarget());
        $this->assertSame([3, 'incompatible'], [$code, $r['verdict']]);
        $this->assertSame($r['current'], $r['running']);
    }

    public function test_production_allows_a_target_that_reads_the_env_settings(): void
    {
        $this->writeEnv(self::PRODUCTION_ENV);
        $this->writeRunningCache(['charset' => 'latin1', 'collation' => 'latin1_swedish_ci', 'strict' => false, 'options' => [\PDO::ATTR_EMULATE_PREPARES => true]]);
        [$code, $r] = $this->evaluate($this->currentTarget());

        $this->assertSame([0, 'compatible', true, []], [$code, $r['verdict'], $r['legacy'], $r['differences']]);
    }

    public function test_standard_environments_keep_normal_rollbacks(): void
    {
        // Development defaults (no DB_REPORTS_* lines): the old hard-coded values are the same.
        $this->writeEnv('');
        foreach (['legacy' => $this->legacyTarget(), 'current' => $this->currentTarget()] as $name => $target) {
            [$code, $r] = $this->evaluate($target);
            $this->assertSame([0, 'compatible', false], [$code, $r['verdict'], $r['legacy']], "{$name} target");
        }

        // The decision comes from evaluating the file, not from its age: a target that adds an
        // sql_mode override is refused even in a standard environment.
        $modes = str_replace("'engine' => null,\n            'options' => (extension_loaded",
            "'engine' => null,\n            'modes' => ['ANSI_QUOTES'],\n            'options' => (extension_loaded", str_replace("\r\n", "\n", $this->currentTarget()));
        $this->assertStringContainsString("'modes' => ['ANSI_QUOTES']", $modes);
        [$code, $r] = $this->evaluate($modes);
        $this->assertSame([3, 'incompatible', false, ['modes: now not set, target ANSI_QUOTES']], [$code, $r['verdict'], $r['legacy'], $r['differences']]);
    }

    public function test_doubt_blocks_the_rollback(): void
    {
        // The running cache and .env disagree (.env edited without -ConfigOnly): which is right is unknown.
        $this->writeEnv('');
        $this->writeRunningCache(['charset' => 'latin1', 'collation' => 'latin1_swedish_ci', 'strict' => false, 'options' => [\PDO::ATTR_EMULATE_PREPARES => true]]);
        [$code, $r] = $this->evaluate($this->currentTarget());
        $this->assertSame([4, 'unknown'], [$code, $r['verdict']]);
        $this->assertStringContainsString('running configuration cache and .env give different Quinos settings', $r['reason']);
        $this->assertContains('charset: running latin1, .env gives utf8mb4', $r['differences']);
        File::delete("{$this->dir}/bootstrap/cache/config.php");

        $cases = [
            'unparseable target' => ['<?php return [', 'could not be evaluated (ParseError on line 1)'],
            'target that throws' => ["<?php throw new RuntimeException('Quinos-Secret-7f3a');", 'could not be evaluated (RuntimeException on line 1)'],
            'no reports_mysql' => ["<?php return ['connections' => []];", 'has no reports_mysql connection'],
            'empty target' => ['', 'No target config/database.php was given'],
        ];
        foreach ($cases as $name => [$target, $reason]) {
            [$code, $r] = $this->evaluate($target);
            $this->assertSame([4, 'unknown'], [$code, $r['verdict']], $name);
            $this->assertStringContainsString($reason, $r['reason'], $name);
        }

        File::delete("{$this->dir}/.env");
        [$code, $r] = $this->evaluate($this->currentTarget());
        $this->assertSame([4, 'unknown'], [$code, $r['verdict']]);
        $this->assertStringContainsString('.env is missing', $r['reason']);
    }

    // ------------------------------------------------------------------ the PowerShell guard

    /**
     * Runs Assert-GfsQuinosRollbackCompatible from scripts/lib/gfs-common.ps1 with git and docker
     * replaced: "git show" returns the given target file, "docker compose run ... gfs_app php
     * scripts/lib/quinos-compat.php" runs the evaluator locally on the disposable folder.
     *
     * @return array{0: int, 1: string} exit code and console output
     */
    private function guard(string $target, bool $apply, string $evaluator = ''): array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('The deployment scripts are Windows PowerShell scripts.');
        }
        File::put("{$this->dir}/target.txt", $target);
        File::put("{$this->dir}/harness.ps1", <<<'PS1'
            param([string]$Lib, [string]$Php, [string]$Evaluator, [string]$Dir, [string]$ApplyFlag)
            $ErrorActionPreference = 'Stop'
            $Apply = ($ApplyFlag -eq '1')
            . $Lib
            $Root = $Dir
            function Invoke-GfsRead([string[]]$Arguments, [int]$TimeoutSeconds = 120) {
                if ($Arguments[0] -eq 'git') {
                    Write-Host ('READ ' + ($Arguments -join ' '))
                    return @{ Code = 0; Out = [IO.File]::ReadAllText((Join-Path $Dir 'target.txt')); Err = '' }
                }
                $b64 = @($Arguments | Where-Object { $_ -like '--target-b64=*' }) | Select-Object -First 1
                Write-Host ('READ ' + (($Arguments | Where-Object { $_ -notlike '--target-b64=*' }) -join ' '))
                return Invoke-GfsNative -File $Php -Arguments @($Evaluator, "--root=$Dir", $b64) -WorkingDirectory $Dir -TimeoutSeconds 60
            }
            Assert-GfsQuinosRollbackCompatible '0123456789abcdef'
            Write-Host 'CONTINUED-TO-BACKUP'
            exit 0
            PS1);
        [$code, $out, $err] = $this->exec(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', "{$this->dir}/harness.ps1",
            '-Lib', base_path('scripts/lib/gfs-common.ps1'), '-Php', PHP_BINARY,
            '-Evaluator', $evaluator ?: base_path('scripts/lib/quinos-compat.php'), '-Dir', $this->dir, '-ApplyFlag', $apply ? '1' : '0']);

        return [$code, $out . $err];
    }

    public function test_guard_blocks_an_incompatible_target_in_dry_run_and_apply_mode_alike(): void
    {
        $this->writeEnv(self::PRODUCTION_ENV);
        foreach ([false, true] as $apply) {
            [$code, $out] = $this->guard($this->legacyTarget(), $apply);
            $mode = $apply ? 'apply' : 'dry run';

            $this->assertSame(1, $code, "{$mode}: {$out}");
            $this->assertStringContainsString('READ git show 0123456789abcdef:config/database.php', $out);
            $this->assertStringContainsString('READ docker compose run --rm --no-deps -T --user www-data gfs_app php scripts/lib/quinos-compat.php', $out);
            $this->assertMatchesRegularExpression('/\[FAIL\]\s+Quinos connection settings\s+The target commit would connect to Quinos with different settings than now\./', $out);
            foreach ([
                'Production Quinos needs legacy compatibility (MySQL 5.0, latin1)',
                'Now (current code + .env): charset latin1, collation latin1_swedish_ci, strict sql_mode off, emulated prepares on',
                'Target commit + .env:      charset utf8mb4, collation utf8mb4_unicode_ci, strict sql_mode on, emulated prepares off',
                '- charset: now latin1, target utf8mb4',
                'Nothing was changed: no backup was taken, the scheduler and the site keep running as they are.',
                'git log --oneline -S DB_REPORTS_CHARSET -- config/database.php',
                'git revert <faulty commit>, then scripts\deploy-update.ps1 -Apply',
                'scripts\deploy-update.ps1 -Apply -ConfigOnly',
                'docs/quinos-connection.md, section 5',
                'STOPPED: Rollback blocked by the Quinos connection check.',
            ] as $want) {
                $this->assertStringContainsString($want, $out, "{$mode}: {$want}");
            }
            $this->assertStringNotContainsString('CONTINUED-TO-BACKUP', $out, $mode);
            $this->assertStringNotContainsString('Maintenance mode is off again', $out, 'maintenance was never entered');
            $this->assertStringNotContainsString('gfs_scheduler is running again', $out, 'the scheduler was never stopped');
        }
    }

    public function test_guard_lets_a_compatible_target_continue(): void
    {
        $this->writeEnv(self::PRODUCTION_ENV);
        [$code, $out] = $this->guard($this->currentTarget(), false);
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/\[PASS\]\s+Quinos connection settings\s+Target gives reports_mysql the same settings as now \(legacy compatibility \(MySQL 5\.0\) kept\): charset latin1/', $out);
        $this->assertStringContainsString('CONTINUED-TO-BACKUP', $out);

        // Standard environment, old target: rollback behaves as before.
        $this->writeEnv('');
        [$code, $out] = $this->guard($this->legacyTarget(), true);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('(standard settings): charset utf8mb4', $out);
        $this->assertStringContainsString('CONTINUED-TO-BACKUP', $out);
    }

    public function test_guard_fails_safe_when_compatibility_cannot_be_established(): void
    {
        // The check cannot run (no JSON, for example Docker down or no image).
        $this->writeEnv(self::PRODUCTION_ENV);
        File::put("{$this->dir}/broken.php", '<?php echo "not json"; exit(1);');
        [$code, $out] = $this->guard($this->currentTarget(), false, "{$this->dir}/broken.php");
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('Compatibility of the target with the current Quinos connection could not be established.', $out);
        $this->assertStringContainsString('could not run in a throw-away gfs_app container (exit 1)', $out);
        $this->assertStringNotContainsString('CONTINUED-TO-BACKUP', $out);

        // The target has no config/database.php.
        [$code, $out] = $this->guard('', false);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('The target commit has no readable config/database.php.', $out);

        // Running cache and .env disagree: blocked, with the "align .env first" advice.
        $this->writeEnv('');
        $this->writeRunningCache(['charset' => 'latin1', 'collation' => 'latin1_swedish_ci', 'strict' => false, 'options' => [\PDO::ATTR_EMULATE_PREPARES => true]]);
        [$code, $out] = $this->guard($this->currentTarget(), true);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('Reason: The running configuration cache and .env give different Quinos settings', $out);
        $this->assertStringContainsString('Running (config cache):    charset latin1', $out);
        $this->assertStringContainsString('First align .env with the values that work today', $out);
        $this->assertStringNotContainsString('CONTINUED-TO-BACKUP', $out);
    }

    // ------------------------------------------------------------------ deploy-rollback.ps1

    public function test_rollback_runs_the_guard_first_and_in_dry_run_mode_too(): void
    {
        $script = str_replace("\r\n", "\n", File::get(base_path('scripts/deploy-rollback.ps1')));
        $body = substr($script, (int) strpos($script, '# ======================================================================== rollback'));

        $at = fn (string $marker) => strpos($body, $marker);
        $guard = $at("\nAssert-GfsQuinosRollbackCompatible \$target\n");
        $this->assertNotFalse($guard, 'called at the top level of the rollback, so dry runs run it too');
        $this->assertLessThan($guard, $at("Add-GfsCheck 'Rollback target' 'PASS'"), 'after the target is resolved');
        foreach (['Invoke-GfsBackup', 'Stop-GfsScheduler', 'Enter-GfsMaintenance', "'checkout', '--detach'", 'Invoke-GfsImageBuild', 'Invoke-GfsActivate'] as $later) {
            $this->assertGreaterThan($guard, $at($later), "{$later} comes after the Quinos guard");
        }

        // The guard itself only reads (Invoke-GfsRead runs in dry-run mode; Invoke-GfsStep would not).
        $lib = str_replace("\r\n", "\n", File::get(base_path('scripts/lib/gfs-common.ps1')));
        $fn = substr($lib, (int) strpos($lib, 'function Assert-GfsQuinosRollbackCompatible'));
        $fn = substr($fn, 0, (int) strpos($fn, "\n}\n"));
        $this->assertStringNotContainsString('Invoke-GfsStep', $fn);
        $this->assertStringNotContainsString('$Apply', $fn, 'the same validation in dry-run and apply mode');
        $this->assertStringContainsString("'compose', 'run', '--rm', '--no-deps', '-T', '--user', 'www-data', 'gfs_app', 'php', 'scripts/lib/quinos-compat.php'", $fn);
        $this->assertSame(1, substr_count($fn, "-eq 'compatible'"), 'only an explicit "compatible" lets the rollback go on');
    }
}
