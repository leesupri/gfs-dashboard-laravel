<?php

namespace App\Http\Controllers;

use App\Models\MenuCostPolicy;
use App\Models\MenuCostRecipientGroup;
use App\Models\StaffAuditLog;
use App\Services\MenuCost\MenuCostEvaluator;
use App\Services\MenuCost\MenuCostSettings;
use App\Services\Reports\ItemEngineeringReport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Settings → Menu Cost Alerts.
 *   settings.menuCostAlert             thresholds (global, department, category, item) and the automatic schedule
 *   settings.menuCostAlert.recipients  recipient groups and their addresses
 * Every change is validated and audited. Quinos is only read (names of departments, categories, items).
 */
class MenuCostAlertSettingController extends Controller
{
    public function index(MenuCostSettings $settings)
    {
        $report = app(ItemEngineeringReport::class);
        $departments = collect();
        $categories = collect();
        $quinosError = false;
        try {
            $departments = $report->departments();
            $categories = $report->categories();
        } catch (Throwable) {
            $quinosError = true;
        }

        return view('settings.menu-cost-alert.index', [
            'title'       => 'Menu Cost Alerts',
            's'           => $settings->all(),
            'policies'    => MenuCostPolicy::orderBy('scope')->orderBy('scope_name')->get(),
            'departments' => $departments,
            'categories'  => $categories,
            'quinosError' => $quinosError,
            'lastRun'     => $settings->state('last_run'),
            'groups'      => MenuCostRecipientGroup::orderBy('custom')->orderBy('name')->get(),
            'canRecipients' => app('currentStaffUser')->hasAccess('settings.menuCostAlert.recipients'),
        ]);
    }

    public function update(Request $request, MenuCostSettings $settings)
    {
        $input = $request->all();
        foreach (MenuCostSettings::DEFINITIONS as $key => $def) {
            if ($def[1] === 'bool') {
                $input[$key] = $request->boolean($key);
            }
        }
        $data = validator($input, MenuCostSettings::rules(), [
            'high_pct.gt' => 'The high-cost threshold must be above the warning threshold.',
        ])->validate();

        $changed = $settings->save(array_intersect_key($data, MenuCostSettings::DEFINITIONS));
        app(MenuCostEvaluator::class)->reset();
        if ($changed) {
            $this->audit('menu_cost_alert.policy', 'Menu cost settings: ' . collect($changed)->map(
                fn ($v, $k) => $k . ' ' . var_export($v[0], true) . ' → ' . var_export($v[1], true)
            )->implode(', '));
        }

        return redirect()->route('settings.menuCostAlert')->with('success', $changed ? 'Settings saved.' : 'Nothing changed.');
    }

    /** Add or replace the thresholds of one department, category or item. */
    public function storePolicy(Request $request)
    {
        $data = $request->validate([
            'scope'        => ['required', Rule::in(array_keys(MenuCostPolicy::SCOPES))],
            'department_id' => ['required_if:scope,department', 'nullable', 'integer', 'min:1'],
            'category_id'  => ['required_if:scope,category', 'nullable', 'integer', 'min:1'],
            'item_code'    => ['required_if:scope,item', 'nullable', 'string', 'max:60'],
            'warning_pct'  => ['nullable', 'numeric', 'decimal:0,1', 'min:1', 'max:500'],
            'high_pct'     => ['nullable', 'numeric', 'decimal:0,1', 'min:1', 'max:1000'],
            'increase_pct' => ['nullable', 'numeric', 'decimal:0,1', 'min:0.5', 'max:1000'],
        ]);
        $data += ['warning_pct' => null, 'high_pct' => null, 'increase_pct' => null];
        if ($data['warning_pct'] === null && $data['high_pct'] === null && $data['increase_pct'] === null) {
            throw ValidationException::withMessages(['warning_pct' => 'Set at least one threshold.']);
        }
        if ($data['warning_pct'] !== null && $data['high_pct'] !== null && (float) $data['high_pct'] <= (float) $data['warning_pct']) {
            throw ValidationException::withMessages(['high_pct' => 'The high-cost threshold must be above the warning threshold.']);
        }

        [$id, $name] = $this->resolveScope($data);
        $policy = MenuCostPolicy::updateOrCreate(
            ['scope' => $data['scope'], 'scope_id' => $id],
            [
                'scope_name'   => mb_substr($name, 0, 150),
                'warning_pct'  => $data['warning_pct'],
                'high_pct'     => $data['high_pct'],
                'increase_pct' => $data['increase_pct'],
                'updated_by'   => app('currentStaffUser')->id,
            ],
        );
        app(MenuCostEvaluator::class)->reset();
        $this->audit('menu_cost_alert.policy', sprintf('Cost policy %s %s: warning %s, high %s, increase %s',
            MenuCostPolicy::SCOPES[$policy->scope], $policy->scope_name, $policy->warning_pct ?? 'inherit',
            $policy->high_pct ?? 'inherit', $policy->increase_pct ?? 'inherit'));

        return redirect()->route('settings.menuCostAlert')->with('success', MenuCostPolicy::SCOPES[$policy->scope] . " thresholds saved for {$policy->scope_name}.");
    }

    public function destroyPolicy(MenuCostPolicy $policy)
    {
        $label = MenuCostPolicy::SCOPES[$policy->scope] . ' ' . $policy->scope_name;
        $policy->delete();
        app(MenuCostEvaluator::class)->reset();
        $this->audit('menu_cost_alert.policy', "Removed cost policy {$label} (it inherits again)");

        return redirect()->route('settings.menuCostAlert')->with('success', "Removed the thresholds of {$label}.");
    }

    /* ─────────────── recipients ─────────────── */

    public function recipients()
    {
        return view('settings.menu-cost-alert.recipients', [
            'title'  => 'Menu Cost Alert Recipients',
            'groups' => MenuCostRecipientGroup::orderBy('custom')->orderBy('name')->get(),
        ]);
    }

    public function storeGroup(Request $request)
    {
        $data = $this->validateGroup($request);
        $key = 'custom-' . Str::slug(mb_substr($data['name'], 0, 30)) . '-' . Str::lower(Str::random(4));
        $group = MenuCostRecipientGroup::create(['key' => $key, 'custom' => true] + $data);
        $this->audit('menu_cost_alert.recipients', "Added recipient group {$group->name} (" . count($group->addresses()) . ' address(es))');

        return redirect()->route('settings.menuCostAlert.recipients')->with('success', "Group {$group->name} added.");
    }

    public function updateGroup(Request $request, MenuCostRecipientGroup $group)
    {
        $data = $this->validateGroup($request);
        if (!$group->custom) {
            $data['name'] = $group->name; // the standard groups keep their names
        }
        $before = $group->addresses();
        $group->fill($data)->save();
        $after = $group->addresses();
        $this->audit('menu_cost_alert.recipients', sprintf('Recipient group %s: %d added, %d removed, %d total; active %s, daily %s, weekly %s',
            $group->name, count(array_diff($after, $before)), count(array_diff($before, $after)), count($after),
            $group->active ? 'yes' : 'no', $group->receives_daily ? 'yes' : 'no', $group->receives_weekly ? 'yes' : 'no'));

        return redirect()->route('settings.menuCostAlert.recipients')->with('success', "Group {$group->name} saved.");
    }

    public function destroyGroup(MenuCostRecipientGroup $group)
    {
        if (!$group->custom) {
            return redirect()->route('settings.menuCostAlert.recipients')->with('error', 'Standard groups cannot be removed; deactivate them instead.');
        }
        $name = $group->name;
        $group->delete();
        $this->audit('menu_cost_alert.recipients', "Removed recipient group {$name}");

        return redirect()->route('settings.menuCostAlert.recipients')->with('success', "Group {$name} removed.");
    }

    private function validateGroup(Request $request): array
    {
        $data = $request->validate([
            'name'   => ['required', 'string', 'max:100'],
            'emails' => ['nullable', 'string', 'max:4000'],
        ]);
        $emails = array_values(array_unique(array_filter(array_map(
            fn ($e) => strtolower(trim($e)),
            preg_split('/[\s,;]+/', (string) ($data['emails'] ?? '')) ?: []
        ))));
        $invalid = array_filter($emails, fn ($e) => !filter_var($e, FILTER_VALIDATE_EMAIL));
        if ($invalid) {
            throw ValidationException::withMessages(['emails' => 'Not a valid address: ' . implode(', ', array_slice($invalid, 0, 3))]);
        }
        if (count($emails) > 50) {
            throw ValidationException::withMessages(['emails' => 'At most 50 addresses per group.']);
        }

        return [
            'name'            => trim($data['name']),
            'emails'          => $emails,
            'active'          => $request->boolean('active'),
            'receives_daily'  => $request->boolean('receives_daily'),
            'receives_weekly' => $request->boolean('receives_weekly'),
        ];
    }

    /** [Quinos id, name] of the chosen department, category or item (read-only lookups). */
    private function resolveScope(array $data): array
    {
        $db = DB::connection('reports_mysql');
        $row = match ($data['scope']) {
            'department' => $db->table('tbl_departments')->where('id', (int) $data['department_id'])->first(['id', 'name']),
            'category'   => $db->table('tbl_categories')->where('id', (int) $data['category_id'])->first(['id', 'name']),
            'item'       => $db->table('tbl_items')->where('code', trim((string) $data['item_code']))->first(['id', 'code', 'name']),
        };
        if (!$row) {
            throw ValidationException::withMessages([
                $data['scope'] === 'item' ? 'item_code' : $data['scope'] . '_id' => 'Not found in Quinos.',
            ]);
        }

        return [(int) $row->id, $data['scope'] === 'item' ? "{$row->name} ({$row->code})" : (string) $row->name];
    }

    private function audit(string $action, string $description): void
    {
        StaffAuditLog::create([
            'actor_staff_user_id' => app('currentStaffUser')->id,
            'action'              => $action,
            'description'         => $description,
        ]);
    }
}
