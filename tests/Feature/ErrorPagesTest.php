<?php

namespace Tests\Feature;

use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Phase 6E.1 RM-02: the branded Farmstead error pages, rendered by Laravel. One shared standalone template
 * (errors/gfs-portal), explicit includes only where Laravel ships its own view, 4xx/5xx for every other code;
 * the 503 maintenance page and the report-preparing page are unchanged. Errors produced upstream (Nginx,
 * Cloudflare) never reach Laravel and are not covered here.
 */
class ErrorPagesTest extends TestCase
{
    use IsolatedReportDatabases;

    /** Code => [title, primary action href]. */
    private const PAGES = [
        400 => ['Check the request', '/'], 401 => ['Sign in required', '/login'], 403 => ['Access restricted', '/'],
        404 => ['Page not found', '/'], 405 => ['Action unavailable', '/'], 408 => ['Request timed out', '/'],
        419 => ['Session expired', '/login'], 422 => ['Check your details', '/'], 429 => ['Too many requests', '/'],
        500 => ['Something went wrong', '/'], 502 => ['Service interrupted', '/'], 504 => ['Response timed out', '/'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        config(['app.debug' => false]);
        Route::get('/_test/abort/{code}', fn (int $code) => abort($code));
    }

    private function page(int $code): TestResponse
    {
        return $this->get('/_test/abort/' . $code);
    }

    /** Every root-relative src/href of a page exists under public/. */
    private function assertAssetsExist(string $html): void
    {
        preg_match_all('/(?:src|href)="(\/[^"?#]*)/', $html, $m);
        $files = array_values(array_filter(array_unique($m[1]), fn ($p) => $p !== '/' && $p !== '/login'));
        $this->assertNotEmpty($files);
        foreach ($files as $path) {
            $this->assertFileExists(public_path(ltrim($path, '/')), "asset $path");
        }
    }

    private function assertSafe(string $html): void
    {
        foreach (['<script', '/build/', 'fonts.googleapis', 'fonts.gstatic', 'resources/views', 'pimsgundaling', 'mailto:', 'tel:', 'wa.me',
            'SQLSTATE', 'Stack trace', 'vendor/laravel', 'APP_KEY', 'DB_PASSWORD', 'refresh', 'location.reload', 'history.back'] as $never) {
            $this->assertStringNotContainsStringIgnoringCase($never, $html, "error page contains $never");
        }
    }

    public function test_each_required_code_renders_the_branded_page_with_its_status(): void
    {
        foreach (self::PAGES as $code => [$title, $href]) {
            $r = $this->page($code)->assertStatus($code);
            $html = $r->getContent();
            $r->assertSee('<html lang="en">', false)->assertSee($title)->assertSee('/assets/gfs-errors/portal.css', false)
                ->assertSee('/assets/gfs-errors/numbers/' . $code . '.svg" alt="' . $code . '"', false)->assertSee('<span class="sr">' . $code . '. </span>', false)
                ->assertSee('class="action" href="' . $href . '"', false)->assertSee('/favicon.ico?v=', false);
            $this->assertSame(1, substr_count($html, '<h1'), "$code: one heading");
            $this->assertSafe($html);
            $this->assertAssetsExist($html);
        }
    }

    public function test_unknown_codes_use_the_fallbacks_with_plain_digits(): void
    {
        foreach ([418 => 'Request unavailable', 460 => 'Request unavailable', 599 => 'Service unavailable', 507 => 'Server storage full'] as $code => $title) {
            Route::get('/_test/raw/' . $code, fn () => throw new HttpException($code));
            $r = $this->get('/_test/raw/' . $code)->assertStatus($code)->assertSee($title);
            $this->assertSafe($r->getContent());
        }
        $this->get('/_test/raw/460')->assertDontSee('numbers/460.svg', false)->assertSee('<span>460</span>', false);
    }

    public function test_status_headers_are_preserved(): void
    {
        Route::post('/_test/only-post', fn () => 'ok');
        $r = $this->get('/_test/only-post')->assertStatus(405)->assertSee('Action unavailable');
        $this->assertSame('POST', $r->headers->get('Allow'));

        Route::get('/_test/throttled', fn () => throw new HttpException(429, '', null, ['Retry-After' => 42]));
        $this->assertSame('42', $this->get('/_test/throttled')->assertStatus(429)->headers->get('Retry-After'));
    }

    public function test_a_csrf_failure_is_a_419_session_expired_page(): void
    {
        Route::post('/_test/form', fn () => throw new TokenMismatchException('CSRF token mismatch.'));
        $this->post('/_test/form')->assertStatus(419)->assertSee('Session expired')->assertSee('href="/login"', false)->assertDontSee('CSRF token mismatch');
    }

    public function test_json_requests_keep_json_errors(): void
    {
        foreach ([404, 403, 419, 429, 500] as $code) {
            $r = $this->getJson('/_test/abort/' . $code)->assertStatus($code);
            $this->assertStringStartsWith('application/json', (string) $r->headers->get('Content-Type'), "$code stays JSON");
            $r->assertJsonStructure(['message']);
            $this->assertStringNotContainsString('<html', $r->getContent());
        }
    }

    public function test_no_internal_detail_is_shown_on_a_500(): void
    {
        Route::get('/_test/boom', fn () => throw new \RuntimeException('SQLSTATE[42S02]: select * from secret_table; C:\\aab\\app\\x.php DB_PASSWORD=hunter2'));
        $r = $this->get('/_test/boom')->assertStatus(500)->assertSee('Something went wrong');
        foreach (['secret_table', 'hunter2', 'C:\\aab', 'x.php', 'RuntimeException'] as $never) {
            $r->assertDontSee($never, false);
        }
        $this->assertSafe($r->getContent());
    }

    public function test_a_403_shows_an_approved_reason_only(): void
    {
        // Phase 6E.3 K-3 (ForbiddenReason): approved reasons are shown, escaped; any other message never is.
        Route::get('/_test/denied', fn () => abort(403, 'You do not have permission to approve stock counts.'));
        $this->get('/_test/denied')->assertForbidden()->assertSee('You do not have permission to approve stock counts.');
        Route::get('/_test/denied-today', fn () => abort(403, "Today's sales are not available until the day is closed."));
        $this->get('/_test/denied-today')->assertForbidden()->assertSee('Today&#039;s sales are not available until the day is closed.', false);
        Route::get('/_test/denied-long', fn () => abort(403, str_repeat('internal ', 30)));
        $this->get('/_test/denied-long')->assertForbidden()->assertDontSee('internal internal');
        Route::get('/_test/denied-html', fn () => abort(403, '<b>x</b>'));
        $this->get('/_test/denied-html')->assertForbidden()->assertDontSee('<b>x</b>', false)->assertDontSee('&lt;b&gt;x&lt;/b&gt;', false)
            ->assertSee('Your account cannot open this page.');
    }

    public function test_pages_render_without_the_database_session_or_vite(): void
    {
        DB::listen(fn ($q) => $this->fail('an error page queried the database: ' . $q->sql));
        foreach ([403, 404, 419, 429, 500, 502, 504] as $code) {
            $html = view(in_array($code, [403, 404, 419, 429, 500], true) ? 'errors.' . $code : 'errors.5xx', [
                'exception' => $code === 404 ? new NotFoundHttpException : new HttpException($code),
            ])->render();
            $this->assertStringContainsString(self::PAGES[$code][0], $html);
        }
        // With every database connection pointing nowhere, the page still renders.
        config(['database.connections.mysql.host' => '192.0.2.1', 'database.default' => 'nowhere', 'session.driver' => 'array']);
        $this->assertStringContainsString('Page not found', view('errors.404', ['exception' => new NotFoundHttpException])->render());
    }

    public function test_each_code_resolves_to_one_canonical_view(): void
    {
        $dir = resource_path('views/errors');
        $this->assertSame([], glob($dir . '/*.html'), 'no static page left in view resolution');
        $this->assertDirectoryDoesNotExist($dir . '/assets', 'no asset folder under resources/views');
        // Laravel ships 401, 402, 403, 404, 419, 429, 500 and 503: each has a portal file here; every other code uses 4xx/5xx.
        foreach (glob(base_path('vendor/laravel/framework/src/Illuminate/Foundation/Exceptions/views/[0-9]*.blade.php')) as $framework) {
            $this->assertFileExists($dir . '/' . basename($framework), basename($framework) . ' would fall back to the framework page');
        }
        foreach ([401, 402, 403, 404, 419, 429, 500] as $code) {
            $this->assertStringContainsString("@include('errors.gfs-portal', ['gfsCode' => $code])", file_get_contents("$dir/$code.blade.php"));
        }
        $this->assertFileDoesNotExist($dir . '/504.blade.php', '504 uses 5xx (its auto-retry page is gone)');
    }

    public function test_the_stylesheet_is_local_finite_and_respects_reduced_motion(): void
    {
        $css = file_get_contents(public_path('assets/gfs-errors/portal.css'));
        $this->assertStringContainsString('@media (prefers-reduced-motion: no-preference)', $css, 'motion only when the visitor allows it');
        $this->assertStringNotContainsString('infinite', $css);
        $this->assertDoesNotMatchRegularExpression('/@import|https?:\/\//', $css, 'no remote resource');
        $this->assertStringContainsString('forced-colors', $css);
        foreach (glob(public_path('assets/gfs-errors/numbers/*.svg')) as $svg) {
            $this->assertDoesNotMatchRegularExpression('/<script|href="https?:/i', file_get_contents($svg), basename($svg));
        }
        $this->assertCount(49, glob(public_path('assets/gfs-errors/numbers/*.svg')));
    }
}
