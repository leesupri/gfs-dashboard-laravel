<?php

namespace App\Http\Controllers\Kitchen;

use App\Models\Kitchen\NoPreparationRule;
use App\Models\StaffAuditLog;
use App\Services\Kitchen\Monitor\KitchenSettings;
use App\Services\Kitchen\Routing\CategoryRulePreview;
use App\Services\Kitchen\Routing\NoPreparationPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Supervisor rules: items that are intentionally never prepared (order-integrity.md, 2.2).
 * Item, description-prefix and (Phase 3) category rules, plus item overrides that keep one item
 * of an excluded category expected. A category rule is applied only from its preview, and only
 * if the items have not changed since the preview. Nothing is excluded automatically.
 */
class RuleController extends KitchenController
{
    public function index(KitchenSettings $settings)
    {
        $this->need(self::PERM_RULES);
        if ($view = $this->notReady('Exception rules')) {
            return $view;
        }
        $cfg = $settings->effectiveConfig();

        return view('kitchen.rules', [
            'rules' => NoPreparationRule::query()->with('creator:id,name')->orderByDesc('active')->orderByDesc('id')->paginate(30),
            'categories' => NoPreparationPolicy::categoriesSupported(),
            'categoryNames' => \App\Models\Kitchen\CategorySnapshot::currentNames(),
            'settings' => [
                'Grace period before "not observed"' => config('kitchen.integrity.grace_seconds') . ' s',
                'Look-back of each check run' => config('kitchen.exceptions.check_lookback_hours') . ' h',
                'Repeated observation recorded at most every' => config('kitchen.exceptions.observation_interval_seconds') . ' s',
                'Burst grouping' => config('kitchen.exceptions.burst.threshold') . ' or more of one type in ' . config('kitchen.exceptions.burst.window_minutes') . ' min',
                'Related exceptions window' => config('kitchen.exceptions.related_window_minutes') . ' min',
                'Silent recurrence after' => implode(', ', (array) config('kitchen.exceptions.silent_recurrence_resolutions')),
                'Configuration evidence stale after' => $cfg['routing']['stale_after_seconds'] . ' s',
                'Configuration change window' => $cfg['routing']['change_window_seconds'] . ' s',
            ],
        ]);
    }

    /** The items a category rule would affect, before it is applied. */
    public function preview(Request $request, CategoryRulePreview $preview)
    {
        $this->need(self::PERM_RULES);
        if ($view = $this->notReady('Category rule preview')) {
            return $view;
        }
        abort_unless(NoPreparationPolicy::categoriesSupported(), 404);
        $data = $request->validate(['category_id' => ['required', 'integer', 'min:0'], 'reason' => ['nullable', 'string', 'max:255']]);

        return view('kitchen.rules-preview', ['p' => $preview->preview((int) $data['category_id']), 'reason' => $data['reason'] ?? '']);
    }

    public function store(Request $request, CategoryRulePreview $preview)
    {
        $staff = $this->need(self::PERM_RULES);
        $categories = NoPreparationPolicy::categoriesSupported();
        $types = $categories ? ['item_id', 'description_prefix', 'category_id'] : ['item_id', 'description_prefix'];
        $data = $request->validate([
            'match_type' => ['required', Rule::in($types)],
            'match_value' => ['required', 'string', 'max:120', in_array($request->input('match_type'), ['item_id', 'category_id'], true) ? 'regex:/^\d+$/' : 'min:2'],
            'effect' => ['nullable', Rule::in(['exclude', 'include'])],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
            'preview_hash' => ['nullable', 'string', 'size:40'],
        ]);
        $effect = $data['effect'] ?? 'exclude';
        if ($effect === 'include' && $data['match_type'] !== 'item_id') {
            throw ValidationException::withMessages(['effect' => 'Only an item can be kept as an override.']);
        }
        if ($effect === 'include' && ! $categories) {
            throw ValidationException::withMessages(['effect' => 'Item overrides need the Phase 3 kitchen migration.']);
        }
        $value = trim($data['match_value']);
        $duplicate = NoPreparationRule::query()->where('active', true)->where('match_type', $data['match_type'])->where('match_value', $value)
            ->when($categories, fn ($q) => $q->where('effect', $effect))->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['match_value' => 'An active rule with this match already exists.']);
        }

        $detail = '';
        if ($data['match_type'] === 'category_id') {
            // Applied only from the preview, and only if the reviewed list still holds.
            $p = $preview->preview((int) $value);
            if (! hash_equals($p['hash'], (string) ($data['preview_hash'] ?? ''))) {
                return redirect()->route('kitchen.rules.preview', ['category_id' => $value, 'reason' => $data['reason']])
                    ->with('error', 'The items in this category changed since the preview (or it was not previewed). Review them again.');
            }
            $detail = sprintf(' Preview: %d item(s), %d to be excluded (%d with kitchen or paper routing), %d kept by overrides, %d already excluded.',
                $p['counts']['total'], $p['counts']['excluded'], $p['counts']['routed'], $p['counts']['kept_by_override'], $p['counts']['already_excluded']);
        }

        $row = $categories ? ['effect' => $effect] : [];
        $rule = NoPreparationRule::query()->create(['match_type' => $data['match_type'], 'match_value' => $value, 'reason' => $data['reason'],
            'active' => true, 'created_by' => $staff->id] + $row);
        StaffAuditLog::query()->create(['actor_staff_user_id' => $staff->id, 'action' => 'kitchen_rule.create',
            'description' => mb_substr("No-preparation rule #{$rule->id}: {$rule->match_type} = {$rule->match_value}"
                . ($effect === 'include' ? ' (item override: kept expected)' : '') . " ({$rule->reason}).{$detail}", 0, 500)]);

        $message = $effect === 'include'
            ? 'Override added: this item stays expected even if its category is excluded. It applies from the next check run.'
            : 'Rule added. It applies from the next check run; existing exceptions are not changed until then.';

        return redirect()->route('kitchen.rules')->with('success', $message);
    }

    public function deactivate(Request $request, int $rule)
    {
        $staff = $this->need(self::PERM_RULES);
        $r = NoPreparationRule::query()->where('active', true)->findOrFail($rule);
        $r->forceFill(['active' => false, 'deactivated_by' => $staff->id, 'deactivated_at' => Carbon::now()->format('Y-m-d H:i:s')])->save();
        StaffAuditLog::query()->create(['actor_staff_user_id' => $staff->id, 'action' => 'kitchen_rule.deactivate',
            'description' => mb_substr("No-preparation rule #{$r->id} deactivated: {$r->match_type} = {$r->match_value}"
                . (($r->effect ?? 'exclude') === 'include' ? ' (item override)' : ''), 0, 500)]);

        return redirect()->route('kitchen.rules')->with('success', 'Rule deactivated.');
    }
}
