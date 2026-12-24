<?php

namespace Tests\Feature;

use App\Services\Reports\ReportBeingPreparedException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * The 503 maintenance page (php artisan down) and the error pages around it.
 *
 * Laravel's storage path points at a temporary folder for every test, so `down` / `up` here can never put
 * the real application into maintenance, even if a test fails half way.
 */
class MaintenancePageTest extends TestCase
{
    use IsolatedReportDatabases;

    private const SECRET = 'test-bypass-7f3a9c';

    private string $storage;

    private string $realStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        $this->realStorage = $this->app->storagePath();
        $this->storage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gfs-maint-' . uniqid();
        mkdir($this->storage . '/framework', 0777, true);
        $this->app->useStoragePath($this->storage);
        config(['app.maintenance.driver' => 'file']);
    }

    protected function tearDown(): void
    {
        $this->app->useStoragePath($this->realStorage);
        (new Filesystem())->deleteDirectory($this->storage);
        $this->assertFileDoesNotExist($this->realStorage . '/framework/down', 'the real application must never be left down');
        parent::tearDown();
    }

    private function down(array $payload = []): void
    {
        $this->app->maintenanceMode()->activate($payload + ['except' => [], 'redirect' => null, 'retry' => 60,
            'refresh' => null, 'secret' => null, 'status' => 503, 'template' => null]);
        $this->assertFileExists($this->storage . '/framework/down');
    }

    private function assertMaintenanceCopy(string $html): void
    {
        foreach (['503', 'Scheduled Maintenance', "We'll be back shortly.",
            'GFS Portal is temporarily unavailable while we perform system maintenance and improvements.',
            'Thank you for your patience and understanding.', 'Gundaling Farmstead — Technical Support',
            '/favicon.ico?v=', '/images/brand/62.png', '/images/brand/53-480.png'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        // Static files under public/ (served without PHP, so they load while the app is down), and small.
        preg_match_all('#(?:src|href)="(/[^"?]+)#', $html, $m);
        foreach (array_unique($m[1]) as $path) {
            $this->assertFileExists(public_path(ltrim($path, '/')), $path);
            $this->assertLessThan(400 * 1024, filesize(public_path(ltrim($path, '/'))), $path);
        }
        foreach (['/build/assets/', 'Stack trace', 'Exception', self::SECRET, 'storage/'] as $text) {
            $this->assertStringNotContainsString($text, $html);
        }
    }

    public function test_maintenance_returns_503_with_the_page_and_retry_after(): void
    {
        $this->down();
        $res = $this->get('/login');
        $res->assertStatus(503);
        $this->assertSame('60', $res->headers->get('Retry-After'));
        $this->assertMaintenanceCopy($res->getContent());
        $this->get('/reports/production-detail')->assertStatus(503);
    }

    public function test_maintenance_page_needs_no_database(): void
    {
        $this->down();
        $broken = ['driver' => 'sqlite', 'database' => $this->storage . '/missing/none.sqlite', 'prefix' => ''];
        config(['database.connections.mysql' => $broken, 'database.connections.reports_mysql' => $broken]);
        DB::purge('mysql');
        DB::purge('reports_mysql');
        $queries = 0;
        DB::listen(function () use (&$queries) { $queries++; });

        $res = $this->get('/welcome');
        $res->assertStatus(503);
        $this->assertMaintenanceCopy($res->getContent());
        $this->assertSame(0, $queries);
    }

    public function test_bypass_secret_lets_staff_in_without_being_shown(): void
    {
        $this->down(['secret' => self::SECRET]);
        $page = $this->get('/login');
        $page->assertStatus(503);
        $this->assertStringNotContainsString(self::SECRET, $page->getContent());

        $bypass = $this->get('/' . self::SECRET);
        $bypass->assertRedirect('/');
        $cookie = $bypass->getCookie('laravel_maintenance', false);
        $this->assertNotNull($cookie);

        $this->withUnencryptedCookie('laravel_maintenance', $cookie->getValue())->get('/login')->assertOk();
    }

    public function test_application_is_restored_after_up(): void
    {
        $this->down();
        $this->get('/login')->assertStatus(503);
        $this->app->maintenanceMode()->deactivate();
        $this->get('/login')->assertOk();
    }

    public function test_prerendered_page_and_stub(): void
    {
        $this->assertSame(0, Artisan::call('down', ['--render' => 'errors::503', '--retry' => 120, '--secret' => self::SECRET]));
        try {
            $down = json_decode(file_get_contents($this->storage . '/framework/down'), true);
            $this->assertMaintenanceCopy($down['template']);
            $this->assertSame(120, $down['retry']);

            // Serve it as public/index.php does, before Composer loads (a separate PHP process).
            $stub = $this->storage . '/framework/maintenance.php';
            $this->assertFileExists($stub);
            $this->assertMaintenanceCopy($this->runStub($stub, '/login'));

            $expires = time() + 3600;
            $cookie = base64_encode(json_encode(['expires_at' => $expires, 'mac' => hash_hmac('sha256', (string) $expires, self::SECRET)]));
            $this->assertSame('PASSED-TO-LARAVEL', $this->runStub($stub, '/login', $cookie), 'a valid bypass cookie skips the page');
            $this->assertMaintenanceCopy($this->runStub($stub, '/login', base64_encode('{"expires_at":1,"mac":"x"}')));
        } finally {
            Artisan::call('up');
        }
        $this->assertFileDoesNotExist($this->storage . '/framework/down');
        $this->get('/login')->assertOk();
    }

    private function runStub(string $stub, string $uri, ?string $cookie = null): string
    {
        $code = '$_SERVER["REQUEST_URI"] = $argv[1];'
            . ' if (($argv[3] ?? "") !== "") { $_COOKIE["laravel_maintenance"] = $argv[3]; }'
            . ' require $argv[2]; echo "PASSED-TO-LARAVEL";';
        $process = new Process([(new PhpExecutableFinder())->find(), '-r', $code, '--', $uri, $stub, $cookie ?? '']);
        $process->mustRun();

        return $process->getOutput();
    }

    public function test_other_503s_are_not_called_maintenance_and_hide_details(): void
    {
        Route::get('/_test/503', fn () => abort(503, 'internal detail: queue host 10.0.0.9'));
        $res = $this->get('/_test/503');
        $res->assertStatus(503);
        $res->assertSee('Service Temporarily Unavailable');
        $res->assertDontSee('Scheduled Maintenance');
        $res->assertDontSee('internal detail');
    }

    public function test_report_preparing_page_is_unchanged(): void
    {
        Route::get('/_test/preparing', fn () => throw new ReportBeingPreparedException('Item Engineering', 15));
        $res = $this->get('/_test/preparing');
        $res->assertStatus(503);
        $this->assertSame('15', $res->headers->get('Retry-After'));
        $res->assertSee('Item Engineering is being prepared');
        $res->assertSee('gfs-check-now', false);
        $res->assertDontSee('Scheduled Maintenance');
    }

    public function test_error_pages_render_with_the_favicon(): void
    {
        $res = $this->get('/no-such-page-' . uniqid());
        $res->assertNotFound();
        $res->assertSee('/favicon.ico?v=', false);

        Route::get('/_test/500', fn () => throw new \RuntimeException('database password is hunter2'));
        config(['app.debug' => false]);
        $res = $this->get('/_test/500');
        $res->assertStatus(500);
        $res->assertSee('Something went wrong');   // Phase 6E.1 RM-02: the branded page's sentence-case title
        $res->assertSee('/favicon.ico?v=', false);
        $res->assertDontSee('hunter2');

        Route::get('/_test/403', fn () => abort(403));
        $this->get('/_test/403')->assertForbidden()->assertSee('/favicon.ico?v=', false);
    }

    public function test_error_pages_use_the_optimised_mascot(): void
    {
        $this->assertLessThan(250 * 1024, filesize(public_path('images/brand/53-480.png')));
        foreach (glob(resource_path('views/errors/*.blade.php')) as $view) {
            $this->assertStringNotContainsString('brand/53.png', file_get_contents($view), basename($view) . ' uses the 3.4 MB original');
        }
    }
}
