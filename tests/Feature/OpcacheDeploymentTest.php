<?php

namespace Tests\Feature;

use App\Console\Commands\ReportCachePreflight as Preflight;
use App\Models\SecurityPermission;
use App\Models\StaffUser;
use App\Services\Reports\ReportCacheRuntime;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Production OPcache (validate_timestamps=0, 256 MB) and the Laravel caches the deploy scripts
 * build. Docker itself is not available here: the Docker files and scripts are checked as text,
 * the PHP side (runtime facts, preflight verdicts, System Health) is executed.
 */
class OpcacheDeploymentTest extends TestCase
{
    use IsolatedReportDatabases;

    private const PROD_OPCACHE = ['enable' => true, 'enable_cli' => true, 'validate_timestamps' => false, 'revalidate_freq' => 2, 'memory_mb' => 256];

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
    }

    private function file(string $path): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(base_path($path)));
    }

    /** Effective ini lines (comments removed). */
    private function iniLines(): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", $this->file('docker/php/opcache.ini'))),
            fn ($l) => $l !== '' && !str_starts_with($l, ';')));
    }

    public function test_image_opcache_ini_is_production_safe_by_default(): void
    {
        $lines = $this->iniLines();
        foreach (['opcache.enable=1', 'opcache.memory_consumption=256', 'opcache.validate_timestamps=${PHP_OPCACHE_VALIDATE_TIMESTAMPS:-0}'] as $want) {
            $this->assertContains($want, $lines);
        }
        $this->assertCount(1, preg_grep('/^opcache\.validate_timestamps=/', $lines), 'set exactly once');
        $this->assertStringContainsString('COPY docker/php/opcache.ini /usr/local/etc/php/conf.d/opcache.ini', $this->file('docker/php/Dockerfile'));
    }

    public function test_the_ini_fallback_resolves_to_0_and_a_development_override_to_1(): void
    {
        $dir = storage_path('framework/testing');
        File::ensureDirectoryExists($dir);
        $ini = $dir . '/opcache-test-' . uniqid() . '.ini';
        file_put_contents($ini, implode("\n", $this->iniLines()) . "\n");
        try {
            $read = function (?string $value) use ($ini): string {
                $env = $value === null ? null : ['PHP_OPCACHE_VALIDATE_TIMESTAMPS' => $value] + getenv();
                $p = proc_open([PHP_BINARY, '-n', '-c', $ini, '-r', 'echo ini_get("opcache.validate_timestamps"), "|", ini_get("opcache.memory_consumption");'],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
                $out = stream_get_contents($pipes[1]);
                proc_close($p);

                return trim((string) $out);
            };
            if (!str_contains($read('0'), '|')) {
                $this->markTestSkipped('OPcache is not available to a plain PHP process here.');
            }
            $this->assertSame('0|256', $read('0'));
            $this->assertSame('1|256', $read('1'), 'development override');
            $env = getenv();
            unset($env['PHP_OPCACHE_VALIDATE_TIMESTAMPS']);
            $p = proc_open([PHP_BINARY, '-n', '-c', $ini, '-r', 'echo ini_get("opcache.validate_timestamps");'], [1 => ['pipe', 'w']], $pipes, null, $env);
            $unset = trim((string) stream_get_contents($pipes[1]));
            proc_close($p);
            $this->assertSame('0', $unset, 'unset = production default');
        } finally {
            @unlink($ini);
        }
    }

    public function test_compose_passes_the_setting_to_both_php_containers_and_isolates_the_integration_stack(): void
    {
        $compose = $this->file('docker-compose.yml');
        $this->assertSame(2, substr_count($compose, 'PHP_OPCACHE_VALIDATE_TIMESTAMPS: ${PHP_OPCACHE_VALIDATE_TIMESTAMPS:-0}'), 'gfs_app and gfs_scheduler');
        $this->assertStringContainsString('- .:/var/www/html', $compose, 'bind mount: bootstrap/cache is shared');

        $it = $this->file('docker-compose.integration.yml');
        foreach (['APP_CONFIG_CACHE: /tmp/', 'APP_ROUTES_CACHE: /tmp/', 'APP_EVENTS_CACHE: /tmp/'] as $want) {
            $this->assertStringContainsString($want, $it, 'integration stack never reads production caches');
        }
    }

    public function test_deploy_scripts_stop_the_scheduler_and_enter_maintenance_before_any_file_changes(): void
    {
        $order = function (string $text, array $markers, string $label): void {
            $last = -1;
            foreach ($markers as $m) {
                $pos = strpos($text, $m);
                $this->assertNotFalse($pos, "{$label}: missing {$m}");
                $this->assertGreaterThan($last, $pos, "{$label}: {$m} is out of order");
                $last = $pos;
            }
        };
        $order($this->file('scripts/deploy-update.ps1'), ["\nStop-GfsScheduler ", "\nEnter-GfsMaintenance", "'merge', '--ff-only'", 'Test-GfsImageOpcache', "\nInvoke-GfsActivate "], 'deploy-update');
        $order($this->file('scripts/deploy-rollback.ps1'), ["\nStop-GfsScheduler ", "\nEnter-GfsMaintenance", "'checkout', '--detach'", 'Test-GfsImageOpcache', "\nInvoke-GfsActivate "], 'deploy-rollback');
        foreach (['scripts/deploy-update.ps1', 'scripts/deploy-rollback.ps1'] as $path) {
            $this->assertStringContainsString('-RemoveCaches:$SkipLaravelCaches', $this->file($path));
            $this->assertStringNotContainsString('Wait-GfsSchedulerIdle', $this->file($path), 'checking for idle is not enough: the scheduler is stopped');
        }

        $lib = $this->file('scripts/lib/gfs-common.ps1');
        $fn = function (string $name) use ($lib): string {
            $body = substr($lib, (int) strpos($lib, "function {$name}"));

            return substr($body, 0, (int) strpos($body, "\n}\n"));
        };
        // Caches are written before PHP-FPM restarts; the restart is then proven by the probe
        // (OPcache start time >= cache write time); visitors get in only after a login check.
        $order($fn('Invoke-GfsActivate'), ['Invoke-GfsLaravelCaches', 'Invoke-GfsRecreate', 'Update-GfsNginx', 'Test-GfsFpm -WarmUp -StartedAfter $written',
            'Test-GfsLogin $base \'new code, before opening\' $script:GfsBypassSecret', 'Exit-GfsMaintenance', "Test-GfsLogin \$base 'open to visitors'", 'Start-GfsScheduler'], 'Invoke-GfsActivate');
        $activate = $fn('Invoke-GfsActivate');
        $this->assertStringNotContainsString(':clear', substr($activate, strpos($activate, 'Invoke-GfsRecreate')), 'no clear after the new PHP-FPM started');
        $this->assertStringNotContainsString(':clear', $fn('Invoke-GfsRecreate'));
        $this->assertStringContainsString("nginx', '-s', 'reload'", $fn('Update-GfsNginx'), 'nginx resolves the recreated gfs_app again');

        // Files are written as the PHP-FPM user, never as root.
        $this->assertStringContainsString('php artisan config:cache && php artisan route:cache && php artisan view:cache', $lib);
        $this->assertStringContainsString("'compose', 'run', '--rm', '--no-deps', '-T', '--user', 'www-data', 'gfs_app', 'sh', '-c'", $fn('Invoke-GfsLaravelCaches'));
        $this->assertStringContainsString("'--user', 'www-data', 'gfs_app', 'php', 'artisan', 'down', '--render=errors::503'", $fn('Enter-GfsMaintenance'));
        $this->assertStringContainsString("'exec', '-T', '--user', 'www-data', 'gfs_app', 'php', 'artisan', 'up'", $fn('Exit-GfsMaintenance'));

        // The scheduler is stopped (not only found idle) and only between two minute boundaries.
        $stop = $fn('Stop-GfsScheduler');
        $this->assertStringContainsString("'compose', 'stop', '-t', '60', 'gfs_scheduler'", $stop);
        $this->assertStringContainsString('$n -eq 0 -and $sec -ge 3 -and $sec -le 45', $stop);

        // On failure: back to normal only if nothing changed on disk; otherwise stay closed.
        $fail = $fn('Stop-GfsDeploy');
        $this->assertStringContainsString('if (-not $script:GfsFilesChanged) {', $fail);
        $this->assertSame(1, substr_count($fail, "'artisan', 'up'"), 'the automatic up exists only in the nothing-changed branch');
        $this->assertLessThan(strpos($fail, '} else {'), strpos($fail, "'artisan', 'up'"));

        // The bypass secret never reaches the console or a saved log.
        $this->assertStringContainsString('Write-Host (Hide-GfsBypassSecret $r.Out.TrimEnd())', $fn('Invoke-GfsStep'));

        foreach (array_merge(File::files(base_path('scripts')), File::files(base_path('scripts/lib'))) as $f) {
            $this->assertDoesNotMatchRegularExpression('/artisan[\'",\s]+(cache:clear|optimize:clear|key:generate)/', $f->getContents(), $f->getFilename() . ' runs a forbidden artisan command');
        }
        $this->assertMatchesRegularExpression("/'cache:clear\\\\b', 'optimize:clear\\\\b'/", $lib, 'still on the refused list');
        $this->assertStringContainsString("'key:generate\\b'", $lib);
    }

    private function probeLibrary(): void
    {
        if (!defined('GFS_FPM_PROBE_LIBRARY')) {
            define('GFS_FPM_PROBE_LIBRARY', true);
        }
        require_once base_path('docker/php/fpm-probe.php');
    }

    /** Facts as a healthy production PHP-FPM worker reports them. */
    private function fpmFacts(array $override = []): array
    {
        return array_replace_recursive([
            'sapi' => 'fpm-fcgi', 'php' => '8.4.0', 'user' => 'www-data', 'now' => 2000,
            'ini' => ['enable' => true, 'validate_timestamps' => false, 'revalidate_freq' => 2, 'memory_consumption' => 256],
            'ini_files' => ['/usr/local/etc/php/conf.d/opcache.ini'],
            'sets_validate' => ['/usr/local/etc/php/conf.d/opcache.ini'],
            'opcache' => ['enabled' => true, 'start_time' => 1990, 'scripts' => 10, 'used_mb' => 20, 'free_mb' => 236, 'restarts' => 0],
            'access' => ['write' => ['storage/framework/views' => true, 'bootstrap/cache' => true], 'read' => ['bootstrap/cache/config.php' => true]],
            'warm' => null,
        ], $override);
    }

    private function probeVerdicts(?array $facts, array $opt = []): array
    {
        $this->probeLibrary();
        $out = [];
        foreach (gfs_probe_checks($facts, $opt + ['env_value' => false]) as $c) {
            $out[$c['check']] = [$c['status'], $c['blocking']];
        }

        return $out;
    }

    public function test_fpm_probe_verdicts(): void
    {
        $ok = $this->probeVerdicts($this->fpmFacts(), ['started_after' => 1980]);
        $this->assertSame(['PHP-FPM reached', 'OPcache in PHP-FPM', 'OPcache file checks in PHP-FPM', 'OPcache ini source in PHP-FPM', 'PHP-FPM restarted after the switch', 'Runtime user file access'], array_keys($ok));
        $this->assertSame(['PASS'], array_values(array_unique(array_column($ok, 0))));

        $this->assertSame(['FAIL', true], $this->probeVerdicts(null)['PHP-FPM reached'], 'unreachable blocks');
        $this->assertSame(['FAIL', true], $this->probeVerdicts($this->fpmFacts(['sapi' => 'cli']))['PHP-FPM reached'], 'the CLI is not PHP-FPM');
        $this->assertSame(['FAIL', true], $this->probeVerdicts($this->fpmFacts(), ['started_after' => 1995])['PHP-FPM restarted after the switch'], 'old workers serving');
        $this->assertSame(['FAIL', true], $this->probeVerdicts($this->fpmFacts(['access' => ['write' => ['bootstrap/cache' => false]]]))['Runtime user file access']);
        $this->assertSame(['FAIL', true], $this->probeVerdicts($this->fpmFacts(['access' => ['read' => ['bootstrap/cache/config.php' => false]]]))['Runtime user file access'], 'cache files written by root');

        $on = $this->fpmFacts(['ini' => ['validate_timestamps' => true]]);
        $this->assertSame(['FAIL', false], $this->probeVerdicts($on)['OPcache file checks in PHP-FPM']);
        $this->assertSame(['WARN', false], $this->probeVerdicts($on, ['env_value' => '1'])['OPcache file checks in PHP-FPM'], 'development override');
        $this->assertSame(['FAIL', false], $this->probeVerdicts($this->fpmFacts(['sets_validate' => ['/usr/local/etc/php/conf.d/opcache.ini', '/usr/local/etc/php/conf.d/zz-benchmark.ini']]))['OPcache ini source in PHP-FPM'], 'benchmark override left behind');
        $noIni = $this->fpmFacts();
        $noIni['sets_validate'] = [];
        $this->assertSame(['FAIL', false], $this->probeVerdicts($noIni)['OPcache ini source in PHP-FPM'], 'image without opcache.ini');
        $this->assertSame(['WARN', false], $this->probeVerdicts($this->fpmFacts(['ini' => ['memory_consumption' => 128]]))['OPcache in PHP-FPM']);
        $this->assertSame(['FAIL', false], $this->probeVerdicts($this->fpmFacts(['opcache' => ['enabled' => false]]))['OPcache in PHP-FPM']);
    }

    /** The probe end to end through FastCGI, with php-cgi standing in for PHP-FPM. */
    public function test_fpm_probe_round_trip_through_fastcgi(): void
    {
        $cgi = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'php-cgi.exe' : 'php-cgi');
        if (!is_file($cgi)) {
            $this->markTestSkipped('php-cgi is not installed next to this PHP binary.');
        }
        $this->probeLibrary();
        $port = 0;
        for ($i = 0; $i < 20 && !$port; $i++) {
            $try = random_int(20000, 40000);
            $s = @stream_socket_client("tcp://127.0.0.1:{$try}", $e, $m, 0.2);
            $s ? fclose($s) : $port = $try;
        }
        $server = proc_open([$cgi, '-b', "127.0.0.1:{$port}"], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
        try {
            for ($i = 0; $i < 50 && !($s = @stream_socket_client("tcp://127.0.0.1:{$port}", $e, $m, 0.2)); $i++) {
                usleep(100000);
            }
            $this->assertNotFalse($s, 'php-cgi did not start');
            fclose($s);
            $script = base_path('docker/php/fpm-probe.php');

            // Without the probe parameter the file answers nothing (404).
            [$headers, $body] = gfs_fcgi_request('127.0.0.1', $port, ['SCRIPT_FILENAME' => $script, 'REQUEST_METHOD' => 'GET', 'REDIRECT_STATUS' => '200', 'QUERY_STRING' => ''], 10);
            $this->assertStringContainsString('404', $headers);
            $this->assertSame('', trim($body));

            $before = $this->probeLeftovers();
            $p = proc_open([PHP_BINARY, $script, "--port={$port}", '--expect-sapi=cgi-fcgi', '--warm', '--seconds=20', '--started-after=' . (time() - 86400)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $cp, base_path());
            $out = stream_get_contents($cp[1]);
            proc_close($p);
            $json = json_decode(trim((string) $out), true);
            $this->assertIsArray($json, 'probe printed JSON');
            $checks = array_column($json['checks'], null, 'check');
            $this->assertSame('PASS', $checks['PHP-FPM reached']['status'], $checks['PHP-FPM reached']['detail']);
            $this->assertSame('cgi-fcgi', $json['fpm']['sapi'], 'answered by the FastCGI worker, not the CLI');
            $this->assertSame('PASS', $checks['Runtime user file access']['status'], $checks['Runtime user file access']['detail']);
            $this->assertArrayHasKey('OPcache file checks in PHP-FPM', $checks);
            if ($json['fpm']['opcache']['enabled'] ?? false) {
                $this->assertSame('PASS', $checks['PHP-FPM restarted after the switch']['status']);
                $this->assertGreaterThan(0, $json['fpm']['warm']['compiled'] + $json['fpm']['warm']['cached'], 'warm-up compiled files');
            }
            $this->assertSame($before, $this->probeLeftovers(), 'the write test removes its files');
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    private function probeLeftovers(): array
    {
        $this->probeLibrary();
        $found = [];
        foreach (gfs_probe_writable_dirs() as $d) {
            $found = array_merge($found, glob(base_path($d) . '/.gfs-fpm-probe*') ?: []);
        }

        return $found;
    }

    public function test_opcache_verdicts(): void
    {
        $this->assertSame(Preflight::PASS, Preflight::opcacheVerdict(self::PROD_OPCACHE, true)[0]);
        $this->assertSame(Preflight::WARN, Preflight::opcacheVerdict(['validate_timestamps' => true] + self::PROD_OPCACHE, true)[0], 'production with file checks');
        $this->assertSame(Preflight::WARN, Preflight::opcacheVerdict(['memory_mb' => 128] + self::PROD_OPCACHE, true)[0]);
        $this->assertSame(Preflight::WARN, Preflight::opcacheVerdict(['enable' => false] + self::PROD_OPCACHE, true)[0]);
        $this->assertSame(Preflight::PASS, Preflight::opcacheVerdict(['validate_timestamps' => true] + self::PROD_OPCACHE, false)[0], 'development keeps file checks');
        $this->assertSame(Preflight::WARN, Preflight::opcacheVerdict(self::PROD_OPCACHE, false)[0]);
        $this->assertSame(Preflight::NOT_VERIFIED, Preflight::opcacheVerdict(null, true)[0]);
    }

    public function test_laravel_cache_verdicts(): void
    {
        $c = ['config' => true, 'routes' => true, 'config_matches_install' => true, 'env_newer' => false];

        $this->assertSame(Preflight::PASS, Preflight::laravelCacheVerdict($c, true)[0]);
        $this->assertSame(Preflight::WARN, Preflight::laravelCacheVerdict(['env_newer' => true] + $c, true)[0], '.env edited after caching');
        $this->assertSame(Preflight::WARN, Preflight::laravelCacheVerdict(['config' => false, 'routes' => false, 'config_matches_install' => null] + $c, true)[0]);
        $this->assertSame(Preflight::FAIL, Preflight::laravelCacheVerdict(['config_matches_install' => false] + $c, true)[0], 'built on the Windows host');
        $this->assertSame(Preflight::PASS, Preflight::laravelCacheVerdict(['config' => false, 'routes' => false, 'config_matches_install' => null] + $c, false)[0]);
        $this->assertSame(Preflight::WARN, Preflight::laravelCacheVerdict($c, false)[0], 'cached in development');
    }

    public function test_runtime_detects_a_configuration_cache_built_elsewhere_and_a_newer_env(): void
    {
        $rel = 'storage/framework/testing/opcache-test-config-' . uniqid() . '.php';
        $envDir = storage_path('framework/testing/opcache-test-env-' . uniqid());
        File::ensureDirectoryExists($envDir);
        $saved = [$_SERVER['APP_CONFIG_CACHE'] ?? null, $_ENV['APP_CONFIG_CACHE'] ?? null];
        try {
            file_put_contents(base_path($rel), "<?php return [];\n");
            touch(base_path($rel), time() - 60);
            file_put_contents($envDir . '/.env', "APP_NAME=x\n");
            $_SERVER['APP_CONFIG_CACHE'] = $_ENV['APP_CONFIG_CACHE'] = $rel;
            $this->app->instance('config_loaded_from_cache', true); // remembered by Laravel at boot
            $this->app->useEnvironmentPath($envDir);
            $rt = new ReportCacheRuntime($this->app);

            config(['view.compiled' => '/var/www/html/storage/framework/views']);
            $c = $rt->laravelCaches();
            $this->assertTrue($c['config']);
            $this->assertFalse($c['config_matches_install'], 'container path seen from this machine');
            $this->assertTrue($c['env_newer']);

            config(['view.compiled' => realpath(storage_path('framework/views'))]);
            $this->assertTrue($rt->laravelCaches()['config_matches_install']);
        } finally {
            foreach (['_SERVER', '_ENV'] as $i => $g) {
                if ($saved[$i] === null) {
                    unset($GLOBALS[$g]['APP_CONFIG_CACHE']);
                } else {
                    $GLOBALS[$g]['APP_CONFIG_CACHE'] = $saved[$i];
                }
            }
            @unlink(base_path($rel));
            File::deleteDirectory($envDir);
            $this->app->instance('config_loaded_from_cache', false);
        }
        $this->assertFalse(is_file($this->app->getCachedConfigPath()), 'no real configuration cache on this machine');
    }

    public function test_preflight_reports_both_checks_and_system_health_shows_them(): void
    {
        Artisan::call('reports:cache-preflight', ['--json' => true]);
        $json = json_decode(trim(Artisan::output()), true);
        $names = array_column($json['checks'], 'check');
        $this->assertContains('OPcache file checks (CLI)', $names);
        $this->assertContains('Laravel caches', $names);

        $user = StaffUser::create(['name' => 'Ops ' . uniqid(), 'username' => 'o' . uniqid(), 'password' => bcrypt('x'), 'is_active' => true]);
        SecurityPermission::create(['staff_user_id' => $user->id, 'route_name' => 'settings.reportCache', 'can_view' => true]);
        $html = $this->withSession(['staff_user_id' => $user->id])->get(route('settings.reportCache', ['tab' => 'health']))->assertOk()->getContent();
        $this->assertStringContainsString('routes not cached', $html);
        if ((new ReportCacheRuntime())->opcacheSettings() !== null) {
            $this->assertMatchesRegularExpression('/File checks (on \(every \d+ s\)|off · code changes need a PHP-FPM restart)/', $html);
        }
    }
}
