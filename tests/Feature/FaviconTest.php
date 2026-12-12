<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\SecurityPermission;
use App\Models\StaffUser;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Every page shows the Gundaling favicon (public/favicon.ico) through partials/favicon, never the receipt
 * printer logo (AppSetting logo_path, served from /storage), which left signed-in pages with the browser's
 * default globe when the storage link did not resolve.
 */
class FaviconTest extends TestCase
{
    use IsolatedReportDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
    }

    public function test_favicon_file_is_a_real_icon(): void
    {
        $bytes = file_get_contents(public_path('favicon.ico'));
        $this->assertSame("\x00\x00\x01\x00", substr($bytes, 0, 4), 'ICO header');
        $this->assertGreaterThan(0, unpack('v', substr($bytes, 4, 2))[1], 'at least one image');
    }

    public function test_every_page_head_uses_the_partial(): void
    {
        foreach (['layouts/app', 'layouts/error', 'layouts/thermal', 'auth/login', 'sales/receipt', 'errors/503',
            'reports/daily-item-count'] as $view) {
            $code = file_get_contents(resource_path("views/$view.blade.php"));
            $this->assertStringContainsString("@include('partials.favicon')", $code, $view);
            $this->assertStringNotContainsString("AppSetting::get('logo_path')", $code, $view);
        }
    }

    public function test_login_and_signed_in_pages_show_the_gundaling_favicon(): void
    {
        AppSetting::set('logo_path', 'logo/receipt-printer-logo.png');

        $this->get('/login')->assertOk()->assertSee('<link rel="icon" href="/favicon.ico?v=', false);

        $user = StaffUser::create(['name' => 'Fav', 'username' => 'fav' . uniqid(), 'password' => bcrypt('x'), 'is_active' => true]);
        SecurityPermission::create(['staff_user_id' => $user->id, 'route_name' => 'welcome', 'can_view' => true]);
        $page = $this->withSession(['staff_user_id' => $user->id])->get('/welcome');
        $page->assertOk()->assertSee('<link rel="icon" href="/favicon.ico?v=', false);
        $page->assertDontSee('receipt-printer-logo.png', false);
        $this->assertSame(1, substr_count($page->getContent(), 'rel="icon"'), 'one favicon, not two competing ones');
    }
}
