<?php

namespace Tests\Feature;

use App\Models\SecurityPermission;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Phase 6E.3A Part E: the unfinished stock count mobile API is contained. Off by default (config/mobile_api.php):
 * every /api route answers 404 before any token lookup, rate limiter or database query. Switched on, its data routes
 * need the web Stock Counts permission, so it can never return to unrestricted access. D1 (login stores no token) is
 * deliberately unchanged. Synthetic accounts and synthetic tokens in an in-memory database only.
 */
class MobileApiContainmentTest extends TestCase
{
    use IsolatedReportDatabases;

    private const TOKEN = 'synthetic-test-token-not-real-0001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
    }

    private function tokenUser(array $routes = []): StaffUser
    {
        $user = StaffUser::query()->create(['name' => 'Synthetic Counter', 'username' => 'counter', 'password' => Hash::make('synthetic-pass-1'), 'is_active' => true]);
        $user->forceFill(['api_token' => self::TOKEN])->save();
        foreach ($routes as $route) {
            SecurityPermission::query()->create(['staff_user_id' => $user->id, 'route_name' => $route, 'can_view' => true]);
        }

        return $user;
    }

    /** @return list<array{0: string, 1: string}> every API route as [method, uri] with sample ids */
    private function apiRoutes(): array
    {
        $out = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/')) {
                continue;
            }
            $uri = '/' . preg_replace('/\{[^}]+\}/', '1', $route->uri());
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $out[] = [$method, $uri];
            }
        }

        return $out;
    }

    public function test_it_is_off_unless_switched_on(): void
    {
        $this->assertFalse(config('mobile_api.enabled'));
        $this->assertSame('stock.counts.index', config('mobile_api.minimum_permission'));
        foreach (['false', '0', '', 'off', 'no'] as $value) {
            $this->assertFalse(filter_var($value, FILTER_VALIDATE_BOOL), "MOBILE_API_ENABLED=$value stays off");
        }
    }

    public function test_every_api_route_is_inside_the_gate(): void
    {
        $outside = [];
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/') && ! in_array('mobile.api', $route->gatherMiddleware(), true)) {
                $outside[] = $route->uri();
            }
        }
        $this->assertSame([], $outside);
        $this->assertGreaterThanOrEqual(14, count($this->apiRoutes()), 'login, logout, me, warehouses, items and stock counts');
    }

    public function test_switched_off_every_route_answers_404_before_any_token_or_database_work(): void
    {
        $this->tokenUser(['stock.counts.index']);
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        foreach ($this->apiRoutes() as [$method, $uri]) {
            foreach ([[], ['Authorization' => 'Bearer ' . self::TOKEN]] as $headers) {
                $this->defaultHeaders = [];   // withHeaders() is sticky between requests
                $response = $this->withHeaders($headers)->json($method, $uri, ['username' => 'counter', 'password' => 'synthetic-pass-1']);
                $response->assertStatus(404);
                $this->assertSame(['message' => 'Not found.'], $response->json(), "$method $uri");
            }
        }
        $this->assertSame(0, $queries, 'no query: the token is never looked up and the login never runs');
    }

    /** Phase 6E.3B Part H: even the right password gets no token and no stock data while the API is closed. */
    public function test_switched_off_a_correct_login_issues_no_token_and_no_data_route_returns_stock(): void
    {
        $user = StaffUser::query()->create(['name' => 'Synthetic Counter', 'username' => 'counter', 'password' => Hash::make('synthetic-pass-1'), 'is_active' => true]);
        SecurityPermission::query()->create(['staff_user_id' => $user->id, 'route_name' => 'stock.counts.index', 'can_view' => true]);
        $this->assertNull($user->fresh()->api_token);

        $login = $this->postJson('/api/auth/login', ['username' => 'counter', 'password' => 'synthetic-pass-1']);
        $login->assertStatus(404);
        $this->assertSame(['message' => 'Not found.'], $login->json(), 'no token in the answer');
        $this->assertNull($user->fresh()->api_token, 'no token stored');

        foreach ($this->apiRoutes() as [$method, $uri]) {
            $body = $this->json($method, $uri)->assertStatus(404)->getContent();
            foreach (['warehouse', 'item', 'stock', 'qty', 'quantity', 'data'] as $word) {
                $this->assertStringNotContainsStringIgnoringCase($word, $body, "$method $uri");
            }
        }
        $this->assertStringContainsString('NOT APPROVED', (string) file_get_contents(config_path('mobile_api.php')), 'the warning stays with the switch');
    }

    public function test_switched_off_repeated_logins_never_reach_the_rate_limiter(): void
    {
        $this->tokenUser();
        $cache = app('cache')->store()->getStore();
        $storage = (new \ReflectionProperty($cache, 'storage'))->getValue($cache);

        for ($i = 0; $i < 30; $i++) {
            $this->postJson('/api/auth/login', ['username' => 'counter', 'password' => 'wrong'])->assertStatus(404);
        }

        $after = (new \ReflectionProperty($cache, 'storage'))->getValue($cache);
        $this->assertSame($storage, $after, 'no limiter entry: the closed API cannot use up the web sign-in allowance of a shared address');

        // Switched on, the same request is counted again (the limiter itself is unchanged).
        config(['mobile_api.enabled' => true]);
        $this->postJson('/api/auth/login', ['username' => 'counter', 'password' => 'wrong']);
        $this->assertNotSame($storage, (new \ReflectionProperty($cache, 'storage'))->getValue($cache));
    }

    public function test_switched_on_the_data_routes_need_the_stock_counts_permission(): void
    {
        config(['mobile_api.enabled' => true]);
        $this->tokenUser();
        $auth = ['Authorization' => 'Bearer ' . self::TOKEN];

        $this->withHeaders($auth)->getJson('/api/auth/me')->assertOk();
        foreach (['/api/stock-counts', '/api/stock-counts/1', '/api/items', '/api/warehouses'] as $uri) {
            $this->withHeaders($auth)->getJson($uri)->assertForbidden();
        }
        $this->withHeaders($auth)->postJson('/api/stock-counts', ['warehouse_id' => 1])->assertForbidden();
        $this->withHeaders($auth)->deleteJson('/api/stock-counts/1')->assertForbidden();
        $this->defaultHeaders = [];   // withHeaders() is sticky between requests
        $this->getJson('/api/stock-counts')->assertUnauthorized();
    }

    public function test_switched_on_with_the_permission_the_existing_contract_is_unchanged(): void
    {
        config(['mobile_api.enabled' => true]);
        $user = $this->tokenUser(['stock.counts.index']);

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . self::TOKEN])->getJson('/api/stock-counts');

        $response->assertOk();
        $this->assertSame(self::TOKEN, $user->fresh()->api_token, 'the synthetic token is untouched');
    }

    public function test_d1_is_deliberately_left_as_it_is(): void
    {
        // The login answers with a token it does not store (D1). Not fixed here: a standalone fix would reopen the
        // API with no permission model (D2). The future API is a separate project (docs/future-features/stock-opname).
        $this->assertNotContains('api_token', (new StaffUser())->getFillable());
        $this->assertContains('api_token', (new StaffUser())->getHidden());
    }

    public function test_the_web_stock_count_pages_do_not_depend_on_the_api(): void
    {
        foreach (['stock.counts.index', 'stock.counts.show', 'stock.counts.approve', 'stock.counts.reject'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertFalse(str_starts_with($route->uri(), 'api/'), $name);
            $this->assertNotContains('mobile.api', $route->gatherMiddleware(), $name);
            $this->assertContains('staff.auth', $route->gatherMiddleware(), $name);
        }
        $web = file_get_contents(app_path('Http/Controllers/StockCountController.php'));
        $this->assertStringNotContainsString('Controllers\\Api', $web);
        $this->assertStringNotContainsString('/api/', $web);
    }
}
