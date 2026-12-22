<?php

namespace App\Services\Kitchen\Source;

use Illuminate\Database\ConnectionInterface;

/**
 * Decides whether the collector may read a Quinos connection at all.
 *
 *  - APP_ENV=production: refused unless KITCHEN_ALLOW_PRODUCTION_SOURCE=true (gates G1-G3).
 *  - Any other environment: the MySQL host must be in kitchen.collector.allowed_dev_source_hosts
 *    (the local copy on 127.0.0.1 by default), so a development .env can never poll production.
 *  - MySQL / MariaDB: the account must hold read-only grants only (SHOW GRANTS).
 *  - SQLite is accepted only outside production (synthetic fixtures in tests).
 *
 * Grant lines are never echoed: they can contain a password hash.
 */
final class SourceGuard
{
    /** Privileges that cannot change data or schema. */
    private const READ_ONLY_PRIVILEGES = ['SELECT', 'USAGE', 'SHOW VIEW', 'SHOW DATABASES', 'PROCESS', 'REPLICATION CLIENT'];

    /** @var array<string, true> */
    private array $verified = [];

    public function check(ConnectionInterface $db): void
    {
        $name = $db->getName();
        if (isset($this->verified[$name])) {
            return;
        }

        $production = app()->environment('production');
        if ($production && ! config('kitchen.collector.allow_production_source')) {
            throw new SourceRefusedException('production_source_not_allowed',
                'Refused: APP_ENV is production and KITCHEN_ALLOW_PRODUCTION_SOURCE is not set (gates G1-G3).');
        }

        $driver = $db->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            if (! $production) {
                $host = strtolower(trim((string) $db->getConfig('host')));
                $allowed = array_map(static fn ($h) => strtolower(trim((string) $h)),
                    (array) config('kitchen.collector.allowed_dev_source_hosts', []));
                if (! in_array($host, $allowed, true)) {
                    throw new SourceRefusedException('source_host_not_allowed',
                        'Refused: outside production the Quinos host must be the local copy (KITCHEN_ALLOWED_SOURCE_HOSTS).');
                }
            }
            if (config('kitchen.collector.require_select_only_grants', true)) {
                $this->assertReadOnlyGrants(new ReadOnlyQuery($db));
            }
        } elseif ($driver === 'sqlite') {
            if ($production) {
                throw new SourceRefusedException('unsupported_driver', 'Refused: SQLite is not a Quinos source in production.');
            }
        } else {
            throw new SourceRefusedException('unsupported_driver', "Refused: unsupported Quinos driver [$driver].");
        }

        $this->verified[$name] = true;
    }

    public function assertReadOnlyGrants(ReadOnlyQuery $q): void
    {
        $lines = array_map(static fn (array $row) => (string) (array_values($row)[0] ?? ''),
            $q->select('SHOW GRANTS FOR CURRENT_USER()'));

        $bad = self::writePrivileges($lines);
        if ($bad !== []) {
            throw new SourceRefusedException('source_account_not_read_only',
                'Refused: the Quinos account holds non-read-only privileges (' . implode(', ', $bad) . ').');
        }
    }

    /**
     * @param list<string> $grantLines SHOW GRANTS output
     * @return list<string> privilege names outside the read-only set
     */
    public static function writePrivileges(array $grantLines): array
    {
        $bad = [];
        foreach ($grantLines as $line) {
            if (preg_match('/\bWITH\s+GRANT\s+OPTION\b/i', $line)) {
                $bad[] = 'GRANT OPTION';
            }
            if (! preg_match('/^\s*GRANT\s+(.+?)\s+ON\s+/i', $line, $m)) {
                if (preg_match('/^\s*GRANT\s+/i', $line)) {
                    $bad[] = 'ROLE';  // GRANT role TO user: cannot be verified as read-only
                }
                continue;
            }
            foreach (preg_split('/\s*,\s*/', $m[1]) as $privilege) {
                $p = strtoupper(trim(preg_replace('/\s*\(.*\)$/', '', $privilege)));
                if (! in_array($p, self::READ_ONLY_PRIVILEGES, true)) {
                    $bad[] = $p;
                }
            }
        }

        return array_values(array_unique($bad));
    }
}
