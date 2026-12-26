<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\NoPreparationRule;
use App\Models\StaffAuditLog;
use App\Services\Kitchen\Routing\CategoryRulePreview;
use App\Services\Kitchen\Routing\NoPreparationPolicy;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 3 refinement 1: category-level no-preparation rules with item overrides, a preview before
 * applying, reasons, permissions and an audit trail. Nothing is excluded automatically.
 */
class NoPreparationCategoryTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->quinos()->table('tbl_items')->whereIn('id', [102, 104])->update(['category_id' => 40]);   // Es Teh (bar KDS), Air Mineral (paper only)
        $this->collect();
    }

    public function test_precedence_item_override_then_item_then_category_then_prefix(): void
    {
        $rule = fn (array $a) => new NoPreparationRule($a + ['active' => true, 'effect' => 'exclude', 'reason' => 'x']);
        $policy = new NoPreparationPolicy([
            $rule(['match_type' => 'category_id', 'match_value' => '40']),
            $rule(['match_type' => 'item_id', 'match_value' => '102', 'effect' => 'include']),
            $rule(['match_type' => 'description_prefix', 'match_value' => 'Air']),
        ]);
        $this->assertNull($policy->excludedBy(102, 40, 'Es Teh'), 'an item override keeps the item expected');
        $this->assertSame('category_id', $policy->excludedBy(104, 40, 'Air Mineral')->match_type);
        $this->assertSame('description_prefix', $policy->excludedBy(999, null, 'Air Soda')->match_type);
        $this->assertNull($policy->excludedBy(101, 1, 'Nasi Goreng'));
    }

    public function test_a_category_rule_is_previewed_hashed_reasoned_and_audited(): void
    {
        $editor = $this->kitchenStaff(['kitchen.exceptions.rules', 'kitchen.exceptions.view'], 'Editor');
        $this->actingAsStaff($this->kitchenStaff(['kitchen.exceptions.view']))->get(route('kitchen.rules.preview', ['category_id' => 40]))->assertForbidden();

        $p = app(CategoryRulePreview::class)->preview(40);
        $this->assertSame(2, $p['counts']['total']);
        $this->assertSame(2, $p['counts']['routed'], 'Es Teh (Kitchen Display) and Air Mineral (paper) are routed: the preview warns');
        $this->actingAsStaff($editor)->get(route('kitchen.rules.preview', ['category_id' => 40]))->assertOk()->assertSee('Es Teh')->assertSee('Air Mineral');
        $this->assertSame(0, NoPreparationRule::query()->count(), 'previewing changes nothing');

        // Without the preview hash (or after the category changed) the apply goes back to the preview.
        $this->actingAsStaff($editor)->post(route('kitchen.rules.store'), ['match_type' => 'category_id', 'match_value' => '40', 'reason' => 'Drinks are poured at the bar'])
            ->assertRedirect(route('kitchen.rules.preview', ['category_id' => 40, 'reason' => 'Drinks are poured at the bar']));
        $this->actingAsStaff($editor)->post(route('kitchen.rules.store'), ['match_type' => 'category_id', 'match_value' => '40', 'preview_hash' => $p['hash']])
            ->assertSessionHasErrors('reason');
        $this->assertSame(0, NoPreparationRule::query()->count());

        $this->actingAsStaff($editor)->post(route('kitchen.rules.store'), ['match_type' => 'category_id', 'match_value' => '40', 'preview_hash' => $p['hash'],
            'reason' => 'Drinks are poured at the bar'])->assertRedirect(route('kitchen.rules'));
        $this->assertSame(1, NoPreparationRule::query()->where('match_type', 'category_id')->where('effect', 'exclude')->count());
        $this->assertTrue(StaffAuditLog::query()->where('description', 'like', '%category%40%')->exists());

        // An item override keeps one prepared item expected; an override cannot be a category or prefix.
        $this->actingAsStaff($editor)->post(route('kitchen.rules.store'), ['match_type' => 'item_id', 'match_value' => '102', 'effect' => 'include', 'reason' => 'Es Teh is made in the kitchen'])
            ->assertRedirect(route('kitchen.rules'));
        $this->actingAsStaff($editor)->post(route('kitchen.rules.store'), ['match_type' => 'description_prefix', 'match_value' => 'Es', 'effect' => 'include', 'reason' => 'Not allowed'])
            ->assertSessionHasErrors('effect');
        $policy = NoPreparationPolicy::load();
        $this->assertFalse($policy->excluded(102, 40, 'Es Teh'));
        $this->assertTrue($policy->excluded(104, 40, 'Air Mineral'));
        $this->assertSame('kept_by_override', collect(app(CategoryRulePreview::class)->preview(40)['items'])->firstWhere('id', 102)['outcome'] ?? null);
    }

    public function test_the_category_migration_refuses_to_roll_back_over_category_rules(): void
    {
        NoPreparationRule::query()->create(['match_type' => 'category_id', 'match_value' => '40', 'effect' => 'exclude', 'reason' => 'Drinks', 'active' => true, 'created_by' => 1]);
        $this->clearBusinessDates();   // Phase 6C.1A's two migrations are the newest: emptied, they roll back first, so this migration's own guard is tested
        $this->expectExceptionMessage('rollback refused');
        \Illuminate\Support\Facades\Artisan::call('migrate:rollback', ['--database' => 'mysql', '--path' => 'database/migrations/kitchen', '--step' => 13, '--force' => true]);   // +1: the Phase 6C.2C routing-rule migration is the newest (empty here, it rolls back first); +1: the Phase 6C.2F routing-responsibility migration is newer still (no rules use it here, it rolls back first); +1: the Phase 6E.4B.1 staff-observation migration is newer still (empty here, it rolls back first)   // Phase 5A, 6A and 6B each added one migration after it, Phase 6C.1A two
    }
}
