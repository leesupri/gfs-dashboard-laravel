<?php

namespace App\Repositories\Kitchen;

use App\Models\Kitchen\CollectorState;

/**
 * Watermarks and health per stream, plus the global "collector" row that carries failures,
 * backoff and the circuit state.
 */
class CollectorStateRepository
{
    public const GLOBAL = 'collector';

    public function get(string $stream): CollectorState
    {
        return CollectorState::query()->find($stream) ?? new CollectorState(['stream' => $stream, 'consecutive_failures' => 0]);
    }

    public function isInitialised(string $stream): bool
    {
        return $this->get($stream)->watermark_id !== null;
    }

    public function initialise(string $stream, int $watermark, string $now): CollectorState
    {
        $state = $this->get($stream);
        $state->fill(['watermark_id' => $watermark, 'initialised_at' => $now])->save();

        return $state;
    }

    /** A stream step finished and its rows are committed locally. */
    public function succeeded(string $stream, string $now, ?int $watermark = null, bool $activity = false): CollectorState
    {
        $state = $this->get($stream);
        $state->previous_success_at = $state->last_success_at;
        $state->last_success_at = $now;
        $state->last_attempt_at = $now;
        if ($watermark !== null) {
            $state->watermark_id = $watermark;
        }
        if ($activity) {
            $state->last_activity_at = $now;
        }
        $state->save();

        return $state;
    }

    public function failure(string $code, string $now, ?string $backoffUntil, bool $openCircuit): CollectorState
    {
        $state = $this->get(self::GLOBAL);
        $state->consecutive_failures = (int) $state->consecutive_failures + 1;
        $state->last_attempt_at = $now;
        $state->last_error_code = $code;
        $state->last_error_at = $now;
        $state->backoff_until = $backoffUntil;
        if ($openCircuit && $state->circuit_open_since === null) {
            $state->circuit_open_since = $now;
        }
        $state->save();

        return $state;
    }

    public function recovered(string $now, bool $activity): CollectorState
    {
        $state = $this->get(self::GLOBAL);
        $state->consecutive_failures = 0;
        $state->backoff_until = null;
        $state->circuit_open_since = null;
        $state->previous_success_at = $state->last_success_at;
        $state->last_success_at = $now;
        $state->last_attempt_at = $now;
        if ($activity) {
            $state->last_activity_at = $now;
        }
        $state->save();

        return $state;
    }

    public function extra(string $stream, string $key, mixed $default = null): mixed
    {
        return ($this->get($stream)->extra ?? [])[$key] ?? $default;
    }

    public function setExtra(string $stream, string $key, mixed $value): void
    {
        $state = $this->get($stream);
        $extra = $state->extra ?? [];
        $extra[$key] = $value;
        $state->extra = $extra;
        $state->save();
    }
}
