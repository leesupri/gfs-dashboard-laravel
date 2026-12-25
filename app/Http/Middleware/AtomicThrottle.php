<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * Phase 6E.3C Part B (docs/portal-quality-audit/35-rate-limiter-reliability.md): every route limit (throttle:...,
 * named or plain, and staff.throttle) counts the request first and refuses it when that count passes the limit.
 *
 * Laravel's ThrottleRequests checks the count and then adds to it: requests arriving together all read the same count
 * below the limit and all pass. Measured on the database store with 8 parallel processes: 15 of 32 requests passed a
 * limit of 10, 64 of 80 a limit of 60. The increment itself is atomic (no hit was lost), so deciding on the value it
 * returns lets exactly the limit through. A refused request stays counted; the window is fixed from its first
 * request, so this never makes a wait longer. Limits with an "after" callback (counted only for some responses) keep
 * Laravel's order: they cannot be decided before the response exists.
 *
 * The response, the Retry-After and X-RateLimit headers and the 429 page are Laravel's own.
 */
class AtomicThrottle extends ThrottleRequests
{
    protected function handleRequest($request, Closure $next, array $limits)
    {
        foreach ($limits as $limit) {
            if ($limit->afterCallback) {
                if ($this->limiter->tooManyAttempts($limit->key, $limit->maxAttempts)) {
                    throw $this->buildException($request, $limit->key, $limit->maxAttempts, $limit->responseCallback);
                }
            } elseif ($this->limiter->hit($limit->key, $limit->decaySeconds) > $limit->maxAttempts) {
                throw $this->buildException($request, $limit->key, $limit->maxAttempts, $limit->responseCallback);
            }
        }

        $response = $next($request);

        foreach ($limits as $limit) {
            if ($limit->afterCallback && ($limit->afterCallback)($response)) {
                $this->limiter->hit($limit->key, $limit->decaySeconds);
            }

            $response = $this->addHeaders($response, $limit->maxAttempts, $this->calculateRemainingAttempts($limit->key, $limit->maxAttempts));
        }

        return $response;
    }

    /** Never below zero in the headers: refused requests stay counted. */
    protected function calculateRemainingAttempts($key, $maxAttempts, $retryAfter = null)
    {
        return max(0, (int) parent::calculateRemainingAttempts($key, $maxAttempts, $retryAfter));
    }
}
