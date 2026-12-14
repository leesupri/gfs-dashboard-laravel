<?php

namespace Tests\Feature;

use App\Models\SecurityPermission;
use App\Models\StaffUser;
use Illuminate\Support\Facades\File;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * One application version (config/brand.php), shown the same everywhere and listed in CHANGELOG.md.
 */
class AppVersionTest extends TestCase
{
    use IsolatedReportDatabases;

    private const VERSION = '1.1.4';

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
    }

    public function test_one_source_of_truth(): void
    {
        $this->assertSame(self::VERSION, config('brand.version'));
        $this->assertSame(config('brand.version'), config('app.version'), 'app.version is an alias');
        $this->assertStringNotContainsString("env('APP_VERSION'", File::get(config_path('app.php')), 'a stale APP_VERSION in .env cannot override it');
        $this->assertStringNotContainsString('APP_VERSION=', File::get(base_path('.env.example')));
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', config('brand.version'));
    }

    public function test_footer_and_system_health_show_the_version(): void
    {
        $user = StaffUser::create(['name' => 'Ops', 'username' => 'v' . uniqid(), 'password' => bcrypt('x'), 'is_active' => true]);
        SecurityPermission::create(['staff_user_id' => $user->id, 'route_name' => 'settings.reportCache', 'can_view' => true]);

        $this->withSession(['staff_user_id' => $user->id])->get('/welcome')->assertOk()->assertSee('GFS Portal v' . self::VERSION);
        $this->withSession(['staff_user_id' => $user->id])->get(route('settings.reportCache', ['tab' => 'health']))
            ->assertOk()->assertSee('GFS Portal v' . self::VERSION);
    }

    public function test_no_view_shows_another_version(): void
    {
        foreach (File::allFiles(resource_path('views')) as $file) {
            $this->assertDoesNotMatchRegularExpression('/v1\.0\.0\b|app\.version/', $file->getContents(), $file->getRelativePathname());
        }
    }

    public function test_changelog_lists_this_release(): void
    {
        $changelog = File::get(base_path('CHANGELOG.md'));

        $this->assertStringContainsString('## [' . self::VERSION . ']', $changelog);
        $this->assertStringContainsString('Adaptive navigation', $changelog);
        $this->assertStringContainsString('Microsoft Graph', $changelog);
        $this->assertStringContainsString('Production', $changelog);
        $this->assertStringContainsString('Order Board accuracy', $changelog);
        $this->assertStringContainsString('Sales and Summary Sales performance', $changelog);
        $this->assertStringContainsString('Sales payment accuracy', $changelog);
        $this->assertStringContainsString('Dashboard performance', $changelog);
        $this->assertStringContainsString('Dashboard visual hotfix', $changelog);
        $this->assertLessThan(strpos($changelog, '## [1.1.3]'), strpos($changelog, '## [' . self::VERSION . ']'), 'newest first');
        $this->assertLessThan(strpos($changelog, '## [1.1.2]'), strpos($changelog, '## [1.1.3]'));
        $this->assertLessThan(strpos($changelog, '## [1.1.1]'), strpos($changelog, '## [1.1.2]'));
        $this->assertLessThan(strpos($changelog, '## [1.1.0]'), strpos($changelog, '## [1.1.1]'));
        $this->assertLessThan(strpos($changelog, '## [1.0.1]'), strpos($changelog, '## [1.1.0]'));
        $this->assertLessThan(strpos($changelog, '## [1.0.0]'), strpos($changelog, '## [1.0.1]'));
    }
}
