<?php

namespace App\Http\Controllers;

use App\Http\Middleware\PreventSensitiveCaching;
use Illuminate\Http\Response;

/**
 * Phase 6E.3C: the session guard's activity report. A signed-in page sends it when someone taps, clicks, types or
 * scrolls on it, at most once every few minutes (partials/session-guard). It is a genuine request, so StaffAuth has
 * already recorded the activity before this runs; nothing else is read or written. Background polling never sends it.
 */
class SessionActivityController extends Controller
{
    public function __invoke(): Response
    {
        /** @var Response */
        return PreventSensitiveCaching::apply(response()->noContent());
    }
}
