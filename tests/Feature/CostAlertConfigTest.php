<?php

namespace Tests\Feature;

use App\Mail\DailyCostAlertMail;
use App\Models\AppSetting;
use App\Models\SecurityPermission;
use App\Models\StaffUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Daily Cost Alert fallbacks come from config/cost_alert.php (not env()), so they survive
 * `php artisan config:cache`. Settings saved in app_settings still win. Quinos is in-memory SQLite.
 */
class CostAlertConfigTest extends TestCase
{
    use IsolatedReportDatabases;

    private const DAY = '2026-10-30';

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        Mail::fake();
        config(['cost_alert.email' => '', 'cost_alert.threshold' => 45, 'cost_alert.item_threshold' => null]);
        $this->seedQuinos();
    }

    /** One closed day: 54.3 % cost overall; items at 90 %, 97 % and 2 % cost. */
    private function seedQuinos(): void
    {
        $q = Schema::connection('reports_mysql');
        $q->create('tbl_daily_procedures', function (Blueprint $t) {
            $t->date('date');
            $t->dateTime('closed')->nullable();
        });
        $q->create('v_order_index', function (Blueprint $t) {
            $t->dateTime('date');
            $t->string('department')->nullable();
            $t->string('category')->nullable();
            $t->string('description');
            $t->decimal('quantity', 12, 2);
            $t->decimal('unitPrice', 14, 2);
            $t->decimal('unitCost', 14, 2);
        });
        $db = DB::connection('reports_mysql');
        $db->table('tbl_daily_procedures')->insert(['date' => self::DAY, 'closed' => self::DAY . ' 23:30:00']);
        $row = fn ($d, $p, $c) => ['date' => self::DAY . ' 12:00:00', 'department' => 'Kitchen', 'category' => 'Food',
            'description' => $d, 'quantity' => 1.5, 'unitPrice' => $p, 'unitCost' => $c];
        $db->table('v_order_index')->insert([
            $row('Ninety', 100000, 90000),
            $row('Ninety-seven', 100000, 97000),
            $row('Twenty', 150000, 3000),
        ]);
    }

    /** @var array<int, mixed> bindings of the high-cost item query (its HAVING threshold) */
    private array $itemQueryBindings = [];

    private function runCheck(): void
    {
        DB::connection('reports_mysql')->listen(function ($q) {
            if (str_contains($q->sql, 'having')) {
                $this->itemQueryBindings = $q->bindings;
            }
        });
        $this->assertSame(0, Artisan::call('cost:check-daily', ['--date' => self::DAY, '--force' => true]));
    }

    /** The item threshold that reached the Quinos query (SQLite compares the bound value as text,
     *  so the item list itself is not checked here; on MySQL the comparison is numeric). */
    private function itemQueryThreshold(): mixed
    {
        return end($this->itemQueryBindings);
    }

    /** @return array<int, DailyCostAlertMail> */
    private function sent(): array
    {
        return Mail::sent(DailyCostAlertMail::class)->all();
    }

    private function admin(): StaffUser
    {
        $user = StaffUser::create(['name' => 'Cost ' . uniqid(), 'username' => 'c' . uniqid(), 'password' => bcrypt('x'), 'is_active' => true]);
        SecurityPermission::create(['staff_user_id' => $user->id, 'route_name' => 'settings.costAlert', 'can_view' => true]);

        return $user;
    }

    public function test_no_env_calls_outside_the_config_folder(): void
    {
        $hits = [];
        foreach ([app_path(), base_path('routes'), base_path('bootstrap'), base_path('database'), resource_path()] as $dir) {
            foreach (File::allFiles($dir) as $file) {
                if (str_ends_with($file->getFilename(), '.php') && !str_contains($file->getPathname(), 'bootstrap' . DIRECTORY_SEPARATOR . 'cache')
                    && preg_match('/(?<![\w>:$.])env\s*\(/',(string) file_get_contents($file->getPathname()))) {
                    $hits[] = $file->getRelativePathname();
                }
            }
        }
        $this->assertSame([], $hits, 'env() outside config/ returns null once the configuration is cached');
    }

    public function test_daily_check_uses_config_fallbacks(): void
    {
        config(['cost_alert.email' => 'one@example.test, two@example.test', 'cost_alert.threshold' => '50']);

        $this->runCheck();

        $sent = $this->sent();
        $this->assertCount(2, $sent);
        $this->assertTrue($sent[0]->hasTo('one@example.test'));
        $this->assertTrue($sent[1]->hasTo('two@example.test'));
        $this->assertSame(50.0, $sent[0]->threshold);
        $this->assertSame(95.0, $sent[0]->itemThreshold, 'unset item threshold falls back to 95 in the daily check');
        $this->assertSame(95.0, $this->itemQueryThreshold());
    }

    public function test_daily_check_item_threshold_from_config(): void
    {
        config(['cost_alert.email' => 'one@example.test', 'cost_alert.item_threshold' => '85']);

        $this->runCheck();

        $mail = $this->sent()[0];
        $this->assertSame(85.0, $mail->itemThreshold);
        $this->assertSame(85.0, $this->itemQueryThreshold());
    }

    public function test_saved_settings_win_over_config(): void
    {
        config(['cost_alert.email' => 'config@example.test', 'cost_alert.threshold' => 10, 'cost_alert.item_threshold' => 10]);
        AppSetting::set('cost_alert_email', 'saved@example.test');
        AppSetting::set('cost_threshold', 52);
        AppSetting::set('item_cost_threshold', 92);

        $this->runCheck();

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertTrue($sent[0]->hasTo('saved@example.test'));
        $this->assertSame(52.0, $sent[0]->threshold);
        $this->assertSame(92.0, $sent[0]->itemThreshold);
        $this->assertSame(92.0, $this->itemQueryThreshold());
    }

    public function test_daily_check_below_threshold_or_without_recipients_sends_nothing(): void
    {
        config(['cost_alert.email' => 'one@example.test', 'cost_alert.threshold' => 70]);
        $this->runCheck();
        $this->assertCount(0, $this->sent());

        config(['cost_alert.email' => '', 'cost_alert.threshold' => 45]);
        $this->runCheck();
        $this->assertCount(0, $this->sent());
    }

    public function test_settings_page_shows_config_fallbacks(): void
    {
        $user = $this->admin();
        config(['cost_alert.email' => 'page@example.test', 'cost_alert.threshold' => '47']);

        $this->withSession(['staff_user_id' => $user->id])->get(route('settings.costAlert'))->assertOk()
            ->assertViewHas('email', 'page@example.test')
            ->assertViewHas('costThreshold', '47')
            ->assertViewHas('itemCostThreshold', 80);

        config(['cost_alert.item_threshold' => '88']);
        $this->withSession(['staff_user_id' => $user->id])->get(route('settings.costAlert'))->assertOk()
            ->assertViewHas('itemCostThreshold', '88');

        AppSetting::set('item_cost_threshold', 91);
        $this->withSession(['staff_user_id' => $user->id])->get(route('settings.costAlert'))->assertOk()
            ->assertViewHas('itemCostThreshold', '91');
    }

    public function test_send_test_uses_config_fallbacks(): void
    {
        $user = $this->admin();
        config(['cost_alert.email' => 'test@example.test', 'cost_alert.threshold' => 40]);

        $this->withSession(['staff_user_id' => $user->id])->post(route('settings.costAlert.test'))->assertRedirect();

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertTrue($sent[0]->hasTo('test@example.test'));
        $this->assertSame(40.0, $sent[0]->threshold);
        $this->assertSame(80.0, $sent[0]->itemThreshold, 'settings page fallback stays 80');
    }

    public function test_config_file_holds_only_cacheable_values(): void
    {
        $values = require config_path('cost_alert.php');

        $this->assertSame(['email', 'threshold', 'item_threshold'], array_keys($values));
        foreach ($values as $v) {
            $this->assertTrue($v === null || is_scalar($v), 'config:cache needs plain values');
        }
    }
}
