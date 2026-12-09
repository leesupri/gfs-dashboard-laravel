<?php

namespace Tests\Feature;

use App\Mail\ReportExportMail;
use App\Models\StaffUser;
use Illuminate\Support\Facades\File;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * GFS Portal branding (config/brand.php): login, app shell, error pages, print layout, e-mails.
 * The old name must not reappear; Quinos stays the name of the POS data source only.
 */
class BrandingTest extends TestCase
{
    use IsolatedReportDatabases;

    private const LAN = 'http://192.168.1.20:8090';

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        config(['app.url' => 'https://portal.example.com', 'trustedproxy.proxies' => '172.19.0.1']);
    }

    public function test_brand_identity(): void
    {
        $this->assertSame('GFS Portal', config('brand.name'));
        $this->assertSame('Gundaling Farmstead Portal', config('brand.full_name'));
        $this->assertSame('Integrated Business Management & Intelligence', config('brand.description'));
        $this->assertSame('Designed & Developed In-House by Gundaling Farmstead', config('brand.attribution'));
    }

    public function test_login_page_branding(): void
    {
        $html = $this->get(self::LAN . '/login')->assertOk()->getContent();

        $this->assertStringContainsString('<title>Login — GFS Portal</title>', $html);
        $this->assertStringContainsString('<meta name="description" content="Gundaling Farmstead Portal — Integrated Business Management &amp; Intelligence">', $html);
        $this->assertStringContainsString('Integrated Business Management &amp; Intelligence', $html);
        $this->assertStringContainsString('© ' . date('Y') . ' Gundaling Farmstead. All rights reserved.', $html);
        $this->assertStringContainsString('Designed &amp; Developed In-House by Gundaling Farmstead', $html);
        $this->assertStringContainsString('Logo_GUNDALING_full-color_tall_on-white.png', $html, 'logo kept');
        $this->assertStringContainsString('action="http://192.168.1.20:8090/login"', $html, 'LAN form stays on the LAN address');
        $this->assertStringNotContainsString('GFS Dashboard', $html);
    }

    public function test_app_shell_branding(): void
    {
        $user = StaffUser::create(['name' => 'Brand Test', 'username' => 'brand' . uniqid(), 'password' => bcrypt('secret-pass'), 'is_active' => true]);
        $html = $this->withSession(['staff_user_id' => $user->id])->get(self::LAN . '/welcome')->assertOk()->getContent();

        $this->assertStringContainsString('<title>Welcome — GFS Portal</title>', $html);
        $this->assertStringContainsString('<meta name="application-name" content="GFS Portal">', $html);
        $this->assertGreaterThanOrEqual(2, substr_count($html, '>GFS Portal</div>'), 'desktop and mobile sidebar');
        $this->assertStringContainsString('Gundaling Farmstead Portal &mdash; select a module', $html);
        $this->assertStringContainsString('© ' . date('Y') . ' Gundaling Farmstead. All rights reserved.', $html);
        $this->assertStringContainsString('GFS Portal v' . ltrim(config('app.version'), 'vV'), $html);
        $this->assertStringContainsString('aria-label="Loading GFS Portal"', $html);
        $this->assertStringNotContainsString('GFS Dashboard', $html);
    }

    public function test_error_page_branding(): void
    {
        $html = $this->get(self::LAN . '/no-such-page-' . uniqid())->assertNotFound()->getContent();

        $this->assertMatchesRegularExpression('#<title>[^<]* — GFS Portal</title>#', $html);
        $this->assertStringContainsString('© ' . date('Y') . ' Gundaling Farmstead. All rights reserved.', $html);
        $this->assertStringNotContainsString('GFS Dashboard', $html);
    }

    public function test_emails_and_print_layouts_use_the_new_name(): void
    {
        $html = (new ReportExportMail(['Item Sales'], []))->render();
        $this->assertStringContainsString('GFS Portal', $html);
        $this->assertStringNotContainsString('GFS Dashboard', $html);

        $print = view('layouts.thermal', ['title' => 'Daily Item Count'])->render();
        $this->assertStringContainsString('<title>Daily Item Count — GFS Portal</title>', $print);
        $this->assertStringContainsString('<div class="t-sub">GFS Portal</div>', $print);
    }

    public function test_old_name_and_old_public_domain_are_gone_from_the_application(): void
    {
        $hits = [];
        foreach ([app_path(), config_path(), resource_path('views'), resource_path('js'), base_path('routes')] as $dir) {
            foreach (File::allFiles($dir) as $file) {
                $text = (string) file_get_contents($file->getPathname());
                if (preg_match('/GFS Dashboard|quinos\.pimsgundaling\.com/i', $text)) {
                    $hits[] = $file->getRelativePathname();
                }
            }
        }
        $this->assertSame([], $hits);

        // Quinos remains the POS data source: its read-only connection is untouched.
        $this->assertArrayHasKey('reports_mysql', config('database.connections'));
    }
}
