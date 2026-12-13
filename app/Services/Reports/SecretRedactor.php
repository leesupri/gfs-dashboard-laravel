<?php

namespace App\Services\Reports;

/**
 * Removes secret values from text that is printed or stored for operators (preflight output,
 * monitoring JSON, logs). It knows the secrets the application itself holds — APP_KEY and its
 * previous keys, every database password (app DB, Quinos, any other connection), mail, Redis
 * and AWS secrets — and replaces each occurrence with "[redacted]". It also masks
 * "password=…"-style pairs and user:password@ URLs it does not know about.
 *
 * It is a safety net: callers still avoid putting secrets into messages in the first place.
 */
final class SecretRedactor
{
    public const MASK = '[redacted]';

    /** @var list<string>|null */
    private ?array $secrets = null;

    /** @param list<string>|null $secrets explicit list (tests); null = read from config */
    public function __construct(?array $secrets = null)
    {
        if ($secrets !== null) {
            $this->secrets = $this->normalise($secrets);
        }
    }

    public function redact(string $text): string
    {
        foreach ($this->secrets() as $secret) {
            $text = str_replace($secret, self::MASK, $text);
        }

        // key=value pairs whose name says "password", "secret", "token" or "key"
        $text = (string) preg_replace(
            '/\b([A-Z0-9_]*(?:PASSWORD|PASSWD|PWD|SECRET|TOKEN|APP_KEY)[A-Z0-9_]*)(\s*[=:]\s*)("[^"]*"|\'[^\']*\'|[^\s,;]+)/i',
            '$1$2' . self::MASK,
            $text,
        );

        // scheme://user:password@host
        return (string) preg_replace('#(\b[a-z][a-z0-9+.-]*://[^:/@\s]+:)[^@/\s]+@#i', '$1' . self::MASK . '@', $text);
    }

    /** Redacts every string inside an array/JSON-able structure (keys are kept). */
    public function redactArray(array $data): array
    {
        array_walk_recursive($data, function (&$v) {
            if (is_string($v)) {
                $v = $this->redact($v);
            }
        });

        return $data;
    }

    /** @return list<string> */
    private function secrets(): array
    {
        if ($this->secrets !== null) {
            return $this->secrets;
        }

        $values = [config('app.key'), ...(array) config('app.previous_keys', [])];
        foreach ((array) config('database.connections', []) as $c) {
            $values[] = $c['password'] ?? null;
            $values[] = $c['url'] ?? null;
        }
        foreach ((array) config('database.redis', []) as $c) {
            $values[] = is_array($c) ? ($c['password'] ?? null) : null;
        }
        foreach ((array) config('mail.mailers', []) as $m) {
            $values[] = $m['password'] ?? null;
            $values[] = $m['url'] ?? null;
            $values[] = $m['client_secret'] ?? null;   // Microsoft Graph (mailers.graph)
        }
        foreach ((array) config('services', []) as $s) {
            foreach (['secret', 'token', 'key', 'password'] as $k) {
                $values[] = is_array($s) ? ($s[$k] ?? null) : null;
            }
        }
        $values[] = config('filesystems.disks.s3.secret');

        return $this->secrets = $this->normalise($values);
    }

    /** Strings long enough to be a real secret, longest first (so a prefix never leaks a suffix). */
    private function normalise(array $values): array
    {
        $out = [];
        foreach ($values as $v) {
            if (is_string($v) && strlen($v) >= 4 && !in_array(strtolower($v), ['null', 'true', 'false', 'forge', 'root'], true)) {
                $out[] = $v;
                if (str_starts_with($v, 'base64:')) {
                    $out[] = substr($v, 7);
                }
            }
        }
        $out = array_values(array_unique($out));
        usort($out, fn ($a, $b) => strlen($b) <=> strlen($a));

        return $out;
    }
}
