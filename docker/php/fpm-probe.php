<?php

/**
 * Asks the RUNNING PHP-FPM of gfs_app (not the command-line PHP) about OPcache, file access and,
 * on request, warms OPcache up. Used by scripts\deploy-update.ps1, deploy-rollback.ps1 and
 * deploy-preflight.ps1; see docs/opcache-deployment.md.
 *
 *   docker compose exec -T gfs_app php docker/php/fpm-probe.php [--warm] [--started-after=EPOCH]
 *
 * Two modes in one file:
 *  - command line (client): sends one FastCGI request to 127.0.0.1:9000 (the pool nginx uses),
 *    with this file as the script, and prints JSON {checks, fpm}. Exit 0 = no FAIL, 1 = a FAIL,
 *    2 = PHP-FPM not reachable.
 *  - inside PHP-FPM (server): runs as a pool worker (the real runtime user, the real ini files,
 *    the pool's shared OPcache) and returns JSON. Only for requests carrying the GFS_FPM_PROBE
 *    parameter, which nginx never sends; nginx cannot reach this file anyway (it only has public/).
 *
 * Read-only, except: the file-access test writes and deletes one empty file per folder, and
 * --warm compiles PHP files into OPcache (memory only). No secret, setting value of the app,
 * database or Laravel boot is involved.
 */

if (!function_exists('gfs_probe_collect')) {

    /** Folders the PHP-FPM workers must be able to write (relative to the project root). */
    function gfs_probe_writable_dirs(): array
    {
        return ['storage/framework/views', 'storage/framework', 'storage/logs', 'storage/app', 'bootstrap/cache'];
    }

    /** Folders compiled by the warm-up: the code every request needs first. */
    function gfs_probe_warm_dirs(): array
    {
        return ['bootstrap', 'config', 'routes', 'app', 'storage/framework/views', 'vendor/composer', 'vendor/laravel/framework/src'];
    }

    /** Facts gathered inside the PHP process that serves requests (server mode). */
    function gfs_probe_collect(string $root, bool $warm, int $warmSeconds): array
    {
        $user = null;
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $pw = @posix_getpwuid(posix_geteuid());
            $user = is_array($pw) ? $pw['name'] : (string) posix_geteuid();
        } else {
            $user = (string) (getenv('USERNAME') ?: get_current_user());
        }

        $files = array_values(array_filter(array_merge(
            [php_ini_loaded_file() ?: ''],
            array_map('trim', explode(',', (string) php_ini_scanned_files()))
        )));
        $setsValidate = [];
        foreach ($files as $f) {
            $text = @file_get_contents($f);
            if (is_string($text) && preg_match('/^\s*opcache\.validate_timestamps\s*=/mi', $text)) {
                $setsValidate[] = str_replace('\\', '/', $f);
            }
        }

        $access = ['write' => [], 'read' => []];
        foreach (gfs_probe_writable_dirs() as $rel) {
            $dir = $root . '/' . $rel;
            $probe = $dir . '/.gfs-fpm-probe-' . bin2hex(random_bytes(4));
            $ok = is_dir($dir) && @file_put_contents($probe, '') !== false;
            if ($ok) {
                $ok = @unlink($probe);
            }
            $access['write'][$rel] = $ok;
        }
        foreach (['bootstrap/cache/config.php', 'bootstrap/cache/routes-v7.php'] as $rel) {
            if (is_file($root . '/' . $rel)) {
                $access['read'][$rel] = is_readable($root . '/' . $rel) && @file_get_contents($root . '/' . $rel, false, null, 0, 16) !== false;
            }
        }

        $warmResult = $warm ? gfs_probe_warm($root, $warmSeconds) : null;
        $status = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
        $stats = is_array($status) ? ($status['opcache_statistics'] ?? []) : [];
        $mem = is_array($status) ? ($status['memory_usage'] ?? []) : [];

        return [
            'sapi'    => PHP_SAPI,
            'php'     => PHP_VERSION,
            'user'    => $user,
            'now'     => time(),
            'ini'     => [
                'enable'              => (bool) ini_get('opcache.enable'),
                'validate_timestamps' => (bool) ini_get('opcache.validate_timestamps'),
                'revalidate_freq'     => (int) ini_get('opcache.revalidate_freq'),
                'memory_consumption'  => (int) ini_get('opcache.memory_consumption'),
            ],
            'ini_files'          => array_map(fn ($f) => str_replace('\\', '/', $f), $files),
            'sets_validate'      => $setsValidate,
            'opcache'            => is_array($status) ? [
                'enabled'    => (bool) ($status['opcache_enabled'] ?? false),
                'start_time' => (int) ($stats['start_time'] ?? 0),
                'scripts'    => (int) ($stats['num_cached_scripts'] ?? 0),
                'used_mb'    => round(($mem['used_memory'] ?? 0) / 1048576, 1),
                'free_mb'    => round(($mem['free_memory'] ?? 0) / 1048576, 1),
                'restarts'   => (int) (($stats['oom_restarts'] ?? 0) + ($stats['hash_restarts'] ?? 0) + ($stats['manual_restarts'] ?? 0)),
            ] : null,
            'access' => $access,
            'warm'   => $warmResult,
        ];
    }

    /** Compiles the first-needed PHP files into this pool's OPcache, within a time and memory budget. */
    function gfs_probe_warm(string $root, int $seconds): array
    {
        $r = ['compiled' => 0, 'cached' => 0, 'failed' => 0, 'seconds' => 0.0, 'stopped' => null];
        if (!function_exists('opcache_compile_file') || !function_exists('opcache_is_script_cached')) {
            $r['stopped'] = 'opcache unavailable';

            return $r;
        }
        @set_time_limit($seconds + 60);
        $start = microtime(true);
        $n = 0;
        foreach (gfs_probe_warm_dirs() as $rel) {
            $dir = $root . '/' . $rel;
            if (!is_dir($dir)) {
                continue;
            }
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                if (microtime(true) - $start > $seconds) {
                    $r['stopped'] = 'time budget';
                    break 2;
                }
                if (++$n % 200 === 0) {
                    $st = @opcache_get_status(false);
                    if (is_array($st) && ($st['memory_usage']['free_memory'] ?? PHP_INT_MAX) < 32 * 1048576) {
                        $r['stopped'] = 'less than 32 MB OPcache left';
                        break 2;
                    }
                }
                $path = $file->getPathname();
                if (@opcache_is_script_cached($path)) {
                    $r['cached']++;
                    continue;
                }
                try {
                    @opcache_compile_file($path) ? $r['compiled']++ : $r['failed']++;
                } catch (Throwable) {
                    $r['failed']++;
                }
            }
        }
        $r['seconds'] = round(microtime(true) - $start, 1);

        return $r;
    }

    /**
     * Turns the facts into PASS / WARN / FAIL checks. "blocking" checks stop a deployment before
     * the site is opened again: PHP-FPM unreachable or not restarted, or files it cannot use.
     *
     * @param array{expect_sapi?: string, expect_ini?: string, env_value?: string|false|null, started_after?: int|null} $opt
     */
    function gfs_probe_checks(?array $d, array $opt): array
    {
        $c = [];
        $add = function (string $check, string $status, string $detail, bool $blocking = false) use (&$c) {
            $c[] = ['check' => $check, 'status' => $status, 'detail' => $detail, 'blocking' => $blocking && $status === 'FAIL'];
        };
        $expectSapi = $opt['expect_sapi'] ?? 'fpm-fcgi';
        if ($d === null || ($d['sapi'] ?? null) !== $expectSapi) {
            $add('PHP-FPM reached', 'FAIL', $d === null ? 'No answer from PHP-FPM (127.0.0.1:9000 in gfs_app).' : "Answered by SAPI {$d['sapi']}, expected {$expectSapi}.", true);

            return $c;
        }
        $add('PHP-FPM reached', 'PASS', "PHP {$d['php']}, workers run as {$d['user']}.");

        $o = $d['opcache'];
        $mem = $d['ini']['memory_consumption'];
        if (!$o || !$o['enabled']) {
            $add('OPcache in PHP-FPM', 'FAIL', 'OPcache is not active in the PHP-FPM workers.');
        } else {
            $add('OPcache in PHP-FPM', $mem === 256 ? 'PASS' : 'WARN', "{$mem} MB configured (expected 256), {$o['scripts']} scripts cached, {$o['used_mb']} MB used, {$o['free_mb']} MB free"
                . ($o['restarts'] ? ", {$o['restarts']} OPcache restart(s) since start" : '') . '.');
        }

        $env = $opt['env_value'] ?? null;
        if (!$d['ini']['validate_timestamps']) {
            $add('OPcache file checks in PHP-FPM', 'PASS', 'opcache.validate_timestamps=0 in the running workers: changed PHP files need a PHP-FPM restart.');
        } elseif ((string) $env === '1') {
            $add('OPcache file checks in PHP-FPM', 'WARN', "Timestamp validation on because PHP_OPCACHE_VALIDATE_TIMESTAMPS=1 (development setting; every {$d['ini']['revalidate_freq']} s).");
        } else {
            $add('OPcache file checks in PHP-FPM', 'FAIL', 'Timestamp validation is ON in the running workers although PHP_OPCACHE_VALIDATE_TIMESTAMPS is not 1: the image does not use docker/php/opcache.ini, or something overrides it.');
        }

        $expectIni = str_replace('\\', '/', $opt['expect_ini'] ?? '/usr/local/etc/php/conf.d/opcache.ini');
        $sets = $d['sets_validate'];
        if ($sets === [$expectIni]) {
            $add('OPcache ini source in PHP-FPM', 'PASS', 'Only ' . basename($expectIni) . ' sets opcache.validate_timestamps (' . count($d['ini_files']) . ' ini files loaded).');
        } else {
            $add('OPcache ini source in PHP-FPM', 'FAIL', $sets
                ? 'opcache.validate_timestamps is set by: ' . implode(', ', array_map('basename', $sets)) . ' (expected only ' . basename($expectIni) . '). Remove the extra file (for example a benchmark override) and recreate gfs_app.'
                : 'No loaded ini file sets opcache.validate_timestamps: docker/php/opcache.ini is not in the image.');
        }

        if (!empty($opt['started_after'])) {
            $started = $o['start_time'] ?? 0;
            $add('PHP-FPM restarted after the switch', $started >= $opt['started_after'] ? 'PASS' : 'FAIL', $started >= $opt['started_after']
                ? 'OPcache started ' . max(0, $d['now'] - $started) . ' s ago, after the new code and caches were written.'
                : 'OPcache started BEFORE the new code and caches were written: old PHP-FPM workers are still serving.', true);
        }

        $bad = array_merge(
            array_map(fn ($p) => "write {$p}", array_keys(array_filter($d['access']['write'], fn ($ok) => !$ok))),
            array_map(fn ($p) => "read {$p}", array_keys(array_filter($d['access']['read'], fn ($ok) => !$ok)))
        );
        $add('Runtime user file access', $bad ? 'FAIL' : 'PASS', $bad
            ? "PHP-FPM user {$d['user']} cannot " . implode(', ', $bad) . '.'
            : "PHP-FPM user {$d['user']} can write " . implode(', ', array_keys($d['access']['write']))
                . ($d['access']['read'] ? ' and read ' . implode(', ', array_keys($d['access']['read'])) : '') . '.', true);

        if ($d['warm'] !== null) {
            $w = $d['warm'];
            $add('OPcache warm-up', $w['stopped'] || $w['failed'] ? 'WARN' : 'PASS', sprintf('%d files compiled, %d already cached, %d failed in %.1f s%s.',
                $w['compiled'], $w['cached'], $w['failed'], $w['seconds'], $w['stopped'] ? " (stopped: {$w['stopped']})" : ''));
        }

        return $c;
    }

    function gfs_fcgi_len(int $n): string
    {
        return $n < 128 ? chr($n) : pack('N', $n | 0x80000000);
    }

    /** One FastCGI request; returns [headers, body]. */
    function gfs_fcgi_request(string $host, int $port, array $params, int $timeout): array
    {
        $s = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 5);
        if (!$s) {
            throw new RuntimeException("cannot connect to {$host}:{$port} ({$errstr})");
        }
        stream_set_timeout($s, $timeout);
        $rec = fn (int $type, string $content) => pack('CCnnCx', 1, $type, 1, strlen($content), 0) . $content;
        $p = '';
        foreach ($params as $k => $v) {
            $p .= gfs_fcgi_len(strlen($k)) . gfs_fcgi_len(strlen((string) $v)) . $k . $v;
        }
        fwrite($s, $rec(1, pack('nCx5', 1, 0)) . $rec(4, $p) . $rec(4, '') . $rec(5, ''));

        $read = function (int $len) use ($s): string {
            $buf = '';
            while (strlen($buf) < $len) {
                $chunk = fread($s, $len - strlen($buf));
                if ($chunk === '' || $chunk === false) {
                    $meta = stream_get_meta_data($s);
                    throw new RuntimeException($meta['timed_out'] ? 'PHP-FPM did not answer in time' : 'PHP-FPM closed the connection');
                }
                $buf .= $chunk;
            }

            return $buf;
        };
        $out = '';
        while (true) {
            $h = unpack('Cv/Ctype/nid/nlen/Cpad/Cres', $read(8));
            $content = $h['len'] ? $read($h['len']) : '';
            if ($h['pad']) {
                $read($h['pad']);
            }
            if ($h['type'] === 6) {
                $out .= $content;
            } elseif ($h['type'] === 3) {
                break;
            }
        }
        fclose($s);
        $parts = preg_split("/\r?\n\r?\n/", $out, 2);

        return [$parts[0] ?? '', $parts[1] ?? ''];
    }
}

if (defined('GFS_FPM_PROBE_LIBRARY')) {
    return;
}

$root = dirname(__DIR__, 2);

// ------------------------------------------------------------------ server mode (inside PHP-FPM)
if (PHP_SAPI !== 'cli') {
    if (($_SERVER['GFS_FPM_PROBE'] ?? '') !== '1') {
        http_response_code(404);
        exit;
    }
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $warm = ($_GET['warm'] ?? '') === '1';
    echo json_encode(gfs_probe_collect($root, $warm, max(10, min(600, (int) ($_GET['seconds'] ?? 120)))));
    exit;
}

// ------------------------------------------------------------------ client mode (command line)
$o = getopt('', ['host:', 'port:', 'script:', 'warm', 'seconds:', 'started-after:', 'expect-sapi:', 'expect-ini:']);
$script = $o['script'] ?? (realpath(__FILE__) ?: __FILE__);
$query = http_build_query(['warm' => isset($o['warm']) ? '1' : '0', 'seconds' => (int) ($o['seconds'] ?? 120)]);
$d = null;
$error = null;
try {
    [, $body] = gfs_fcgi_request($o['host'] ?? '127.0.0.1', (int) ($o['port'] ?? 9000), [
        'GATEWAY_INTERFACE' => 'CGI/1.1', 'SERVER_PROTOCOL' => 'HTTP/1.1', 'REQUEST_METHOD' => 'GET',
        'SCRIPT_FILENAME' => $script, 'SCRIPT_NAME' => '/fpm-probe.php', 'REQUEST_URI' => '/fpm-probe.php?' . $query,
        'QUERY_STRING' => $query, 'DOCUMENT_ROOT' => dirname($script), 'SERVER_NAME' => 'localhost', 'SERVER_PORT' => '80',
        'REMOTE_ADDR' => '127.0.0.1', 'REDIRECT_STATUS' => '200', 'CONTENT_LENGTH' => '0', 'GFS_FPM_PROBE' => '1',
    ], (int) ($o['seconds'] ?? 120) + 120);
    $d = json_decode($body, true);
    if (!is_array($d)) {
        $error = 'unexpected answer from PHP-FPM';
        $d = null;
    }
} catch (Throwable $e) {
    $error = $e->getMessage();
}

$checks = gfs_probe_checks($d, [
    'expect_sapi'   => $o['expect-sapi'] ?? 'fpm-fcgi',
    'expect_ini'    => $o['expect-ini'] ?? '/usr/local/etc/php/conf.d/opcache.ini',
    'env_value'     => getenv('PHP_OPCACHE_VALIDATE_TIMESTAMPS'),
    'started_after' => isset($o['started-after']) ? (int) $o['started-after'] : null,
]);
if ($error !== null) {
    $checks[0]['detail'] .= ' ' . $error . '.';
}
echo json_encode(['checks' => $checks, 'fpm' => $d]), PHP_EOL;
exit($d === null ? 2 : (in_array('FAIL', array_column($checks, 'status'), true) ? 1 : 0));
