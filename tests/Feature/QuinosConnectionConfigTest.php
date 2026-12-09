<?php

namespace Tests\Feature;

use App\Services\Reports\ReportQueryProbe;
use Illuminate\Database\Connectors\MySqlConnector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PDO;
use PDOException;
use Tests\TestCase;

/**
 * The Quinos connection (reports_mysql) takes its compatibility settings from .env:
 * DB_REPORTS_CHARSET, _COLLATION, _STRICT and _EMULATE_PREPARES. The defaults suit development
 * (MySQL 5.7, utf8mb4); production Quinos is MySQL 5.0.21 with latin1 data.
 *
 * No database is reached: the connector tests use a recording PDO on in-memory SQLite, and the
 * config:cache test runs in a disposable copy of the app skeleton with its own minimal .env
 * (the project's .env and bootstrap/cache are never read or written).
 */
class QuinosConnectionConfigTest extends TestCase
{
    private const VARS = ['DB_REPORTS_CHARSET', 'DB_REPORTS_COLLATION', 'DB_REPORTS_STRICT', 'DB_REPORTS_EMULATE_PREPARES', 'MYSQL_ATTR_SSL_CA'];

    private const PRODUCTION = [
        'DB_REPORTS_CHARSET' => 'latin1',
        'DB_REPORTS_COLLATION' => 'latin1_swedish_ci',
        'DB_REPORTS_STRICT' => 'false',
        'DB_REPORTS_EMULATE_PREPARES' => 'true',
    ];

    /** config/database.php evaluated with exactly these variables set (all others of VARS unset). */
    private function evaluate(array $vars): array
    {
        $saved = [];
        foreach (self::VARS as $k) {
            $saved[$k] = [$_ENV[$k] ?? null, $_SERVER[$k] ?? null, getenv($k)];
        }
        try {
            foreach (self::VARS as $k) {
                $v = $vars[$k] ?? null;
                if ($v === null) {
                    unset($_ENV[$k], $_SERVER[$k]);
                    putenv($k);
                } else {
                    $_ENV[$k] = $_SERVER[$k] = $v;
                    putenv("{$k}={$v}");
                }
            }

            return require config_path('database.php');
        } finally {
            foreach ($saved as $k => [$env, $server, $put]) {
                if ($env === null) { unset($_ENV[$k]); } else { $_ENV[$k] = $env; }
                if ($server === null) { unset($_SERVER[$k]); } else { $_SERVER[$k] = $server; }
                putenv($put === false ? $k : "{$k}={$put}");
            }
        }
    }

    private function quinos(array $vars): array
    {
        return $this->evaluate($vars)['connections']['reports_mysql'];
    }

    public function test_development_defaults_are_unchanged(): void
    {
        $c = $this->quinos([]);

        $this->assertSame('mysql', $c['driver']);
        $this->assertSame('utf8mb4', $c['charset']);
        $this->assertSame('utf8mb4_unicode_ci', $c['collation']);
        $this->assertTrue($c['strict']);
        $this->assertSame([PDO::ATTR_EMULATE_PREPARES => false], $c['options'], 'no SSL CA unless MYSQL_ATTR_SSL_CA is set');
        $this->assertSame(['driver', 'host', 'port', 'database', 'username', 'password', 'unix_socket', 'charset', 'collation',
            'prefix', 'prefix_indexes', 'strict', 'engine', 'options'], array_keys($c));

        // The .env.example values are the same defaults.
        $example = [];
        foreach (preg_split('/\R/', File::get(base_path('.env.example'))) as $line) {
            if (preg_match('/^(DB_REPORTS_(?:CHARSET|COLLATION|STRICT|EMULATE_PREPARES))=(.*)$/', $line, $m)) {
                $example[$m[1]] = $m[2];
            }
        }
        $this->assertSame(['DB_REPORTS_CHARSET' => 'utf8mb4', 'DB_REPORTS_COLLATION' => 'utf8mb4_unicode_ci',
            'DB_REPORTS_STRICT' => 'true', 'DB_REPORTS_EMULATE_PREPARES' => 'false'], $example);
        $this->assertSame($c, $this->quinos($example));
    }

    public function test_production_compatibility_values(): void
    {
        $c = $this->quinos(self::PRODUCTION);

        $this->assertSame('latin1', $c['charset']);
        $this->assertSame('latin1_swedish_ci', $c['collation']);
        $this->assertFalse($c['strict']);
        $this->assertSame([PDO::ATTR_EMULATE_PREPARES => true], $c['options']);

        // The documented production block in .env.example is exactly these values.
        $this->assertStringContainsString(implode("\n", array_map(fn ($k, $v) => "#   {$k}={$v}", array_keys(self::PRODUCTION), self::PRODUCTION)),
            str_replace("\r\n", "\n", File::get(base_path('.env.example'))));
    }

    public function test_value_forms(): void
    {
        // Charset without collation: the server's default collation for it (no COLLATE clause).
        $this->assertNull($this->quinos(['DB_REPORTS_CHARSET' => 'latin1'])['collation']);
        $this->assertNull($this->quinos(['DB_REPORTS_CHARSET' => 'latin1', 'DB_REPORTS_COLLATION' => ''])['collation']);
        $this->assertSame('utf8mb4_unicode_ci', $this->quinos(['DB_REPORTS_CHARSET' => 'UTF8MB4'])['collation']);

        // Empty charset falls back to the default.
        $empty = $this->quinos(['DB_REPORTS_CHARSET' => '', 'DB_REPORTS_COLLATION' => '']);
        $this->assertSame(['utf8mb4', 'utf8mb4_unicode_ci'], [$empty['charset'], $empty['collation']]);

        foreach (['false' => false, '0' => false, 'off' => false, 'true' => true, '1' => true, 'null' => null, '(null)' => null] as $raw => $want) {
            $this->assertSame($want, $this->quinos(['DB_REPORTS_STRICT' => $raw])['strict'], "DB_REPORTS_STRICT={$raw}");
        }
        foreach (['true' => true, '1' => true, 'on' => true, 'false' => false, '0' => false, '' => false] as $raw => $want) {
            $this->assertSame($want, $this->quinos(['DB_REPORTS_EMULATE_PREPARES' => $raw])['options'][PDO::ATTR_EMULATE_PREPARES],
                "DB_REPORTS_EMULATE_PREPARES={$raw}");
        }
    }

    public function test_optional_ssl_ca_is_kept_next_to_the_prepare_setting(): void
    {
        if (!extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('pdo_mysql is not loaded: the SSL option is left out by design.');
        }
        $ssl = PHP_VERSION_ID >= 80500 ? \Pdo\Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA;

        $c = $this->quinos(self::PRODUCTION + ['MYSQL_ATTR_SSL_CA' => '/certs/quinos-ca.pem']);
        $this->assertSame([$ssl => '/certs/quinos-ca.pem', PDO::ATTR_EMULATE_PREPARES => true], $c['options']);

        $c = $this->quinos(['MYSQL_ATTR_SSL_CA' => '/certs/dev-ca.pem']);
        $this->assertSame([$ssl => '/certs/dev-ca.pem', PDO::ATTR_EMULATE_PREPARES => false], $c['options']);
    }

    public function test_the_app_database_connection_ignores_the_quinos_settings(): void
    {
        $dev = $this->evaluate([]);
        $prod = $this->evaluate(self::PRODUCTION + ['MYSQL_ATTR_SSL_CA' => '/certs/quinos-ca.pem']);

        foreach (['mysql', 'mariadb', 'sqlite', 'pgsql', 'sqlsrv'] as $name) {
            if ($name === 'mysql' || $name === 'mariadb') {
                // Only their own MYSQL_ATTR_SSL_CA option may differ; charset/collation/strict never.
                unset($dev['connections'][$name]['options'], $prod['connections'][$name]['options']);
            }
            $this->assertSame($dev['connections'][$name], $prod['connections'][$name], "connection [{$name}]");
        }
        $this->assertTrue($prod['connections']['mysql']['strict']);
        $this->assertSame($dev['default'], $prod['default']);
    }

    // ------------------------------------------------------------------ what the connector sends

    /**
     * Connects through Laravel's real MySqlConnector, but to a recording PDO on in-memory SQLite.
     *
     * @return array{statements: list<string>, options: array}
     */
    private function connect(array $config, ?string $refuse = null): array
    {
        $log = (object) ['statements' => [], 'options' => []];
        $this->app->bind('db.connector.mysql', fn () => new RecordingMySqlConnector($log, $refuse));

        // Unroutable address: even if the binding were ignored, nothing real could answer.
        $config = ['host' => '192.0.2.1', 'port' => '1', 'database' => 'db_gundaling', 'username' => 'nobody', 'password' => ''] + $config;
        config(['database.connections.quinos_probe' => $config]);
        DB::purge('quinos_probe');
        try {
            DB::connection('quinos_probe')->getPdo();
        } finally {
            DB::purge('quinos_probe');
        }

        return ['statements' => $log->statements, 'options' => $log->options];
    }

    public function test_the_connector_sends_the_development_settings(): void
    {
        $r = $this->connect($this->quinos([]));

        $set = $r['statements'][1] ?? '';
        $this->assertSame('use `db_gundaling`;', $r['statements'][0]);
        $this->assertStringStartsWith("SET NAMES 'utf8mb4' COLLATE 'utf8mb4_unicode_ci', SESSION sql_mode='ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,", $set);
        $this->assertFalse($r['options'][PDO::ATTR_EMULATE_PREPARES]);
    }

    public function test_the_connector_sends_the_production_settings(): void
    {
        $r = $this->connect($this->quinos(self::PRODUCTION));

        $this->assertSame("SET NAMES 'latin1' COLLATE 'latin1_swedish_ci', SESSION sql_mode='NO_ENGINE_SUBSTITUTION';", $r['statements'][1]);
        $this->assertTrue($r['options'][PDO::ATTR_EMULATE_PREPARES]);

        // Without a collation: no COLLATE clause. With DB_REPORTS_STRICT=null: the server's sql_mode stays.
        $r = $this->connect($this->quinos(['DB_REPORTS_CHARSET' => 'latin1', 'DB_REPORTS_STRICT' => 'null']));
        $this->assertSame("SET NAMES 'latin1';", $r['statements'][1]);
    }

    public function test_mysql_5_0_refusing_the_defaults_is_reported_with_its_error_number(): void
    {
        config(['database.connections.reports_mysql' => ['driver' => 'mysql'] + $this->quinos([])]);
        $this->app->bind('db.connector.mysql', fn () => new RecordingMySqlConnector((object) ['statements' => [], 'options' => []], 'utf8mb4'));
        DB::purge('reports_mysql');
        try {
            $ping = (new ReportQueryProbe())->ping('reports_mysql');
        } finally {
            DB::purge('reports_mysql');
        }

        $this->assertFalse($ping['ok']);
        $this->assertSame('QueryException 42000 (MySQL 1115)', $ping['error'], 'class and codes only, no message or host');
    }

    // ------------------------------------------------------------------ php artisan config:cache

    /**
     * A disposable app skeleton: this project's bootstrap, config, routes and package manifest
     * (copied: the skeleton has no vendor/ to discover packages from); its own .env and caches.
     */
    private function skeleton(): string
    {
        $manifest = base_path('bootstrap/cache/packages.php');
        if (!is_file($manifest)) {
            $this->markTestSkipped('bootstrap/cache/packages.php is missing (run composer install).');
        }
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gfs-quinos-config-' . bin2hex(random_bytes(6));
        foreach (['bootstrap/cache', 'storage/framework/cache', 'storage/framework/views', 'storage/framework/sessions', 'storage/logs'] as $d) {
            File::ensureDirectoryExists("{$dir}/{$d}");
        }
        File::copy(base_path('bootstrap/app.php'), "{$dir}/bootstrap/app.php");
        File::copy(base_path('bootstrap/providers.php'), "{$dir}/bootstrap/providers.php");
        File::copy($manifest, "{$dir}/bootstrap/cache/packages.php");
        File::copyDirectory(config_path(), "{$dir}/config");
        File::copyDirectory(base_path('routes'), "{$dir}/routes");
        File::put("{$dir}/run.php", <<<'PHP'
            <?php
            // argv: project root, then "show" or an artisan command.
            define('LARAVEL_START', microtime(true));
            require $argv[1] . '/vendor/autoload.php';
            $app = require __DIR__ . '/bootstrap/app.php';
            if (($argv[2] ?? '') !== 'show') {
                exit($app->handleCommand(new Symfony\Component\Console\Input\ArgvInput(array_merge([$argv[0]], array_slice($argv, 2)))));
            }
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $c = config('database.connections.reports_mysql');
            echo json_encode(['cached' => $app->configurationIsCached(), 'charset' => $c['charset'], 'collation' => $c['collation'],
                'strict' => $c['strict'], 'emulate' => $c['options'][PDO::ATTR_EMULATE_PREPARES] ?? 'missing']);
            PHP);

        return $dir;
    }

    /** Runs the skeleton with ONLY the given variables in its environment (nothing inherited from this process). */
    private function runSkeleton(string $dir, array $args, array $env = []): array
    {
        $base = ['PATH' => (string) getenv('PATH')];
        foreach (['SystemRoot', 'WINDIR', 'TEMP', 'TMP', 'COMSPEC'] as $k) {
            if (getenv($k) !== false) {
                $base[$k] = getenv($k);
            }
        }
        $p = proc_open(array_merge([PHP_BINARY, "{$dir}/run.php", base_path()], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir, $base + $env);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($p), trim($out), trim($err)];
    }

    private function dotenv(array $quinos): string
    {
        $lines = [
            'APP_NAME="GFS Portal"', 'APP_ENV=production', 'APP_DEBUG=false', 'APP_KEY=base64:' . base64_encode(random_bytes(32)),
            'DB_CONNECTION=sqlite', 'DB_DATABASE=:memory:', 'CACHE_STORE=array', 'SESSION_DRIVER=array', 'LOG_CHANNEL=null',
            'PULSE_ENABLED=false', 'TELESCOPE_ENABLED=false', 'NIGHTWATCH_ENABLED=false',
            'DB_REPORTS_HOST=192.0.2.1', 'DB_REPORTS_DATABASE=db_gundaling', 'DB_REPORTS_USERNAME=nobody', 'DB_REPORTS_PASSWORD=',
        ];
        foreach ($quinos as $k => $v) {
            $lines[] = "{$k}={$v}";
        }

        return implode("\n", $lines) . "\n";
    }

    public function test_config_cache_keeps_the_values_of_each_environment(): void
    {
        $cases = [
            'development' => [[], ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'strict' => true, 'emulate' => false]],
            'production' => [self::PRODUCTION, ['charset' => 'latin1', 'collation' => 'latin1_swedish_ci', 'strict' => false, 'emulate' => true]],
        ];
        $dir = $this->skeleton();
        try {
            foreach ($cases as $name => [$vars, $want]) {
                File::put("{$dir}/.env", $this->dotenv($vars));
                [$code, $out, $err] = $this->runSkeleton($dir, ['config:cache']);
                $this->assertSame(0, $code, "{$name}: config:cache failed: {$out} {$err}");

                // The cached file holds plain values (no env() left) ...
                $file = "{$dir}/bootstrap/cache/config.php";
                $this->assertFileExists($file);
                $cached = (fn () => require $file)()['database']['connections']['reports_mysql'];
                $this->assertSame($want, ['charset' => $cached['charset'], 'collation' => $cached['collation'],
                    'strict' => $cached['strict'], 'emulate' => $cached['options'][PDO::ATTR_EMULATE_PREPARES]], "{$name}: cached file");

                // ... and wins over .env and the process environment once cached: the opposite
                // environment's values in both change nothing until the cache is rebuilt.
                $other = $name === 'production' ? ['DB_REPORTS_CHARSET' => 'utf8mb4', 'DB_REPORTS_COLLATION' => 'utf8mb4_unicode_ci',
                    'DB_REPORTS_STRICT' => 'true', 'DB_REPORTS_EMULATE_PREPARES' => 'false'] : self::PRODUCTION;
                File::put("{$dir}/.env", $this->dotenv($other));
                [$code, $out, $err] = $this->runSkeleton($dir, ['show'], $other);
                $this->assertSame(0, $code, "{$name}: boot from cache failed: {$err}");
                $this->assertSame(['cached' => true] + $want, json_decode($out, true), "{$name}: booted from the cache");
            }
        } finally {
            File::deleteDirectory($dir);
        }
        $this->assertDirectoryDoesNotExist($dir);
    }
}

/** MySqlConnector that records what it would send, on an in-memory SQLite PDO. */
class RecordingMySqlConnector extends MySqlConnector
{
    /** @param string|null $refuse a charset the simulated server rejects, as MySQL 5.0 rejects utf8mb4 */
    public function __construct(private object $log, private ?string $refuse = null)
    {
    }

    public function createConnection($dsn, array $config, array $options)
    {
        $this->log->options = $options;

        return new RecordingPdo($this->log, $this->refuse);
    }
}

class RecordingPdo extends PDO
{
    public function __construct(private object $log, private ?string $refuse)
    {
        parent::__construct('sqlite::memory:');
    }

    public function exec(string $statement): int|false
    {
        $this->log->statements[] = $statement;
        if ($this->refuse !== null && str_contains($statement, "NAMES '{$this->refuse}'")) {
            throw new UnknownCharsetException($this->refuse);
        }

        return 0;
    }
}

/** What pdo_mysql throws when MySQL 5.0 gets SET NAMES 'utf8mb4'. */
class UnknownCharsetException extends PDOException
{
    public function __construct(string $charset)
    {
        parent::__construct("SQLSTATE[42000]: Syntax error or access violation: 1115 Unknown character set: '{$charset}'");
        $this->code = '42000';
        $this->errorInfo = ['42000', 1115, "Unknown character set: '{$charset}'"];
    }
}
