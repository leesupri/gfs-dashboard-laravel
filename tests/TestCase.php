<?php

namespace Tests;

use App\Models\StaffUser;
use App\Services\Auth\StaffSession;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Phase 6E.3B: a session given a staff_user_id is the session that account's sign-in would make: the password
     * fingerprint and sign-in time are added (StaffSession), from the account as it is now. A test that wants a session
     * without them (one from before the change, or forged) passes the keys itself, null included.
     */
    public function withSession(array $data)
    {
        $id = $data[StaffSession::USER] ?? null;
        if ($id && ! array_key_exists(StaffSession::CREDENTIAL, $data) && ($user = StaffUser::query()->find($id))) {
            $data[StaffSession::CREDENTIAL] = StaffSession::fingerprint($user);
            $data += [StaffSession::SIGNED_IN_AT => now()->getTimestamp()];
        }
        // Phase 6E.3C: acting as someone is activity now (idle expiry counts from the last genuine request).
        if ($id && ! array_key_exists(StaffSession::LAST_ACTIVE, $data)) {
            $data[StaffSession::LAST_ACTIVE] = now()->getTimestamp();
        }

        return parent::withSession($data);
    }

    /**
     * Application code may call set_time_limit() for one long request (ReportMailer allows a report run 300 s). On Windows
     * that limit counts wall-clock time, and in a test process it would keep counting through every later test, so a
     * slow suite was stopped by it in an unrelated test. Each test starts again from the CLI default: no limit.
     */
    protected function tearDown(): void
    {
        parent::tearDown();
        set_time_limit(0);
    }
}
