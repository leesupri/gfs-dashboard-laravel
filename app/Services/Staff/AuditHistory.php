<?php

namespace App\Services\Staff;

use App\Models\StaffAuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Phase 6E.3A (D-RM05-3): the read-only staff audit history (staff_audit_logs).
 *
 * One record of administrative changes: staff accounts, permissions, and the audited actions of other modules
 * (Kitchen, menu cost alerts, report cache, stock counts). It is not the page-visit log (user_page_logs, Settings,
 * Page Activity Log), not Quinos activity (Reports, Activity Log), not Kitchen evidence and not the application log.
 *
 * What it shows, by design:
 *  - staff and permission rows (JSON written by StaffAdministration): only the fields listed in FIELDS, the
 *    permission names, the refusal reason as its fixed message, and who changed a password (self or administrator).
 *    Name and email were stored only as "changed", "set" or "not set". Nothing else from the JSON is shown;
 *  - other modules' rows (plain sentences): the sentence, with email addresses and token-like strings masked.
 * Nothing can be edited, deleted or exported here.
 */
final class AuditHistory
{
    public const PER_PAGE = 50;

    public const MAX_DAYS = 366;

    /** module key => [label, action prefixes] */
    public const MODULES = [
        'staff'        => ['Staff accounts', ['staff.']],
        'permissions'  => ['Permissions', ['permissions.']],
        'kitchen'      => ['Kitchen operations', ['kitchen_']],
        'menu_cost'    => ['Menu cost alerts', ['menu_cost_alert.']],
        'report_cache' => ['Report cache', ['report_cache.']],
        'stock'        => ['Stock counts', ['stock_count.']],
    ];

    /** Known events with their labels. A refused attempt is the same event with ".refused" (Outcome: Refused). */
    public const EVENTS = [
        'staff.created'                   => 'Account created',
        'staff.updated'                   => 'Account details changed',
        'staff.activated'                 => 'Account activated',
        'staff.deactivated'               => 'Account deactivated',
        'staff.deleted'                   => 'Account deleted',
        'staff.password_reset'            => 'Password reset by an administrator',
        'staff.password_changed'          => 'Password changed by the account holder',
        'permissions.updated'             => 'Permissions changed',
        'stock_count.approve'             => 'Stock count approved',
        'stock_count.reject'              => 'Stock count rejected',
        'kitchen_investigation.raw'       => 'Raw kitchen evidence viewed',
        'kitchen_reports.export'          => 'Kitchen report exported',
        'kitchen_service.direct_override' => 'Direct service override',
        'kitchen_setting.change'          => 'Kitchen setting changed',
        'menu_cost_alert.create'          => 'Menu cost alert created',
        'menu_cost_alert.policy'          => 'Menu cost policy changed',
        'menu_cost_alert.recipients'      => 'Menu cost recipients changed',
        'report_cache.refresh'            => 'Cached report refreshed',
        'report_cache.clear'              => 'Report cache cleared',
        'report_cache.prune'              => 'Report cache pruned',
        'report_cache.policy'             => 'Report cache policy changed',
    ];

    /** Staff fields that may be shown, with their labels. */
    private const FIELDS = [
        'username'              => 'Username',
        'title'                 => 'Title',
        'name'                  => 'Name',
        'email'                 => 'Email',
        'is_active'             => 'Active',
        'restrict_today_report' => "Today's reports restricted",
    ];

    /** @return array{from: string, to: string, actor: ?int, target: ?int, event: string, module: string, outcome: string, q: string} */
    public function filters(Request $request): array
    {
        $today = CarbonImmutable::now(config('app.timezone'))->startOfDay();
        $from = $this->date($request->query('from')) ?? $today->subDays(6);
        $to = $this->date($request->query('to')) ?? $today;
        if ($from->greaterThan($to)) {
            [$from, $to] = [$to, $from];
        }
        if ($from->diffInDays($to) > self::MAX_DAYS) {
            $from = $to->subDays(self::MAX_DAYS);
        }
        $id = fn ($v) => is_scalar($v) && ctype_digit((string) $v) ? (int) $v : null;
        $event = (string) $request->query('event', '');
        $module = (string) $request->query('module', '');
        $outcome = (string) $request->query('outcome', '');

        return [
            'from'    => $from->toDateString(),
            'to'      => $to->toDateString(),
            'actor'   => $id($request->query('actor')),
            'target'  => $id($request->query('target')),
            'event'   => array_key_exists($event, self::EVENTS) ? $event : '',
            'module'  => array_key_exists($module, self::MODULES) ? $module : '',
            'outcome' => in_array($outcome, ['done', 'refused'], true) ? $outcome : '',
            'q'       => mb_substr(trim((string) $request->query('q', '')), 0, 100),
        ];
    }

    public function search(array $f): Paginator
    {
        $tz = config('app.timezone');
        $from = CarbonImmutable::parse($f['from'], $tz)->startOfDay();
        $to = CarbonImmutable::parse($f['to'], $tz)->endOfDay();

        return StaffAuditLog::query()
            ->with(['actor:id,name,username', 'target:id,name,username'])
            ->select(['id', 'actor_staff_user_id', 'target_staff_user_id', 'action', 'description', 'created_at'])
            ->whereBetween('created_at', [$from, $to])
            ->when($f['actor'] !== null, fn (Builder $q) => $q->where('actor_staff_user_id', $f['actor']))
            ->when($f['target'] !== null, fn (Builder $q) => $q->where('target_staff_user_id', $f['target']))
            ->when($f['event'] !== '', fn (Builder $q) => $q->whereIn('action', [$f['event'], $f['event'] . '.refused']))
            ->when($f['module'] !== '', fn (Builder $q) => $q->where(function (Builder $w) use ($f) {
                foreach (self::MODULES[$f['module']][1] as $prefix) {
                    $w->orWhereRaw("action LIKE ? ESCAPE '!'", [$this->escapeLike($prefix) . '%']);
                }
            }))
            ->when($f['outcome'] === 'refused', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->whereRaw("action LIKE ? ESCAPE '!'", ['%.refused'])->orWhereRaw("action LIKE ? ESCAPE '!'", ['%!_refused'])))
            ->when($f['outcome'] === 'done', fn (Builder $q) => $q
                ->whereRaw("action NOT LIKE ? ESCAPE '!'", ['%.refused'])->whereRaw("action NOT LIKE ? ESCAPE '!'", ['%!_refused']))
            // Search: the event, the staff involved (name or username), and the recorded text. A row whose text holds
            // an email address is never matched on its text, so a search cannot confirm a hidden address.
            ->when($f['q'] !== '', fn (Builder $q) => $q->where(function (Builder $w) use ($f) {
                $like = '%' . $this->escapeLike($f['q']) . '%';
                $staff = fn (Builder $s) => $s->whereRaw("name LIKE ? ESCAPE '!'", [$like])->orWhereRaw("username LIKE ? ESCAPE '!'", [$like]);
                $w->whereRaw("action LIKE ? ESCAPE '!'", [$like])
                    ->orWhereHas('actor', $staff)
                    ->orWhereHas('target', $staff)
                    ->orWhere(fn (Builder $d) => $d->whereRaw("description LIKE ? ESCAPE '!'", [$like])
                        ->whereRaw("description NOT LIKE ? ESCAPE '!'", ['%@%']));
            }))
            ->orderByDesc('id')
            ->simplePaginate(self::PER_PAGE)
            ->withQueryString();
    }

    /** One row as the page shows it. Only safe values. */
    public function present(StaffAuditLog $log): array
    {
        $action = (string) $log->action;
        $refused = str_ends_with($action, '.refused') || str_ends_with($action, '_refused');
        $event = $refused ? preg_replace('/[._]refused$/', '', $action) : $action;
        $json = $this->json($log->description);

        return [
            'id'      => (int) $log->id,
            'at'      => $log->created_at?->copy()->timezone(config('app.timezone')),
            'module'  => $this->moduleOf($action),
            'event'   => self::EVENTS[$event] ?? $this->humanise($event),
            'action'  => $action,
            'refused' => $refused || (($json['outcome'] ?? null) === 'refused'),
            'actor'   => $log->actor ? ['name' => (string) $log->actor->name, 'username' => (string) $log->actor->username]
                : ($log->actor_staff_user_id === null ? null : ['name' => 'Deleted account', 'username' => '']),
            'target'  => $this->targetOf($log, $json),
            'details' => $json !== null ? $this->structured($json) : [],
            'text'    => $json === null ? $this->mask((string) $log->description) : null,
        ];
    }

    /** @return array<string, string> module key => label */
    public function moduleLabels(): array
    {
        return array_map(fn ($m) => $m[0], self::MODULES);
    }

    private function moduleOf(string $action): string
    {
        foreach (self::MODULES as [$label, $prefixes]) {
            foreach ($prefixes as $prefix) {
                if (str_starts_with($action, $prefix)) {
                    return $label;
                }
            }
        }

        return 'Other';
    }

    private function targetOf(StaffAuditLog $log, ?array $json): ?array
    {
        if ($log->target) {
            return ['name' => (string) $log->target->name, 'username' => (string) $log->target->username, 'deleted' => false];
        }
        $username = is_string($json['target'] ?? null) ? $json['target'] : null;

        return $username !== null ? ['name' => '', 'username' => $username, 'deleted' => $log->target_staff_user_id === null] : null;
    }

    /** @return list<array{label: string, value: string}> */
    private function structured(array $json): array
    {
        $out = [];
        if (is_string($json['reason'] ?? null)) {
            $out[] = ['label' => 'Reason', 'value' => StaffChangeRefused::messageFor($json['reason']) ?? 'Not allowed'];
        }
        if (in_array($json['by'] ?? null, ['self', 'administrator'], true)) {
            $out[] = ['label' => 'Changed by', 'value' => $json['by'] === 'self' ? 'The account holder' : 'An administrator'];
        }
        foreach (['before' => 'Before', 'after' => 'After'] as $side => $sideLabel) {
            if (! is_array($json[$side] ?? null)) {
                continue;
            }
            $other = $side === 'before' ? ($json['after'] ?? null) : ($json['before'] ?? null);
            foreach (self::FIELDS as $field => $label) {
                if (! array_key_exists($field, $json[$side])) {
                    continue;
                }
                if (is_array($other) && array_key_exists($field, $other)) {
                    if ($side === 'before') {
                        $out[] = ['label' => $label, 'value' => $json[$side][$field] === 'changed' && $other[$field] === 'changed'
                            ? 'Changed (value not recorded)'
                            : $this->value($json[$side][$field]) . ' → ' . $this->value($other[$field])];
                    }
                    continue;
                }
                $out[] = ['label' => $label . ' (' . strtolower($sideLabel) . ')', 'value' => $this->value($json[$side][$field])];
            }
            if (is_array($json[$side]['permissions'] ?? null)) {
                $out[] = ['label' => 'Permissions (' . strtolower($sideLabel) . ')', 'value' => $this->names($json[$side]['permissions'])];
            }
        }
        foreach (['added' => 'Permissions added', 'removed' => 'Permissions removed'] as $key => $label) {
            if (is_array($json[$key] ?? null) && $json[$key] !== []) {
                $out[] = ['label' => $label, 'value' => $this->names($json[$key])];
            }
        }
        if (is_int($json['count'] ?? null)) {
            $out[] = ['label' => 'Permissions now', 'value' => (string) $json['count']];
        }

        return $out;
    }

    private function value(mixed $v): string
    {
        return match (true) {
            $v === true  => 'Yes',
            $v === false => 'No',
            $v === null || $v === '' => 'Not set',
            is_scalar($v) => $this->mask(mb_substr((string) $v, 0, 120)),
            default => 'Not shown',
        };
    }

    private function names(array $names): string
    {
        $names = array_values(array_filter($names, fn ($n) => is_string($n) && preg_match('/^[A-Za-z0-9._-]{1,120}$/', $n)));

        return $names === [] ? 'None' : implode(', ', $names);
    }

    /** Email addresses and token-like strings are never shown in the history. */
    public function mask(string $text): string
    {
        $text = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[email hidden]', $text) ?? '';

        return preg_replace('/\b[A-Za-z0-9+\/_\-]{32,}={0,2}/', '[hidden]', $text) ?? '';
    }

    private function json(?string $description): ?array
    {
        if ($description === null || ! str_starts_with(ltrim($description), '{')) {
            return null;
        }
        $data = json_decode($description, true);

        return is_array($data) ? $data : null;
    }

    private function humanise(string $action): string
    {
        return ucfirst(trim(str_replace(['kitchen_', '_', '.'], ['kitchen ', ' ', ': '], $action)));
    }

    /** For LIKE ... ESCAPE '!' (the same on MariaDB, MySQL and SQLite). */
    private function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        try {
            $d = CarbonImmutable::createFromFormat('Y-m-d', $value, config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }

        return $d && $d->format('Y-m-d') === $value ? $d->startOfDay() : null;
    }
}
