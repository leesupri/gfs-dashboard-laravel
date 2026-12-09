<?php

namespace App\Services\Reports;

use Illuminate\Foundation\Application;
use Throwable;

/**
 * Facts about the running PHP / Laravel process, for System Health and the preflight check.
 *
 * Every value is measured in, or read by, THIS process only. A web request reports its own
 * PHP-FPM worker; `php artisan …` reports its own CLI process. Nothing here measures the host,
 * Docker Desktop or another container, and nothing is estimated. Values that cannot be read
 * are null ("not available"), never guessed.
 *
 * No secret is returned: no environment values, keys, passwords or connection details.
 */
class ReportCacheRuntime
{
    public function __construct(private ?Application $app = null)
    {
        $this->app ??= app();
    }

    /** Laravel application status. */
    public function app(): array
    {
        return [
            'laravel'       => $this->app->version(),
            'php'           => PHP_VERSION,
            'sapi'          => PHP_SAPI,
            'environment'   => $this->app->environment(),
            'debug'         => (bool) config('app.debug'),
            'maintenance'   => $this->safe(fn () => $this->app->isDownForMaintenance(), null),
            'config_cached' => $this->app->configurationIsCached(),
            'routes_cached' => $this->app->routesAreCached(),
            'timezone'      => (string) config('app.timezone'),
            'key_set'       => (string) config('app.key') !== '', // presence only
        ];
    }

    /**
     * Memory of THIS PHP process (scope: one FPM worker for a web request, one CLI process for
     * artisan). Bytes; limit as configured (-1 = unlimited).
     */
    public function memory(): array
    {
        return [
            'scope'      => PHP_SAPI === 'cli' ? 'this artisan (CLI) process' : 'this web request (one PHP-FPM worker)',
            'current'    => memory_get_usage(true),
            'peak'       => memory_get_peak_usage(true),
            'limit'      => $this->bytes((string) ini_get('memory_limit')),
            'limit_text' => (string) ini_get('memory_limit'),
        ];
    }

    /**
     * OPcache shared memory as reported by OPcache in this process (for a web request: the
     * PHP-FPM pool's shared segment of this container). Null when OPcache is off or unavailable.
     */
    public function opcache(): ?array
    {
        if (!function_exists('opcache_get_status')) {
            return null;
        }
        $st = $this->safe(fn () => @opcache_get_status(false), false);
        if (!is_array($st) || empty($st['opcache_enabled'])) {
            return null;
        }
        $mem = $st['memory_usage'] ?? [];

        return [
            'used'       => (int) ($mem['used_memory'] ?? 0),
            'free'       => (int) ($mem['free_memory'] ?? 0),
            'wasted'     => (int) ($mem['wasted_memory'] ?? 0),
            'configured' => $this->bytes((string) ini_get('opcache.memory_consumption') . 'M'),
            'scripts'    => (int) ($st['opcache_statistics']['num_cached_scripts'] ?? 0),
        ];
    }

    /**
     * OPcache settings as configured for this PHP installation (read from the ini, so they are
     * known even when OPcache is off for the command line). In the gfs_app / gfs_scheduler image
     * the CLI and PHP-FPM read the same ini files (docker/php/opcache.ini) and the same container
     * environment, so a CLI check shows what the web workers use. Null when OPcache is not loaded.
     */
    public function opcacheSettings(): ?array
    {
        $validate = ini_get('opcache.validate_timestamps');
        if ($validate === false) {
            return null;
        }

        return [
            'enable'              => (bool) ini_get('opcache.enable'),
            'enable_cli'          => (bool) ini_get('opcache.enable_cli'),
            'validate_timestamps' => (bool) $validate,
            'revalidate_freq'     => (int) ini_get('opcache.revalidate_freq'),
            'memory_mb'           => (int) ini_get('opcache.memory_consumption'),
        ];
    }

    /**
     * Laravel's compiled caches in bootstrap/cache. In Docker this folder is part of the bind
     * mount, so gfs_app and gfs_scheduler share one set of files.
     *
     *  - config_matches_install: false when the configuration cache was built in another place
     *    (for example by `php artisan` on the Windows host: its paths do not exist in the
     *    containers). Null when the configuration is not cached.
     *  - env_newer: true when .env was saved after the configuration was cached, so the change
     *    is not active yet. Null when unknown.
     */
    public function laravelCaches(): array
    {
        $config = $this->app->configurationIsCached();
        $matches = null;
        $envNewer = null;
        if ($config) {
            $built = rtrim(str_replace('\\', '/', (string) config('view.compiled')), '/');
            $here = $this->app->storagePath('framework/views');
            $here = rtrim(str_replace('\\', '/', realpath($here) ?: $here), '/');
            $matches = $built === '' ? null : $built === $here;

            $cfgTime = $this->safe(fn () => @filemtime($this->app->getCachedConfigPath()), false);
            $env = $this->app->environmentFilePath();
            $envTime = is_file($env) ? $this->safe(fn () => @filemtime($env), false) : false;
            $envNewer = $cfgTime && $envTime ? $envTime > $cfgTime : null;
        }

        return [
            'config'                 => $config,
            'routes'                 => $this->app->routesAreCached(),
            'config_matches_install' => $matches,
            'env_newer'              => $envNewer,
        ];
    }

    /**
     * PHP-FPM pool limits read from the pool configuration files of this container
     * (/usr/local/etc/php-fpm.d/*.conf, later files win, as FPM reads them). Null outside the
     * official PHP-FPM image (e.g. on a developer PC). Environment placeholders such as
     * ${PHP_FPM_MAX_CHILDREN:-5} are resolved from this process's environment.
     */
    public function fpmPool(string $dir = '/usr/local/etc/php-fpm.d'): ?array
    {
        $files = is_dir($dir) ? $this->safe(fn () => glob($dir . '/*.conf'), []) : [];
        if (!$files) {
            return null;
        }
        sort($files);
        $out = ['pm' => null, 'max_children' => null, 'max_requests' => null, 'memory_limit' => null, 'source' => []];
        foreach ($files as $file) {
            $text = $this->safe(fn () => is_readable($file) ? file_get_contents($file) : null, null);
            if (!is_string($text)) {
                continue;
            }
            foreach (['pm' => 'pm', 'max_children' => 'pm.max_children', 'max_requests' => 'pm.max_requests', 'memory_limit' => 'php_admin_value[memory_limit]'] as $k => $directive) {
                if (preg_match('/^\s*' . preg_quote($directive, '/') . '\s*=\s*(.+?)\s*$/m', $text, $m)) {
                    $out[$k] = $this->resolveEnv($m[1]);
                    $out['source'][$k] = basename($file);
                }
            }
        }

        return $out;
    }

    /**
     * Worst-case PHP memory of the web pool, from the configured limits only (not a
     * measurement): max_children × memory_limit, and the same for requests that raise their
     * own limit (Excel exports raise it to 1024M for that request). Null when unknown.
     */
    public function poolWorstCase(?array $pool, int $exportLimit = 1073741824): ?array
    {
        $children = (int) ($pool['max_children'] ?? 0);
        $limit    = !empty($pool['memory_limit'])
            ? $this->bytes((string) $pool['memory_limit'])
            : $this->bytes((string) ini_get('memory_limit')); // web request: the pool's own limit
        if ($children < 1 || $limit < 1) {
            return null;
        }

        return [
            'max_children'        => $children,
            'per_worker_limit'    => $limit,
            'normal_worst_case'   => $children * $limit,
            'exports_worst_case'  => $children * max($limit, $exportLimit),
        ];
    }

    public function bytes(string $v): int
    {
        $v = trim($v);
        if ($v === '' || $v === '-1') {
            return -1;
        }
        $n = (float) $v;

        return (int) match (strtoupper(substr($v, -1))) {
            'G'     => $n * 1073741824,
            'M'     => $n * 1048576,
            'K'     => $n * 1024,
            default => $n,
        };
    }

    private function resolveEnv(string $value): string
    {
        $value = trim($value, " \t\"'");

        return (string) preg_replace_callback('/\$\{([A-Z0-9_]+)(?::-([^}]*))?\}/i', function ($m) {
            $env = getenv($m[1]);

            return $env !== false && $env !== '' ? $env : ($m[2] ?? '');
        }, $value);
    }

    private function safe(callable $fn, mixed $fallback): mixed
    {
        try {
            return $fn();
        } catch (Throwable) {
            return $fallback;
        }
    }
}
