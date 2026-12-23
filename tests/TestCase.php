<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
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
