<?php

namespace App\Services\Kitchen\Support;

/**
 * Phase 6D: the version check a kitchen screen's poll passes BEFORE its board is rebuilt.
 *
 * A board's version is a signed token: "k6d.<generation>.<deadline>.<issued>.<content hash>.<signature>".
 *  - generation: FeedChanges::current() read before the board was built (any committed kitchen write renews it);
 *  - deadline:   the first moment time alone changes the board (a warning or overdue threshold reached, a scheduled item
 *                becoming due, an item leaving its visible period), computed by the builder; null builders use the
 *                reuse limit only;
 *  - issued:     when the board was built; a token is never reused longer than the screen's reuse limit (a safety net
 *                against a missed signal: at most 30 s for the station screens, 10 s for Expo, collection and runner);
 *  - content hash: sha1 of the board content (what the screens compared before Phase 6D);
 *  - signature:  HMAC (application key) over the scope and the four values. The scope names the feed, the viewer, the
 *                stations and permissions the server resolved for THIS request, and every parameter. A token from another
 *                viewer, station scope, permission set, filter or page never matches: nothing is shared between scopes.
 *
 * reusable(): same scope, same generation, before the deadline and within the reuse limit: the poll answers "unchanged"
 * WITHOUT building (health is still computed fresh). Otherwise the board is built; if its content hash equals the
 * token's, the answer is still "unchanged" (a new token). Nothing is cached on the server: a screen holds its own token.
 */
final class FeedGate
{
    private const PREFIX = 'k6d';

    public function __construct(private readonly FeedChanges $changes)
    {
    }

    /** @param array<string, mixed> $parts everything the board depends on that the request decided */
    public static function scope(string $feed, int $viewerId, array $parts): string
    {
        return $feed . '|' . $viewerId . '|' . sha1(json_encode($parts, JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    public function generation(): string
    {
        return $this->changes->current();
    }

    public function reusable(?string $since, string $scope, string $generation, int $now, int $maxReuse): bool
    {
        $t = $this->parse($since, $scope);

        return $t !== null && hash_equals($t['generation'], $generation) && $now < $t['deadline'] && $now - $t['issued'] < $maxReuse && $now >= $t['issued'];
    }

    /** The content hash a token (or a pre-6D version) carries, or null. */
    public static function contentHash(?string $since): ?string
    {
        if ($since === null || $since === '') {
            return null;
        }
        if (preg_match('/^[0-9a-f]{40}$/', $since)) {
            return $since;   // a version issued before Phase 6D
        }
        $p = explode('.', $since);

        return count($p) === 6 && $p[0] === self::PREFIX && preg_match('/^[0-9a-f]{40}$/', $p[4]) ? $p[4] : null;
    }

    public function token(string $scope, string $generation, string $contentHash, ?int $deadline, int $issued, int $maxReuse): string
    {
        $deadline = min($deadline ?? PHP_INT_MAX, $issued + $maxReuse);
        $body = implode('.', [self::PREFIX, $generation, $deadline, $issued, $contentHash]);

        return $body . '.' . $this->sign($scope, $body);
    }

    /** @return array{generation: string, deadline: int, issued: int, hash: string}|null a token signed for this scope */
    private function parse(?string $since, string $scope): ?array
    {
        if ($since === null || strlen($since) > 200) {
            return null;
        }
        $p = explode('.', $since);
        if (count($p) !== 6 || $p[0] !== self::PREFIX || ! ctype_digit($p[2]) || ! ctype_digit($p[3])) {
            return null;
        }
        $body = implode('.', array_slice($p, 0, 5));
        if (! hash_equals($this->sign($scope, $body), $p[5])) {
            return null;
        }

        return ['generation' => $p[1], 'deadline' => (int) $p[2], 'issued' => (int) $p[3], 'hash' => $p[4]];
    }

    private function sign(string $scope, string $body): string
    {
        return substr(hash_hmac('sha256', $scope . "\n" . $body, (string) config('app.key')), 0, 32);
    }
}
