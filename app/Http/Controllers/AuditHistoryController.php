<?php

namespace App\Http\Controllers;

use App\Models\StaffUser;
use App\Services\Staff\AuditHistory;
use Illuminate\Http\Request;

/**
 * Phase 6E.3A (D-RM05-3): Settings, Audit History. Read-only; opened with the Security Settings permission
 * (route.permission maps settings.auditHistory to settings.security). See App\Services\Staff\AuditHistory.
 */
class AuditHistoryController extends Controller
{
    public function index(Request $request, AuditHistory $history)
    {
        $filters = $history->filters($request);
        $rows = $history->search($filters);

        return view('settings.audit-history', [
            'title'    => 'Audit History',
            'filters'  => $filters,
            'rows'     => $rows,
            'entries'  => collect($rows->items())->map(fn ($log) => $history->present($log)),
            'staff'    => StaffUser::query()->orderBy('name')->get(['id', 'name', 'username', 'is_active']),
            'modules'  => $history->moduleLabels(),
            'events'   => AuditHistory::EVENTS,
            'filtered' => collect($request->query())->except('page')->filter(fn ($v) => $v !== null && $v !== '')->isNotEmpty(),
        ]);
    }
}
