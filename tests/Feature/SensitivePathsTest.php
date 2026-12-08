<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Phase 2.3: paths nginx forwards to index.php (anything not found under public/) must not
 * expose project files through Laravel, including the local disk's `storage/{path}` route.
 *
 * This covers the APPLICATION layer only. The nginx layer (dotfile deny, public-only mount) is
 * configured in docker/nginx/default.conf and docker-compose.yml and is verified on the server
 * with scripts/deploy-preflight.ps1 (HTTP checks against port 8090).
 */
class SensitivePathsTest extends TestCase
{
    use IsolatedReportDatabases;

    private string $marker;
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        $this->marker = 'GFS-MARKER-' . bin2hex(random_bytes(6));
        foreach ([storage_path('logs/gfs-it-marker.log'), storage_path('app/private/gfs-it-marker.txt')] as $f) {
            File::ensureDirectoryExists(dirname($f));
            File::put($f, $this->marker);
            $this->files[] = $f;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $f) {
            File::delete($f);
        }
        parent::tearDown();
    }

    public static function paths(): array
    {
        return [
            ['/.env'],
            ['/.git/config'],
            ['/composer.json'],
            ['/storage/logs/laravel.log'],
            ['/storage/logs/gfs-it-marker.log'],
            ['/config/database.php'],
            ['/storage/gfs-it-marker.txt'],               // local disk, unsigned
            ['/storage/../logs/gfs-it-marker.log'],
            ['/storage/..%2F..%2Flogs%2Fgfs-it-marker.log'],
            ['/storage/%2e%2e/%2e%2e/.env'],
            ['/index.php/../.env'],
        ];
    }

    #[DataProvider('paths')]
    public function test_sensitive_path_is_not_served(string $path): void
    {
        $response = $this->get($path);

        $this->assertContains($response->getStatusCode(), [302, 403, 404], "{$path} answered {$response->getStatusCode()}");
        if ($response->getStatusCode() === 302) {
            $this->assertStringContainsString('/login', (string) $response->headers->get('Location'), "{$path} redirected elsewhere");
        }
        $body = (string) $response->getContent();
        $this->assertStringNotContainsString($this->marker, $body);
        foreach (['APP_KEY=', 'DB_PASSWORD', '[core]', '"require"', "'connections'"] as $needle) {
            $this->assertStringNotContainsString($needle, $body, "{$path} leaked {$needle}");
        }
    }
}
