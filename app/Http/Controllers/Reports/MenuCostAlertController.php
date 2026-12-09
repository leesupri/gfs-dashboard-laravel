<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Mail\MenuCostAlertMail;
use App\Models\MenuCostAlert;
use App\Models\MenuCostRecipientGroup;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\MenuCost\MenuCostAlertDispatcher;
use App\Services\MenuCost\MenuCostAlertService;
use App\Services\MenuCost\MenuCostSnapshots;
use App\Services\Reports\ItemEngineeringReport;
use App\Services\Reports\ReportCacheManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Menu Engineering cost alerts: preview and create from the Menu Engineering page, history,
 * detail, sending and the investigation workflow.
 *
 * Permissions (route → key in CheckRoutePermission; checked again here for every action):
 *   reports.menuCostAlerts         view history and detail
 *   reports.menuCostAlerts.create  preview and save alerts (also needs reports.itemEngineering)
 *   reports.menuCostAlerts.send    send, retry failed recipients, resend
 *   reports.menuCostAlerts.manage  acknowledge, review, resolve, dismiss, assign
 *
 * Sending also needs the master e-mail switch (Settings → Menu Cost Alerts), checked on every
 * send, retry and resend. A preview can be saved once only, and one alert is never sent, retried
 * or resent by two requests at the same time (repeated clicks, two staff members).
 */
class MenuCostAlertController extends Controller
{
    public const PERM_VIEW   = 'reports.menuCostAlerts';
    public const PERM_CREATE = 'reports.menuCostAlerts.create';
    public const PERM_SEND   = 'reports.menuCostAlerts.send';
    public const PERM_MANAGE = 'reports.menuCostAlerts.manage';

    public const EMAIL_OFF = 'E-mail delivery is switched off by an administrator (Settings → Menu Cost Alerts). Nothing was sent; the alert can be saved as a draft and sent later.';
    private const BUSY = 'This alert is being sent by another request right now. Reload the page in a moment to see the result.';

    public function __construct(
        private MenuCostAlertService $alerts,
        private MenuCostAlertDispatcher $dispatcher,
    ) {
    }

    /* ─────────────── create (from the Menu Engineering page) ─────────────── */

    /**
     * Calculate the selected items with the page's filters and return the preview. The result is
     * kept under a token, so confirming and sending need no second Quinos query.
     */
    public function preview(Request $request): JsonResponse
    {
        $staff = $this->staff();
        abort_unless($staff->hasAccess(self::PERM_CREATE) && $staff->hasAccess('reports.itemEngineering'), 403);

        $data = $request->validate([
            'ids'   => ['required', 'array', 'min:1', 'max:' . MenuCostAlertService::MAX_ITEMS],
            'ids.*' => ['integer', 'min:1'],
            'query' => ['nullable', 'array'],
        ]);
        $f = ItemEngineeringController::filtersFor((array) ($data['query'] ?? []));
        if ($f['view'] !== 'menu') {
            return response()->json(['message' => 'Cost alerts are created from the Menu engineering view.'], 422);
        }

        $report = app(ItemEngineeringReport::class);
        $result = $report->run($f);
        $calculatedAt = now();
        $wanted = array_flip(array_map('intval', $data['ids']));
        $rows = $result['rows']->filter(fn ($r) => isset($wanted[$r['id']]))->values();
        if ($rows->isEmpty()) {
            return response()->json(['message' => 'None of the selected items are in the current results. Reload the page and select again.'], 422);
        }

        $evals = $this->alerts->evaluateRows($rows, $f['price_level'], $f['basis']);
        $payload = $this->alerts->payload($rows, $evals, $f, $result['period'], $calculatedAt);
        $token = $this->alerts->storePreview($payload, $staff->id);
        $type = count($payload['items']) === 1 ? 'single' : 'batch';
        $groups = MenuCostRecipientGroup::sendable();
        $canSend = $staff->hasAccess(self::PERM_SEND);

        return response()->json([
            'token'    => $token,
            'type'     => $type,
            'missing'  => count($wanted) - $rows->count(),
            'subject'  => MenuCostAlertService::subject($type, $payload['severity'], $payload['items'], 'MCA-…'),
            'canSend'  => $canSend,
            'emailEnabled' => $this->dispatcher->emailEnabled(),
            // Addresses only for staff who may send: the confirmation lists the final unique recipients.
            'groups'   => $groups->map(fn ($g) => ['id' => $g->id, 'name' => $g->name, 'count' => count($g->addresses())]
                + ($canSend ? ['emails' => $g->addresses()] : []))->values(),
            'open'     => $this->openAlertsFor(array_column($payload['items'], 'item_id')),
            'html'     => view('reports.menu-cost-alerts._preview', ['p' => $payload, 'type' => $type] + self::formatters())->render(),
        ]);
    }

    /** Save the previewed alert (draft) and, when asked and allowed, send it. */
    public function store(Request $request): JsonResponse
    {
        $staff = $this->staff();
        abort_unless($staff->hasAccess(self::PERM_CREATE), 403);

        $data = $request->validate([
            'token'    => ['required', 'string', 'size:40'],
            'action'   => ['required', Rule::in(['draft', 'send'])],
            'groups'   => ['array', 'max:20'],
            'groups.*' => ['integer'],
            'notes'    => ['nullable', 'string', 'max:2000'],
            'confirm'  => ['nullable', 'boolean'],
        ]);
        if ($data['action'] === 'send') {
            abort_unless($staff->hasAccess(self::PERM_SEND), 403, 'You may save drafts but not send alerts.');
            if (empty($data['confirm'])) {
                return response()->json(['message' => 'Please confirm sending.'], 422);
            }
            if (!$this->dispatcher->emailEnabled()) {
                return response()->json(['message' => self::EMAIL_OFF], 422);
            }
        }

        // One preview = one alert, even with repeated clicks or two tabs: the token is claimed
        // under a lock and remembered once used.
        $lock = app(ReportCacheManager::class)->store()->lock('gfs:menu-cost:preview:' . $data['token'], 120);
        if (!$lock->get()) {
            return response()->json(['message' => 'This alert is already being saved.'], 409);
        }
        try {
            return $this->storeClaimed($staff, $data);
        } finally {
            $lock->release();
        }
    }

    private function storeClaimed(StaffUser $staff, array $data): JsonResponse
    {
        $usedKey = 'menu-cost-preview-used:' . $data['token'];
        if ($used = Cache::get($usedKey)) {
            return response()->json(['message' => "This preview was already saved as {$used}.", 'reference' => $used], 409);
        }
        $payload = $this->alerts->preview($data['token'], $staff->id);
        if ($payload === null) {
            return response()->json(['message' => 'The preview has expired. Open it again to recalculate.'], 422);
        }

        // Recipient authorisation: only configured, active groups with addresses; never raw addresses.
        $groups = $this->authorisedGroups((array) ($data['groups'] ?? []));
        if ($groups === null) {
            return response()->json(['message' => 'One or more recipient groups are not available.'], 422);
        }
        if ($data['action'] === 'send' && $groups->isEmpty()) {
            return response()->json(['message' => 'Choose at least one recipient group.'], 422);
        }

        $type = count($payload['items']) === 1 ? 'single' : 'batch';
        $alert = $this->alerts->create($payload, $type, 'manual', $staff, MenuCostAlertService::recipientSnapshot($groups), $data['notes'] ?? null);
        Cache::put($usedKey, $alert->reference, MenuCostAlertService::PREVIEW_TTL);
        $this->alerts->forgetPreview($data['token']);
        $this->audit('create', $alert, "Created {$type} alert with {$alert->item_count} item(s), severity {$alert->severity}");

        if ($data['action'] === 'send') {
            $alertLock = $this->dispatcher->lockAlert($alert);
            try {
                $this->dispatcher->send($alert);
            } finally {
                $alertLock?->release();
            }
            $alert->refresh();
            $this->audit('send', $alert, 'Sent to ' . $this->recipientText($alert) . ' → ' . $alert->delivery_status);
        }

        return response()->json([
            'reference' => $alert->reference,
            'status'    => $alert->delivery_status,
            'url'       => route('reports.menuCostAlerts.show', $alert),
            'message'   => $data['action'] === 'send'
                ? "Alert {$alert->reference}: " . strtolower(MenuCostAlert::DELIVERY[$alert->delivery_status] ?? $alert->delivery_status) . '.'
                : "Draft {$alert->reference} saved.",
        ]);
    }

    /* ─────────────── history and detail ─────────────── */

    public function index(Request $request)
    {
        $f = [
            'q'        => trim((string) $request->query('q', '')),
            'workflow' => array_key_exists((string) $request->query('workflow'), MenuCostAlert::WORKFLOW + ['unresolved' => 1]) ? (string) $request->query('workflow') : '',
            'delivery' => array_key_exists((string) $request->query('delivery'), MenuCostAlert::DELIVERY) ? (string) $request->query('delivery') : '',
            'severity' => array_key_exists((string) $request->query('severity'), MenuCostAlert::SEVERITIES) ? (string) $request->query('severity') : '',
            'type'     => array_key_exists((string) $request->query('type'), MenuCostAlert::TYPES) ? (string) $request->query('type') : '',
        ];

        $alerts = MenuCostAlert::query()
            ->with(['sender:id,name', 'assignee:id,name'])
            ->when($f['q'] !== '', function ($q) use ($f) {
                $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $f['q']) . '%';
                $q->where(fn ($w) => $w->where('reference', 'like', $like)
                    ->orWhereHas('items', fn ($i) => $i->where('item_name', 'like', $like)->orWhere('item_code', 'like', $like)));
            })
            ->when($f['workflow'] === 'unresolved', fn ($q) => $q->whereIn('workflow_status', MenuCostAlert::UNRESOLVED))
            ->when($f['workflow'] !== '' && $f['workflow'] !== 'unresolved', fn ($q) => $q->where('workflow_status', $f['workflow']))
            ->when($f['delivery'] !== '', fn ($q) => $q->where('delivery_status', $f['delivery']))
            ->when($f['severity'] !== '', fn ($q) => $q->where('severity', $f['severity']))
            ->when($f['type'] !== '', fn ($q) => $q->where('type', $f['type']))
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        $counts = MenuCostAlert::selectRaw('workflow_status, COUNT(*) AS n')->groupBy('workflow_status')->pluck('n', 'workflow_status')->all();

        return view('reports.menu-cost-alerts.index', [
            'title'  => 'Menu Cost Alerts',
            'alerts' => $alerts,
            'f'      => $f,
            'counts' => $counts,
        ] + self::formatters());
    }

    public function show(MenuCostAlert $alert)
    {
        $staff = $this->staff();
        $alert->load(['items' => fn ($q) => $q->orderBy('id'), 'deliveries' => fn ($q) => $q->orderBy('id'), 'sender:id,name', 'assignee:id,name', 'acknowledger:id,name', 'resolver:id,name']);

        $timeline = StaffAuditLog::query()
            ->where('action', 'like', 'menu_cost_alert.%')
            ->where('description', 'like', $alert->reference . ':%')
            ->orderByDesc('id')->limit(50)->get();
        $actors = StaffUser::whereIn('id', $timeline->pluck('actor_staff_user_id')->filter()->unique())->pluck('name', 'id');

        $history = [];
        if ($alert->items->count() === 1) {
            $history = app(MenuCostSnapshots::class)->history($alert->items->first()->item_id, 12);
        }

        return view('reports.menu-cost-alerts.show', [
            'title'     => 'Cost Alert ' . $alert->reference,
            'alert'     => $alert,
            'timeline'  => $timeline,
            'actors'    => $actors,
            'history'   => $history,
            'canSend'   => $staff->hasAccess(self::PERM_SEND),
            'emailEnabled' => $this->dispatcher->emailEnabled(),
            'canManage' => $staff->hasAccess(self::PERM_MANAGE),
            'groups'    => MenuCostRecipientGroup::sendable(),
            'assignees' => StaffUser::where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ] + self::formatters());
    }

    /** The e-mail as recipients see it, rendered from the stored snapshot. */
    public function email(MenuCostAlert $alert)
    {
        return response((new MenuCostAlertMail($alert))->render())->header('Content-Type', 'text/html; charset=UTF-8');
    }

    /* ─────────────── delivery ─────────────── */

    /** Send a draft (optionally choosing its recipient groups first). */
    public function send(Request $request, MenuCostAlert $alert)
    {
        abort_unless($this->staff()->hasAccess(self::PERM_SEND), 403);
        $data = $request->validate(['groups' => ['array', 'max:20'], 'groups.*' => ['integer'], 'confirm' => ['accepted']]);
        if (!$this->dispatcher->emailEnabled()) {
            return back()->with('error', self::EMAIL_OFF);
        }
        $lock = $this->dispatcher->lockAlert($alert);
        if (!$lock) {
            return back()->with('error', self::BUSY);
        }
        try {
            return $this->sendDraft($alert->refresh(), $data);
        } finally {
            $lock->release();
        }
    }

    private function sendDraft(MenuCostAlert $alert, array $data)
    {
        if ($alert->delivery_status !== 'draft') {
            return back()->with('error', 'This alert was already sent. Use "Retry failed" or "Resend".');
        }
        if (!empty($data['groups'])) {
            $groups = $this->authorisedGroups($data['groups']);
            if ($groups === null) {
                return back()->with('error', 'One or more recipient groups are not available.');
            }
            $alert->forceFill(['recipients' => MenuCostAlertService::recipientSnapshot($groups)])->save();
        }
        if (empty($alert->recipients)) {
            return back()->with('error', 'Choose at least one recipient group.');
        }

        $this->dispatcher->send($alert);
        $alert->refresh();
        $this->audit('send', $alert, 'Sent to ' . $this->recipientText($alert) . ' → ' . $alert->delivery_status);

        return back()->with($alert->delivery_status === 'sent' ? 'success' : 'error', $this->deliveryMessage($alert));
    }

    /** Retry failed recipients only; recipients the mail server already accepted are not sent again. */
    public function retry(MenuCostAlert $alert)
    {
        abort_unless($this->staff()->hasAccess(self::PERM_SEND), 403);
        if (!$this->dispatcher->emailEnabled()) {
            return back()->with('error', self::EMAIL_OFF);
        }
        if (!$lock = $this->dispatcher->lockAlert($alert)) {
            return back()->with('error', self::BUSY);
        }
        try {
            $n = $this->dispatcher->retryFailed($alert);
        } finally {
            $lock->release();
        }
        $alert->refresh();
        $this->audit('retry', $alert, "Retried {$n} failed recipient(s) → {$alert->delivery_status}");

        return back()->with($n === 0 ? 'error' : ($alert->delivery_status === 'sent' ? 'success' : 'error'),
            $n === 0 ? 'No failed recipient can be retried (deliveries with an unknown outcome are only sent again with Resend).' : $this->deliveryMessage($alert));
    }

    /** Send again to every recipient. Needs an explicit confirmation; audited. */
    public function resend(Request $request, MenuCostAlert $alert)
    {
        abort_unless($this->staff()->hasAccess(self::PERM_SEND), 403);
        $request->validate(['confirm' => ['accepted']]);
        if ($alert->delivery_status === 'draft') {
            return back()->with('error', 'This alert has not been sent yet.');
        }
        if (!$this->dispatcher->emailEnabled()) {
            return back()->with('error', self::EMAIL_OFF);
        }
        if (!$lock = $this->dispatcher->lockAlert($alert)) {
            return back()->with('error', self::BUSY);
        }
        try {
            $n = $this->dispatcher->resend($alert);
        } finally {
            $lock->release();
        }
        $alert->refresh();
        $this->audit('resend', $alert, "Resent to {$n} recipient(s) after confirmation → {$alert->delivery_status}");

        return back()->with($alert->delivery_status === 'sent' ? 'success' : 'error', $this->deliveryMessage($alert));
    }

    /* ─────────────── investigation workflow ─────────────── */

    public function status(Request $request, MenuCostAlert $alert)
    {
        $staff = $this->staff();
        abort_unless($staff->hasAccess(self::PERM_MANAGE), 403);
        $data = $request->validate([
            'status' => ['required', Rule::in(['acknowledged', 'under_review', 'resolved', 'dismissed', 'open'])],
            'notes'  => ['nullable', 'string', 'max:2000', 'required_if:status,resolved', 'required_if:status,dismissed'],
        ]);

        $from = $alert->workflow_status;
        $allowed = [
            'acknowledged' => ['open'],
            'under_review' => ['open', 'acknowledged'],
            'resolved'     => ['open', 'acknowledged', 'under_review'],
            'dismissed'    => ['open', 'acknowledged', 'under_review'],
            'open'         => ['resolved', 'dismissed'],
        ][$data['status']];
        if (!in_array($from, $allowed, true)) {
            return back()->with('error', 'That change is not possible from "' . MenuCostAlert::WORKFLOW[$from] . '".');
        }

        $changes = ['workflow_status' => $data['status']];
        if ($data['status'] === 'acknowledged' || ($data['status'] === 'under_review' && !$alert->acknowledged_at)) {
            $changes += ['acknowledged_by' => $staff->id, 'acknowledged_at' => now()];
        }
        if (in_array($data['status'], ['resolved', 'dismissed'], true)) {
            $changes += ['resolved_by' => $staff->id, 'resolved_at' => now(), 'resolution_notes' => trim($data['notes'])];
        }
        if ($data['status'] === 'open') {
            $changes += ['resolved_by' => null, 'resolved_at' => null];
        }
        $alert->forceFill($changes)->save();

        $action = ['acknowledged' => 'acknowledge', 'under_review' => 'review', 'resolved' => 'resolve', 'dismissed' => 'dismiss', 'open' => 'reopen'][$data['status']];
        $this->audit($action, $alert, MenuCostAlert::WORKFLOW[$from] . ' → ' . MenuCostAlert::WORKFLOW[$data['status']]
            . (!empty($data['notes']) ? ' (' . mb_substr(trim($data['notes']), 0, 200) . ')' : ''));

        return back()->with('success', "{$alert->reference}: " . MenuCostAlert::WORKFLOW[$data['status']] . '.');
    }

    public function assign(Request $request, MenuCostAlert $alert)
    {
        abort_unless($this->staff()->hasAccess(self::PERM_MANAGE), 403);
        $data = $request->validate(['staff_id' => ['nullable', 'integer', Rule::exists('staff_users', 'id')->where('is_active', true)]]);
        $assignee = !empty($data['staff_id']) ? StaffUser::find($data['staff_id']) : null;
        $alert->forceFill(['assigned_staff_id' => $assignee?->id])->save();
        $this->audit('assign', $alert, $assignee ? "Assigned to {$assignee->name}" : 'Unassigned');

        return back()->with('success', "{$alert->reference}: " . ($assignee ? "assigned to {$assignee->name}." : 'unassigned.'));
    }

    /* ─────────────── helpers ─────────────── */

    public static function formatters(): array
    {
        return [
            'num' => fn ($v, $d = 0) => $v === null ? '—' : number_format((float) $v, $d, ',', '.'),
            'pct' => fn ($v, $d = 1) => $v === null ? '—' : number_format((float) $v, $d, ',', '.') . '%',
        ];
    }

    private function staff(): StaffUser
    {
        $staff = app()->has('currentStaffUser') ? app('currentStaffUser') : null;
        abort_unless($staff instanceof StaffUser, 403);

        return $staff;
    }

    /** Active groups with addresses matching the ids, or null when any id is not allowed. */
    private function authorisedGroups(array $ids)
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return collect();
        }
        $groups = MenuCostRecipientGroup::sendable()->whereIn('id', $ids)->values();

        return $groups->count() === count($ids) ? $groups : null;
    }

    private function openAlertsFor(array $itemIds): array
    {
        return MenuCostAlert::query()
            ->whereIn('workflow_status', MenuCostAlert::UNRESOLVED)
            ->whereHas('items', fn ($q) => $q->whereIn('item_id', $itemIds))
            ->orderByDesc('id')->limit(5)->pluck('reference')->all();
    }

    private function recipientText(MenuCostAlert $alert): string
    {
        $names = array_column((array) $alert->recipients, 'name');

        return $names ? implode(', ', $names) : 'no recipients';
    }

    private function deliveryMessage(MenuCostAlert $alert): string
    {
        $c = $alert->deliveries()->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');

        return "{$alert->reference}: " . (int) ($c['accepted'] ?? 0) . ' accepted by the mail server, '
            . (int) ($c['failed'] ?? 0) . ' failed' . (($c['queued'] ?? 0) ? ', ' . $c['queued'] . ' queued' : '') . '.';
    }

    private function audit(string $action, MenuCostAlert $alert, string $what): void
    {
        StaffAuditLog::create([
            'actor_staff_user_id' => $this->staff()->id,
            'action'              => 'menu_cost_alert.' . $action,
            'description'         => "{$alert->reference}: {$what}",
        ]);
    }
}
