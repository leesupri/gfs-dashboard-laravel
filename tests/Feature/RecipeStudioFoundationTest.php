<?php

namespace Tests\Feature;

use App\Http\Controllers\SecuritySettingController;
use App\Models\SecurityPermission;
use App\Models\StaffUser;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Recipe Studio Phase 0 (docs/recipe-studio/): only a disabled-by-default flag exists.
 * Neither value of the flag may add routes, navigation, permissions or tables, and
 * enabling it must never grant access by itself.
 */
class RecipeStudioFoundationTest extends TestCase
{
    use IsolatedReportDatabases;

    private const LAN = 'http://192.168.1.20:8090';

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        config(['app.url' => 'https://portal.example.com', 'trustedproxy.proxies' => '172.19.0.1']);
    }

    public function test_flag_is_off_by_default_and_is_a_plain_boolean(): void
    {
        $config = require config_path('recipe_studio.php');

        $this->assertSame(['enabled'], array_keys($config), 'Phase 0 ships the flag only');
        $this->assertIsBool($config['enabled']);
        $this->assertMatchesRegularExpression(
            "/'enabled'\s*=>\s*\(bool\)\s*env\('RECIPE_STUDIO_ENABLED',\s*false\)/",
            File::get(config_path('recipe_studio.php')),
            'the default when the variable is absent is off'
        );
        // Cacheable: plain scalars only, so `config:cache` can serialise it.
        $this->assertSame($config, unserialize(serialize($config)));
    }

    public function test_env_example_documents_the_flag_as_off(): void
    {
        $this->assertMatchesRegularExpression('/^RECIPE_STUDIO_ENABLED=false$/m', File::get(base_path('.env.example')));
    }

    public function test_no_routes_exist_with_the_flag_off_or_on(): void
    {
        foreach ([false, true] as $enabled) {
            config(['recipe_studio.enabled' => $enabled]);
            foreach (Route::getRoutes() as $route) {
                $this->assertStringNotContainsStringIgnoringCase('recipe-studio', $route->uri());
                $this->assertStringNotContainsString('recipeStudio', (string) $route->getName());
            }
        }
    }

    public function test_no_permission_is_offered_or_mapped(): void
    {
        $catalogue = (new \ReflectionProperty(SecuritySettingController::class, 'availableRoutes'))
            ->getValue(new SecuritySettingController());

        foreach (array_keys($catalogue) as $routeName) {
            $this->assertStringNotContainsString('recipeStudio', $routeName);
        }
        $this->assertStringNotContainsString('recipeStudio', File::get(app_path('Http/Middleware/CheckRoutePermission.php')));
    }

    public function test_enabling_the_flag_grants_nobody_access(): void
    {
        config(['recipe_studio.enabled' => true]);
        $user = $this->staffWithEveryPermission();

        $this->assertFalse($user->fresh()->hasAccess('recipeStudio.index'));
    }

    public function test_sidebar_is_unchanged_with_the_flag_off_or_on(): void
    {
        $user = $this->staffWithEveryPermission();

        foreach ([false, true] as $enabled) {
            config(['recipe_studio.enabled' => $enabled]);
            $html = $this->withSession(['staff_user_id' => $user->id])->get(self::LAN . '/welcome')->assertOk()->getContent();

            $this->assertStringNotContainsStringIgnoringCase('Recipe Studio', $html);
            $this->assertStringNotContainsStringIgnoringCase('recipe-studio', $html);
            $this->assertStringContainsString('Item Engineering', $html, 'the existing menu still renders');
        }
    }

    public function test_unknown_recipe_studio_address_is_not_found_even_when_enabled(): void
    {
        config(['recipe_studio.enabled' => true]);
        $user = $this->staffWithEveryPermission();

        $this->withSession(['staff_user_id' => $user->id])->get(self::LAN . '/recipe-studio')->assertNotFound();
    }

    public function test_no_tables_or_migrations_are_added_in_phase_0(): void
    {
        foreach (File::files(database_path('migrations')) as $file) {
            $this->assertDoesNotMatchRegularExpression('/recipe_studio|rs_projects|rs_recipe/i', $file->getContents(), $file->getFilename());
        }
    }

    private function staffWithEveryPermission(): StaffUser
    {
        $user = StaffUser::create(['name' => 'RS Test', 'username' => 'rs' . uniqid(), 'password' => bcrypt('secret-pass'), 'is_active' => true]);
        $catalogue = (new \ReflectionProperty(SecuritySettingController::class, 'availableRoutes'))
            ->getValue(new SecuritySettingController());
        foreach (array_keys($catalogue) as $routeName) {
            SecurityPermission::create(['staff_user_id' => $user->id, 'route_name' => $routeName, 'can_view' => true]);
        }

        return $user;
    }
}
