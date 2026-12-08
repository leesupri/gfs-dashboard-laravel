<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * The root URL is a redirect to the public welcome page (routes/web.php), not a page of
     * its own. No database is touched: the redirect happens before any query.
     */
    public function test_root_redirects_to_the_welcome_page(): void
    {
        $this->get('/')->assertRedirect('/welcome');
    }
}
