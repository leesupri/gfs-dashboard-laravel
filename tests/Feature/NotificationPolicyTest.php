<?php

namespace Tests\Feature;

use App\Models\SecurityPermission;
use App\Models\StaffUser;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\Process\Process;
use Tests\Support\KitchenQuinosFixture;
use Tests\TestCase;

/**
 * Phase 6E.3B Part D (D-6E3A-10): one notification policy (resources/js/notifications.js). Success 4 s, information
 * 6 s, warning 10 s, error until dismissed; paused while hovered or focused; at most three on screen (one below 1024 px); repeats not
 * stacked. The timing logic itself runs in tests/js/notifications.test.mjs (Node, no packages), run from here;
 * layout, themes and reduced motion in a real browser (doc 29).
 */
class NotificationPolicyTest extends TestCase
{
    use KitchenQuinosFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
    }

    public function test_the_policy_and_its_timing_tests(): void
    {
        $source = (string) file_get_contents(resource_path('js/notifications.js'));
        $this->assertStringContainsString('export const DURATION = Object.freeze({ success: 4000, info: 6000, warning: 10000, error: null });', $source);
        $this->assertStringContainsString('export const MAX_VISIBLE = 3;', $source);
        $this->assertStringContainsString("export const NARROW_QUERY = '(max-width: 1023px)';", $source);
        $this->assertDoesNotMatchRegularExpression('/fetch\(|retry\(/', $source, 'a notification never retries an operation');

        $node = (new \Symfony\Component\Process\ExecutableFinder())->find('node');
        if ($node === null) {
            $this->markTestSkipped('Node is not installed: run tests/js/notifications.test.mjs where it is.');
        }
        $process = new Process([$node, base_path('tests/js/notifications.test.mjs')], base_path());
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertStringContainsString('14 passed', $process->getOutput());
    }

    public function test_the_layout_uses_the_shared_component_with_accessible_controls(): void
    {
        $user = StaffUser::query()->create(['name' => 'Synthetic viewer', 'username' => 'viewer', 'password' => Hash::make('synthetic-pass-1'), 'is_active' => true]);
        SecurityPermission::query()->create(['staff_user_id' => $user->id, 'route_name' => 'dashboard', 'can_view' => true]);

        $html = $this->withSession(['staff_user_id' => $user->id, 'error' => 'Could not save the synthetic record.'])
            ->get(route('welcome'))->assertOk()->getContent();

        $this->assertStringContainsString('x-data="gfsToast"', $html);
        $this->assertStringNotContainsString('function gfsToast', $html, 'no second copy of the logic in the page');
        $this->assertStringContainsString(':role="role(t)"', $html, 'errors are alerts, the rest status messages');
        $this->assertStringContainsString(':aria-label="`Close notification: ${t.title}`"', $html);
        $this->assertStringContainsString('-m-3.5 flex h-11 w-11', $html, '44px close target');
        $this->assertStringContainsString('@mouseenter="hold(t.id, \'hover\', true)"', $html);
        $this->assertStringContainsString('@focusin="hold(t.id, \'focus\', true)"', $html);
        $this->assertStringContainsString('Stays until you close it.', $html);
        $this->assertStringContainsString('>Close all</button>', $html);
        $this->assertStringContainsString('"type":"error","message":"Could not save the synthetic record."', $html, 'flash messages reach the toasts');
        $this->assertStringNotContainsString('—', substr($html, (int) strpos($html, 'id="toast-container"'), 6000), 'no em dash in the new copy');
    }

    public function test_the_kitchen_monitor_notices_follow_the_same_policy(): void
    {
        $board = (string) file_get_contents(resource_path('views/kitchen/monitor/_board.blade.php'));
        $script = (string) file_get_contents(resource_path('js/pages/kitchen-monitor.js'));

        $this->assertStringContainsString("import { createNotices, watchLimit } from '../notifications';", $script);
        $this->assertStringNotContainsString('}, 6000);', $script, 'no private timer: errors stay until closed');
        $this->assertStringContainsString('@click="dismissNotice(n.id)"', $board);
        $this->assertStringContainsString(':aria-label="`Close notice: ${n.title}`"', $board);
        $this->assertStringContainsString('flex h-11 w-11', $board);
        $this->assertStringContainsString(":role=\"n.type === 'error' ? 'alert' : 'status'\"", $board);
        $this->assertStringContainsString("import { DURATION } from '../notifications';", (string) file_get_contents(resource_path('js/pages/kitchen-service.js')));
    }

    public function test_reduced_motion_stops_the_toast_motion(): void
    {
        $css = (string) file_get_contents(resource_path('css/theme.css'));
        $this->assertMatchesRegularExpression('/@media \(prefers-reduced-motion: reduce\) \{\s*\.gfs-toast-progress \{ display: none; \}/', $css);
        $this->assertStringContainsString('.gfs-toast-stack { top: 4.5rem;', $css, 'below the header row');
    }

    public function test_on_narrow_screens_the_page_moves_down_instead_of_being_covered(): void
    {
        $user = StaffUser::query()->create(['name' => 'Synthetic Toast Narrow', 'username' => 'syn_toast_narrow', 'password' => bcrypt('x'), 'is_active' => true]);
        SecurityPermission::query()->create(['staff_user_id' => $user->id, 'route_name' => 'welcome', 'can_view' => true]);
        $html = $this->withSession(['staff_user_id' => $user->id])->get(route('welcome'))->assertOk()->getContent();

        // The space sits between the header and the page, so <main> (every form) starts below the notifications.
        $header = strpos($html, 'class="app-header shrink-0"');
        $space = strpos($html, '<div class="gfs-toast-space shrink-0" aria-hidden="true"></div>');
        $main = strpos($html, '<main id="main-content"');
        $this->assertNotFalse($space);
        $this->assertTrue($header < $space && $space < $main, 'header, then the reserved space, then the page');
        $this->assertStringNotContainsString('style="width:min(360px', $html, 'width and position come from theme.css');

        $css = (string) file_get_contents(resource_path('css/theme.css'));
        $this->assertStringContainsString('.gfs-toast-space { height: var(--gfs-toast-space, 0px); }', $css);
        $this->assertStringContainsString('.gfs-toast-stack > * { flex-shrink: 0; }', $css, 'a capped stack scrolls instead of clipping a long message');
        $this->assertMatchesRegularExpression('/@media \(max-width: 1023px\) \{\s*\.gfs-toast-stack \{ top: var\(--gfs-toast-top, 4\.5rem\); left: var\(--gfs-toast-left, 0\.5rem\); right: var\(--gfs-toast-right, 0\.5rem\); width: auto; max-height: 40dvh; \}/', $css);
        $this->assertStringContainsString('@media (min-width: 1024px) { .gfs-toast-space { display: none; } }', $css, 'desktop unchanged');
        $this->assertStringContainsString('if (this.$el) reserveSpace(this.$el);', (string) file_get_contents(resource_path('js/notifications.js')));
    }
}
