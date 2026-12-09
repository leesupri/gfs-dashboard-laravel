<?php

/*
 * Rollback guard for the Quinos connection (reports_mysql). Read-only; used by
 * scripts/deploy-rollback.ps1 in a throw-away gfs_app container, before anything changes.
 *
 *   php scripts/lib/quinos-compat.php --target-b64=<base64 of the target commit's config/database.php>
 *                                     [--root=<project folder>]   (default: this checkout)
 *
 * It evaluates the TARGET config/database.php with the current .env and compares the
 * connection settings it gives reports_mysql with those of
 *   - the current config/database.php with the same .env (what a deployment would use), and
 *   - the running configuration cache (bootstrap/cache/config.php), when there is one.
 * The decision comes from evaluating the files, never from commit dates or version numbers.
 *
 * Output: one JSON line. Exit 0 = compatible, 3 = incompatible, 4 = cannot be established.
 * Only the compatibility settings are printed: never host, user, password or other values.
 */

const SETTINGS = ['charset', 'collation', 'strict', 'emulate_prepares', 'modes', 'timezone', 'isolation_level'];

// The development defaults (MySQL 5.5.3+ / MariaDB with utf8mb4). Anything else is a legacy
// compatibility setup, such as production Quinos on MySQL 5.0 with latin1.
const DEFAULTS = ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'strict' => true, 'emulate_prepares' => false,
    'modes' => null, 'timezone' => null, 'isolation_level' => null];

ini_set('display_errors', 'stderr');

$result = ['verdict' => 'unknown', 'reason' => '', 'legacy' => null, 'current' => null, 'target' => null, 'running' => null, 'differences' => []];

/** reports_mysql settings as Laravel's MySqlConnector applies them (missing and null are the same). */
function gfs_normalize(mixed $c, string $label): array
{
    if (!is_array($c)) {
        throw new RuntimeException("{$label} has no reports_mysql connection.");
    }
    $lower = fn ($v) => $v === null || $v === '' ? null : strtolower((string) $v);
    $strict = $c['strict'] ?? null;
    $options = is_array($c['options'] ?? null) ? $c['options'] : [];

    return [
        'charset' => $lower($c['charset'] ?? null),
        'collation' => $lower($c['collation'] ?? null),
        'strict' => $strict === null ? null : (bool) $strict,
        // Laravel's own default is false when the option is not set.
        'emulate_prepares' => (bool) ($options[PDO::ATTR_EMULATE_PREPARES] ?? false),
        'modes' => isset($c['modes']) ? implode(',', (array) $c['modes']) : null,
        'timezone' => isset($c['timezone']) ? (string) $c['timezone'] : null,
        'isolation_level' => isset($c['isolation_level']) ? (string) $c['isolation_level'] : null,
    ];
}

function gfs_describe(?array $s): ?string
{
    if ($s === null) {
        return null;
    }
    $parts = [
        'charset ' . ($s['charset'] ?? 'not set'),
        'collation ' . ($s['collation'] ?? 'server default'),
        'strict sql_mode ' . ($s['strict'] === null ? 'server default' : ($s['strict'] ? 'on' : 'off')),
        'emulated prepares ' . ($s['emulate_prepares'] ? 'on' : 'off'),
    ];
    foreach (['modes' => 'sql_mode', 'timezone' => 'time_zone', 'isolation_level' => 'isolation level'] as $k => $label) {
        if ($s[$k] !== null) {
            $parts[] = "{$label} {$s[$k]}";
        }
    }

    return implode(', ', $parts);
}

function gfs_value(mixed $v): string
{
    return match (true) {
        $v === null => 'not set',
        is_bool($v) => $v ? 'on' : 'off',
        default => (string) $v,
    };
}

/** Evaluates a config/database.php source in its own scope and returns its reports_mysql settings. */
function gfs_evaluate(string $source, string $label): array
{
    try {
        $config = (static function (string $__source) {
            return eval('?>' . $__source);
        })($source);
    } catch (Throwable $e) {
        throw new RuntimeException("{$label} could not be evaluated (" . get_class($e) . ' on line ' . $e->getLine() . ').');
    }

    return gfs_normalize($config['connections']['reports_mysql'] ?? null, $label);
}

$code = 4;
try {
    $args = [];
    foreach (array_slice($argv, 1) as $a) {
        if (preg_match('/^--(target-b64|root)=(.*)$/s', $a, $m)) {
            $args[$m[1]] = $m[2];
        }
    }
    $root = rtrim($args['root'] ?? dirname(__DIR__, 2), '/\\');

    $target = base64_decode($args['target-b64'] ?? '', true);
    if ($target === false || trim($target) === '') {
        throw new RuntimeException('No target config/database.php was given.');
    }
    if (!is_file("{$root}/config/database.php")) {
        throw new RuntimeException('The current config/database.php is missing.');
    }

    require dirname(__DIR__, 2) . '/vendor/autoload.php';

    // A bare application (nothing booted, no provider, no database connection), so config files
    // can use env(), database_path() and the other helpers exactly as Laravel does.
    $app = new Illuminate\Foundation\Application($root);

    // The same .env Laravel would load (LoadEnvironmentVariables); real environment variables win.
    $envFile = '.env';
    $appEnv = Illuminate\Support\Env::get('APP_ENV');
    if (is_string($appEnv) && $appEnv !== '' && is_file("{$root}/.env.{$appEnv}")) {
        $envFile = ".env.{$appEnv}";
    }
    if (!is_file("{$root}/{$envFile}")) {
        throw new RuntimeException("{$envFile} is missing, so the settings the rollback would use are unknown.");
    }
    Dotenv\Dotenv::create(Illuminate\Support\Env::getRepository(), $root, $envFile)->load();

    $current = gfs_evaluate((string) file_get_contents("{$root}/config/database.php"), 'The current config/database.php');
    $result['current'] = gfs_describe($current);

    $cache = $app->getCachedConfigPath();
    $running = null;
    if (is_file($cache)) {
        try {
            $cached = (static fn (string $__file) => require $__file)($cache);
        } catch (Throwable $e) {
            throw new RuntimeException('The running configuration cache could not be read (' . get_class($e) . ').');
        }
        $running = gfs_normalize($cached['database']['connections']['reports_mysql'] ?? null, 'The running configuration cache');
        $result['running'] = gfs_describe($running);
    }

    $targetSettings = gfs_evaluate($target, "The target commit's config/database.php");
    $result['target'] = gfs_describe($targetSettings);

    // What production needs: the running settings when cached (they work today), else what .env gives.
    $required = $running ?? $current;
    $result['legacy'] = $required !== DEFAULTS;

    if ($running !== null && $running !== $current) {
        $result['reason'] = 'The running configuration cache and .env give different Quinos settings (was .env edited without -ConfigOnly?). '
            . 'Which ones are right cannot be decided here.';
        foreach (SETTINGS as $k) {
            if ($running[$k] !== $current[$k]) {
                $result['differences'][] = "{$k}: running " . gfs_value($running[$k]) . ', .env gives ' . gfs_value($current[$k]);
            }
        }
    } else {
        foreach (SETTINGS as $k) {
            if ($targetSettings[$k] !== $required[$k]) {
                $result['differences'][] = "{$k}: now " . gfs_value($required[$k]) . ', target ' . gfs_value($targetSettings[$k]);
            }
        }
        if ($result['differences'] === []) {
            $result['verdict'] = 'compatible';
            $result['reason'] = 'The target gives reports_mysql the same connection settings as now.';
            $code = 0;
        } else {
            $result['verdict'] = 'incompatible';
            $result['reason'] = 'The target would connect to Quinos with different settings than now.';
            $code = 3;
        }
    }
} catch (Throwable $e) {
    $result['verdict'] = 'unknown';
    $result['reason'] = $e instanceof RuntimeException ? $e->getMessage() : 'The check failed (' . get_class($e) . ').';
    $code = 4;
}

echo json_encode($result, JSON_UNESCAPED_SLASHES), PHP_EOL;
exit($code);
