<?php

namespace App\Http\Controllers\Kitchen;

use App\Models\Kitchen\NoPreparationRule;
use App\Models\StaffAuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** Supervisor rules: items that are intentionally never prepared (order-integrity.md, 2.2). */
class RuleController extends KitchenController
{
    public function index()
    {
        $this->need(self::PERM_RULES);
        if ($view = $this->notReady('Exception rules')) {
            return $view;
        }

        return view('kitchen.rules', [
            'rules' => NoPreparationRule::query()->with('creator:id,name')->orderByDesc('active')->orderByDesc('id')->paginate(30),
            'settings' => [
                'Grace period before "not observed"' => config('kitchen.integrity.grace_seconds') . ' s',
                'Look-back of each check run' => config('kitchen.exceptions.check_lookback_hours') . ' h',
                'Repeated observation recorded at most every' => config('kitchen.exceptions.observation_interval_seconds') . ' s',
                'Burst grouping' => config('kitchen.exceptions.burst.threshold') . ' or more of one type in ' . config('kitchen.exceptions.burst.window_minutes') . ' min',
                'Related exceptions window' => config('kitchen.exceptions.related_window_minutes') . ' min',
                'Silent recurrence after' => implode(', ', (array) config('kitchen.exceptions.silent_recurrence_resolutions')),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $staff = $this->need(self::PERM_RULES);
        $data = $request->validate([
            'match_type' => ['required', Rule::in(['item_id', 'description_prefix'])],
            'match_value' => ['required', 'string', 'max:120', $request->input('match_type') === 'item_id' ? 'regex:/^\d+$/' : 'min:2'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);
        $rule = NoPreparationRule::query()->create($data + ['active' => true, 'created_by' => $staff->id]);
        StaffAuditLog::query()->create(['actor_staff_user_id' => $staff->id, 'action' => 'kitchen_rule.create',
            'description' => mb_substr("No-preparation rule #{$rule->id}: {$rule->match_type} = {$rule->match_value} ({$rule->reason})", 0, 500)]);

        return redirect()->route('kitchen.rules')->with('success', 'Rule added. It applies from the next check run; existing exceptions are not changed.');
    }

    public function deactivate(Request $request, int $rule)
    {
        $staff = $this->need(self::PERM_RULES);
        $r = NoPreparationRule::query()->where('active', true)->findOrFail($rule);
        $r->forceFill(['active' => false, 'deactivated_by' => $staff->id, 'deactivated_at' => Carbon::now()->format('Y-m-d H:i:s')])->save();
        StaffAuditLog::query()->create(['actor_staff_user_id' => $staff->id, 'action' => 'kitchen_rule.deactivate',
            'description' => mb_substr("No-preparation rule #{$r->id} deactivated: {$r->match_type} = {$r->match_value}", 0, 500)]);

        return redirect()->route('kitchen.rules')->with('success', 'Rule deactivated.');
    }
}
