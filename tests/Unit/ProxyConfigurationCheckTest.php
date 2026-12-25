<?php

namespace Tests\Unit;

use App\Support\Http\ProxyConfigurationCheck as Check;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Phase 6E.3A Part F: the trusted-proxy configuration review (portal:proxy-check). Fixtures only: the settings are
 * set in config for each case; nothing reads .env, the network or production. The check never blocks start-up.
 */
class ProxyConfigurationCheckTest extends TestCase
{
    /** The recommended configuration (docs/portal-quality-audit/23-proxy-verification-checklist.md). */
    private function recommended(array $override = []): void
    {
        config(array_merge([
            'trustedproxy.proxies'              => '172.19.0.1',
            'trustedproxy.tunnel_entry'         => 'cloudflare-tunnel',
            'auth.login_throttle.shared_sources' => '172.16.0.0/12',
            'cache.default'                     => 'database',
            'session.driver'                    => 'database',
        ], $override));
    }

    /** @return array<string, list<string>> check name => levels */
    private function levels(): array
    {
        $out = [];
        foreach ((new Check())->run() as $row) {
            $out[$row['check']][] = $row['level'];
        }

        return $out;
    }

    private function levelOf(string $prefix): array
    {
        foreach ($this->levels() as $check => $levels) {
            if (str_starts_with($check, $prefix)) {
                return $levels;
            }
        }
        $this->fail("no check named $prefix");
    }

    public function test_the_recommended_configuration_passes(): void
    {
        $this->recommended();
        $this->assertSame(Check::OK, Check::worst((new Check())->run()));
    }

    #[DataProvider('proxyCases')]
    public function test_trusted_proxy_values(mixed $value, string $expected): void
    {
        $this->recommended(['trustedproxy.proxies' => $value]);
        $this->assertSame([$expected], array_values(array_unique($this->levelOf('Trusted proxies'))), json_encode($value));
    }

    public static function proxyCases(): array
    {
        return [
            'every address'        => ['*', Check::FAIL],
            'double star'          => ['**', Check::FAIL],
            'star in a list'       => ['172.19.0.1, *', Check::FAIL],
            'not set'              => [null, Check::WARN],
            'empty list'           => [[], Check::WARN],
            'gateway'              => ['172.19.0.1', Check::OK],
            'array form'           => [['172.19.0.1'], Check::OK],
            'narrow range'         => ['172.19.0.0/24', Check::OK],
            'wide private range'   => ['172.16.0.0/12', Check::WARN],
            'public address'       => ['8.8.8.8', Check::WARN],
            'all addresses (cidr)' => ['0.0.0.0/0', Check::FAIL],
            'not an address'       => ['gateway', Check::FAIL],
            'bad prefix'           => ['172.19.0.1/40', Check::FAIL],
            'ipv6 loopback'        => ['::1', Check::OK],
        ];
    }

    public function test_one_bad_entry_in_a_list_is_reported_on_its_own(): void
    {
        $this->recommended(['trustedproxy.proxies' => '172.19.0.1, nonsense']);
        $this->assertSame([Check::OK, Check::FAIL], $this->levelOf('Trusted proxies'));
    }

    public function test_the_tunnel_marker(): void
    {
        $this->recommended(['trustedproxy.tunnel_entry' => '']);
        $this->assertSame([Check::WARN], $this->levelOf('Tunnel marker'));
        $this->recommended(['trustedproxy.tunnel_entry' => 'cloudflare-tunnel']);
        $this->assertSame([Check::OK], $this->levelOf('Tunnel marker'));
    }

    public function test_shared_sources(): void
    {
        $this->recommended(['auth.login_throttle.shared_sources' => '']);
        $this->assertSame([Check::WARN], $this->levelOf('Shared sources'));
        $this->recommended(['auth.login_throttle.shared_sources' => 'REMOTE_ADDR']);
        $this->assertSame([Check::WARN], $this->levelOf('Shared sources'), 'the placeholder alone is not a source');
        $this->recommended(['auth.login_throttle.shared_sources' => '0.0.0.0/0']);
        $this->assertSame([Check::FAIL], $this->levelOf('Shared sources'), 'everyone shared: no per-visitor limit');
        $this->recommended(['auth.login_throttle.shared_sources' => '172.16.0.0/12, 203.0.113.5']);
        $this->assertSame([Check::OK, Check::WARN], $this->levelOf('Shared sources'));
    }

    public function test_cache_store_and_session_driver(): void
    {
        foreach (['database' => Check::OK, 'redis' => Check::OK, 'file' => Check::WARN, 'array' => Check::FAIL, 'null' => Check::FAIL, 'other' => Check::WARN] as $store => $level) {
            $this->recommended(['cache.default' => $store]);
            $this->assertSame([$level], $this->levelOf('Cache store'), $store);
        }
        // Phase 6E.3C: the limiter's own store when one is named, otherwise the default store.
        $this->recommended(['cache.default' => 'file', 'cache.limiter' => null]);
        $this->assertSame([Check::WARN], $this->levelOf('Rate limiter store'));
        $this->recommended(['cache.default' => 'file', 'cache.limiter' => 'limiter']);
        $this->assertSame([Check::OK], $this->levelOf('Rate limiter store'), 'the prepared limiter store is database-backed');
        $this->recommended(['cache.default' => 'database', 'cache.limiter' => 'array']);
        $this->assertSame([Check::FAIL], $this->levelOf('Rate limiter store'));
        foreach (['database' => Check::OK, 'file' => Check::OK, 'cookie' => Check::WARN, 'array' => Check::FAIL] as $driver => $level) {
            $this->recommended(['session.driver' => $driver]);
            $this->assertSame([$level], $this->levelOf('Session driver'), $driver);
        }
    }

    public function test_the_command_reports_and_only_its_exit_code_reflects_a_failure(): void
    {
        $this->recommended();
        $this->artisan('portal:proxy-check')->expectsOutputToContain('Overall: OK. Nothing was changed.')->assertExitCode(0);

        $this->recommended(['cache.default' => 'file']);
        $this->artisan('portal:proxy-check')->expectsOutputToContain('Overall: WARN')->assertExitCode(0);

        $this->recommended(['trustedproxy.proxies' => '*']);
        $this->artisan('portal:proxy-check')->expectsOutputToContain('Overall: FAIL')->assertExitCode(1);
        $this->assertSame('*', config('trustedproxy.proxies'), 'nothing was changed');
    }

    public function test_the_json_output_has_every_check(): void
    {
        $this->recommended();
        $this->artisan('portal:proxy-check', ['--json' => true])->assertExitCode(0);
        $rows = (new Check())->run();
        $this->assertSame(['check', 'level', 'finding', 'advice'], array_keys($rows[0]));
        $this->assertCount(6, $rows);
    }

    public function test_it_never_runs_at_start_up(): void
    {
        foreach (glob(app_path('Providers/*.php')) as $provider) {
            $this->assertStringNotContainsString('ProxyConfigurationCheck', file_get_contents($provider), basename($provider));
        }
        $this->assertStringNotContainsString('ProxyConfigurationCheck', file_get_contents(base_path('bootstrap/app.php')));
    }
}
