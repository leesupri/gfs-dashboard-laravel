<?php

namespace App\Services\Kitchen\Collector;

use App\Services\Kitchen\Source\SourceRefusedException;
use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

/**
 * Maps a failed cycle to a short code and a fixed message. The message never carries SQL,
 * bindings, host names, credentials or a stack trace.
 */
final class FailureClassifier
{
    public const CONNECTION_CODES = ['connection_refused', 'connection_timeout', 'host_unknown', 'connection_lost', 'auth_failed'];

    private const MESSAGES = [
        'source_refused' => 'The collector refused the Quinos source (see the refusal code).',
        'connection_refused' => 'Quinos database refused the connection.',
        'connection_timeout' => 'Quinos database did not answer in time.',
        'host_unknown' => 'Quinos database host could not be resolved.',
        'connection_lost' => 'Connection to the Quinos database was lost.',
        'auth_failed' => 'Quinos database rejected the read-only account.',
        'lock_wait' => 'A query waited too long for a lock.',
        'query_error' => 'A Quinos query failed.',
        'app_db_error' => 'The application database failed while saving the cycle.',
        'internal_error' => 'The collector failed unexpectedly.',
    ];

    public function classify(Throwable $e): string
    {
        if ($e instanceof SourceRefusedException) {
            return 'source_refused';
        }
        if ($e instanceof QueryException && $e->getConnectionName() === (string) config('kitchen.app_connection')) {
            return 'app_db_error';
        }
        if (! $e instanceof QueryException && ! $e instanceof PDOException) {
            return 'internal_error';
        }

        $m = $e->getMessage();
        $driverCode = (int) ($e instanceof PDOException ? ($e->errorInfo[1] ?? 0) : ($e->errorInfo[1] ?? 0));

        return match (true) {
            $driverCode === 1045 || str_contains($m, '[1045]') || stripos($m, 'Access denied') !== false => 'auth_failed',
            $driverCode === 2005 || str_contains($m, '[2005]') || stripos($m, 'getaddrinfo') !== false
                || stripos($m, 'php_network_getaddresses') !== false || stripos($m, 'Unknown MySQL server host') !== false => 'host_unknown',
            stripos($m, 'timed out') !== false || stripos($m, 'timeout') !== false => 'connection_timeout',
            $driverCode === 2002 || str_contains($m, '[2002]') || stripos($m, 'Connection refused') !== false
                || stripos($m, 'actively refused') !== false => 'connection_refused',
            in_array($driverCode, [2006, 2013], true) || stripos($m, 'gone away') !== false
                || stripos($m, 'Lost connection') !== false => 'connection_lost',
            in_array($driverCode, [1205, 1213], true) => 'lock_wait',
            default => 'query_error',
        };
    }

    public function message(string $code): string
    {
        return self::MESSAGES[$code] ?? self::MESSAGES['internal_error'];
    }

    public static function isConnectionFailure(string $code): bool
    {
        return in_array($code, self::CONNECTION_CODES, true);
    }
}
