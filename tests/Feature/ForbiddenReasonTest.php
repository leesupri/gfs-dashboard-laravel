<?php

namespace Tests\Feature;

use App\Support\Http\ForbiddenReason;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Phase 6E.3 K-3: a 403 shows one of the approved reasons (App\Support\Http\ForbiddenReason) or the generic text,
 * on the branded page and in JSON. Unknown, empty, long and sensitive messages never reach the person. The status,
 * the headers, the escaping and the page's artwork stay as they were.
 */
class ForbiddenReasonTest extends TestCase
{
    private const SENSITIVE = [
        'sql'   => 'SQLSTATE[42000]: select * from staff_users where password = ?',
        'path'  => 'C:\\aab\\app\\gfs-dashboard-laravel\\app\\Http\\Controllers\\X.php line 12',
        'email' => 'Refused for anna.private@example.test',
        'token' => 'Bearer 9f8e7d6c5b4a39281706f5e4d3c2b1a0 rejected',
        'class' => 'App\\Services\\Kitchen\\Analytics\\AnalyticsAccess::scope()',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Route::get('/_test/forbidden', fn () => abort(403, (string) request('m', '')));
        Route::get('/_test/forbidden-headers', fn () => throw new HttpException(403, 'internal detail', null, ['X-Gfs-Test' => 'kept']));
        Route::get('/_test/not-found-json', fn () => abort(404, 'Invoice not found'));
    }

    private function pageFor(string $message)
    {
        return $this->get('/_test/forbidden?' . http_build_query(['m' => $message]));
    }

    private function jsonFor(string $message)
    {
        return $this->getJson('/_test/forbidden?' . http_build_query(['m' => $message]));
    }

    public function test_every_approved_reason_is_shown_on_the_page_and_in_json(): void
    {
        foreach (ForbiddenReason::APPROVED as $code => $sentence) {
            $this->pageFor($sentence)->assertForbidden()->assertSee($sentence);
            $this->jsonFor($sentence)->assertForbidden()->assertExactJson(['message' => $sentence]);
            $this->assertSame($code, ForbiddenReason::code($sentence));
        }
    }

    public function test_the_generic_reason_is_kept(): void
    {
        $this->pageFor(ForbiddenReason::GENERIC)->assertForbidden()->assertSee(ForbiddenReason::GENERIC);
        $this->jsonFor('')->assertForbidden()->assertExactJson(['message' => ForbiddenReason::GENERIC]);
    }

    public function test_unknown_empty_and_long_reasons_fall_back_to_the_generic_text(): void
    {
        foreach (['', '   ', 'You are not on the rota today.', str_repeat('x', 40), str_repeat('internal ', 30),
            // Close to an approved sentence is not enough: the match is exact.
            'You do not have permission to approve stock counts', 'you do not have permission to access this page.'] as $message) {
            $html = $this->pageFor($message)->assertForbidden()->assertSee('Your account cannot open this page.')->getContent();
            if (trim($message) !== '') {
                $this->assertStringNotContainsString(e(trim($message)), $html);
            }
            $this->jsonFor($message)->assertForbidden()->assertExactJson(['message' => ForbiddenReason::GENERIC]);
        }
    }

    public function test_sensitive_messages_never_reach_the_page_or_json_even_in_debug_mode(): void
    {
        foreach ([false, true] as $debug) {
            config(['app.debug' => $debug]);
            foreach (self::SENSITIVE as $kind => $message) {
                $html = $this->pageFor($message)->assertForbidden()->getContent();
                $json = $this->jsonFor($message)->assertForbidden()->getContent();
                foreach ([$message, e($message), 'staff_users', 'example.test', '9f8e7d6c', 'AnalyticsAccess', 'gfs-dashboard-laravel'] as $never) {
                    $this->assertStringNotContainsString($never, $html, "$kind on the page (debug " . var_export($debug, true) . ')');
                    $this->assertStringNotContainsString($never, $json, "$kind in JSON (debug " . var_export($debug, true) . ')');
                }
                $this->assertSame(['message' => ForbiddenReason::GENERIC], json_decode($json, true));
            }
        }
    }

    public function test_status_headers_escaping_and_artwork_are_kept(): void
    {
        $r = $this->get('/_test/forbidden-headers')->assertForbidden()->assertHeader('X-Gfs-Test', 'kept')->assertDontSee('internal detail');
        $r->assertSee('/assets/gfs-errors/numbers/403.svg', false)->assertSee('class="scene"', false);
        $this->getJson('/_test/forbidden-headers')->assertForbidden()->assertHeader('X-Gfs-Test', 'kept')->assertExactJson(['message' => ForbiddenReason::GENERIC]);

        $this->pageFor("Today's sales are not available until the day is closed.")->assertSee('Today&#039;s sales', false)->assertDontSee("Today's sales", false);
    }

    public function test_other_json_errors_are_unchanged(): void
    {
        $this->getJson('/_test/not-found-json')->assertNotFound()->assertJson(['message' => 'Invoice not found']);
    }

    public function test_every_403_text_written_in_the_application_is_approved(): void
    {
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            // Code only: comments may quote examples.
            $src = '';
            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                $src .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token[1]) : $token;
            }
            // abort(403, '...'), abort_if(..., 403, '...'), abort_unless(..., 403, "..."), new HttpException(403, '...')
            preg_match_all('/(?:abort(?:_if|_unless)?\s*\((?:[^;]*?,\s*)?|HttpException\s*\(\s*)403\s*,\s*([\'"])((?:\\\\.|(?!\1).)*)\1/s', $src, $m);
            foreach ($m[2] as $text) {
                $found[] = stripcslashes($text);
            }
            // abort(403, self::LOCKED) style constants: their values must be approved too.
            preg_match_all('/abort(?:_if|_unless)?\s*\([^;]*403\s*,\s*self::([A-Z_]+)\s*\)/', $src, $c);
            foreach ($c[1] as $const) {
                if (preg_match('/const\s+' . $const . '\s*=\s*([\'"])((?:\\\\.|(?!\1).)*)\1/', $src, $v)) {
                    $found[] = stripcslashes($v[2]);
                }
            }
        }

        $this->assertNotEmpty($found, 'the scan finds the application\'s 403 texts');
        foreach (array_unique($found) as $text) {
            $this->assertNotNull(ForbiddenReason::approved($text), "403 text not on the approved list: $text");
        }
    }
}
