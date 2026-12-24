<?php

namespace Tests\Feature\Kitchen;

use App\Http\Controllers\Kitchen\ReportExportController;
use App\Models\StaffUser;
use App\Services\Kitchen\Analytics\AnalyticsAccess;
use App\Services\Kitchen\Exports\KitchenWorkbook;
use App\Services\Kitchen\Exports\ReportWorkbook;
use App\Services\Kitchen\Exports\WorkbookTooLarge;
use App\Services\Kitchen\Reports\KitchenReports;
use App\Services\Kitchen\Reports\ReportRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Support\KitchenAnalyticsFixture;
use Tests\Support\KitchenReportsFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 6C.4: Kitchen Reports Excel exports (phase6c4-implementation.md, Parts C-H). Every workbook is downloaded through
 * the route, reopened with PhpSpreadsheet and compared with the report service's own view model for the same
 * selection: values, cell types, number formats, totals and the filter. Permissions and station scope on every
 * request, refusals audited, formula injection, long Indonesian text, empty selections, the memory budget, and no
 * Quinos query.
 */
class KitchenReportExportTest extends TestCase
{
    use KitchenAnalyticsFixture, KitchenReportsFixture, KitchenStaff;

    private const D = self::REPORTS_DAY;

    private const SUPERVISOR = ['kitchen.analytics.view', 'kitchen.analytics.performance', 'kitchen.analytics.diagnostics', 'kitchen.analytics.allStations',
        'kitchen.analytics.details', 'kitchen.exceptions.view', 'kitchen.recovery.view', 'kitchen.health.view', 'kitchen.investigation.view', 'kitchen.analytics.export'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAnalytics();
        $this->travelTo(Carbon::parse(self::D . ' 21:00:00', 'Asia/Jakarta'));
    }

    private function supervisor(array $without = []): StaffUser
    {
        return $this->kitchenStaff(array_values(array_diff(self::SUPERVISOR, $without)), 'Rina Supervisor');
    }

    private function hotViewer(array $permissions): StaffUser
    {
        $u = $this->kitchenStaff($permissions, 'Hot Analyst');
        DB::table('kitchen_station_staff')->insert(['station_id' => $this->stations['HOT'], 'staff_user_id' => $u->id, 'active' => true, 'assigned_by' => 1,
            'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);

        return $u;
    }

    /** Download an export through the route and reopen it. */
    private function download(StaffUser $u, string $url): Spreadsheet
    {
        $res = $this->actingAsStaff($u)->get($url);
        $res->assertOk();
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('.xlsx', (string) $res->headers->get('Content-Disposition'));
        $base = $res->baseResponse;
        $this->assertInstanceOf(BinaryFileResponse::class, $base);
        $path = $base->getFile()->getPathname();
        $this->assertGreaterThan(1000, filesize($path));
        $book = IOFactory::createReader('Xlsx')->load($path);
        @unlink($path);   // deleted after sending in a real request

        return $book;
    }

    private function vm(StaffUser $u, string $report, array $in = ['preset' => 'today']): array
    {
        $access = new AnalyticsAccess($u);
        $req = ReportRequest::fromInput($in, $u->hasAccess(KitchenReports::PERM_DETAILS), $u->hasAccess('kitchen.exceptions.view'), self::D);

        return app(KitchenReports::class)->build($report, $req->forExport(), $access, $u, $access->scope($req->query->stations));
    }

    /** The first row of a sheet's main table (its header row: the one under the frozen pane). */
    private function headerRow(Worksheet $s): int
    {
        $pane = $s->getFreezePane();
        $this->assertNotNull($pane, $s->getTitle() . ' has a frozen header');

        return (int) preg_replace('/\D/', '', $pane) - 1;
    }

    /** @return list<list<array{v: mixed, t: string, f: string}>> the main table's data rows: value, data type and number format of each cell */
    private function mainRows(Worksheet $s, int $columns): array
    {
        $h = $this->headerRow($s);
        $rows = [];
        for ($r = $h + 1; $r <= $s->getHighestDataRow(); $r++) {
            $first = $s->getCell([1, $r]);
            if ($first->getValue() === null && $s->getCell([2, $r])->getValue() === null) {
                break;
            }
            $row = [];
            for ($c = 1; $c <= $columns; $c++) {
                // A snapshot: PhpSpreadsheet reuses its Cell objects, so a kept reference can later point at another cell.
                $cell = $s->getCell([$c, $r]);
                $row[] = ['v' => $cell->getValue(), 't' => $cell->getDataType(), 'f' => $cell->getStyle()->getNumberFormat()->getFormatCode()];
            }
            $rows[] = $row;
        }

        return $rows;
    }

    private function audits(string $action): array
    {
        return DB::table('staff_audit_logs')->where('action', $action)->orderBy('id')->pluck('description')->all();
    }

    /** Every cell value of a workbook, as text. */
    private function allText(Spreadsheet $book): string
    {
        $out = [];
        foreach ($book->getAllSheets() as $s) {
            foreach ($s->toArray(null, false, false, false) as $row) {
                foreach ($row as $v) {
                    if ($v !== null) {
                        $out[] = (string) $v;
                    }
                }
            }
        }

        return implode("\n", $out);
    }

    // ── Every report: the service's values, typed ───────────────────────────────────────────

    public function test_every_report_exports_every_row_with_the_service_values_and_types(): void
    {
        $this->kitchen();
        $u = $this->supervisor();
        foreach (array_keys(KitchenReports::REPORTS) as $report) {
            $this->travel(7)->seconds();   // the export limit is 10 a minute per staff member
            $vm = $this->vm($u, $report);
            $book = $this->download($u, route('kitchen.reports.export', [$report, 'preset' => 'today']));
            $names = $book->getSheetNames();
            $this->assertSame('Summary', $names[0], $report);
            $this->assertContains('Data Quality', $names, $report);
            $this->assertContains('Definitions', $names, $report);
            $summary = $book->getSheetByName('Summary');
            $this->assertSame($vm['title'] . ' · Summary', $summary->getCell('A1')->getValue());
            $this->assertStringContainsString('Gundaling Farmstead', (string) $summary->getCell('A2')->getValue());
            $text = $this->allText($book);
            $this->assertStringContainsString('Asia/Jakarta', $text);
            $this->assertStringContainsString('Rina Supervisor', $text, 'generated by');

            foreach ($vm['tables'] as $t) {
                [$columns, $data] = ReportWorkbook::table($t);
                if (! empty($t['main'])) {
                    $sheet = $book->getSheetByName('Details');
                } elseif ($data === []) {
                    $this->assertNull($book->getSheetByName(mb_substr($t['title'], 0, 31)), "{$report}: no empty sheet for {$t['title']}");
                    continue;
                } else {
                    $sheet = $book->getSheetByName(mb_substr($t['title'], 0, 31));
                }
                $this->assertNotNull($sheet, "{$report}: sheet for {$t['title']}");
                $h = $this->headerRow($sheet);
                foreach ($columns as $i => $c) {
                    $this->assertSame($c['label'], $sheet->getCell([$i + 1, $h])->getValue(), "{$report} header");
                }
                $this->assertNotSame('', (string) $sheet->getAutoFilter()->getRange(), "{$report}: filter on {$t['title']}");
                $rows = $data === [] ? [] : $this->mainRows($sheet, count($columns));
                $this->assertCount(count($data), $rows, "{$report}: every row of {$t['title']}");
                if (! empty($t['main']) && isset($t['total'])) {
                    $this->assertSame($t['total'], count($data), "{$report}: all rows, not one page");
                }
                foreach ($data as $r => $values) {
                    foreach ($columns as $i => $c) {
                        $cell = $rows[$r][$i];
                        $v = $values[$i];
                        $where = "{$report} / {$t['title']} row {$r} {$c['label']}";
                        if ($v === null) {
                            in_array($c['type'], ['int', 'qty', 'pct', 'dur'], true)
                                ? $this->assertSame(KitchenWorkbook::NA, $cell['v'], $where)
                                : $this->assertNull($cell['v'], $where);
                            continue;
                        }
                        match ($c['type']) {
                            'int', 'qty', 'pct' => [$this->assertSame(DataType::TYPE_NUMERIC, $cell['t'], $where), $this->assertEqualsWithDelta((float) $v, (float) $cell['v'], 1e-9, $where)],
                            'dur' => [$this->assertSame(DataType::TYPE_NUMERIC, $cell['t'], $where), $this->assertEqualsWithDelta((float) $v / 86400, (float) $cell['v'], 1e-9, $where),
                                $this->assertStringStartsWith('[h]', $cell['f'], $where)],
                            'id', 'text' => [$this->assertSame(DataType::TYPE_STRING, $cell['t'], $where), $this->assertSame((string) $v, ltrim((string) $cell['v']), $where)],
                            'datetime' => [$this->assertSame(DataType::TYPE_NUMERIC, $cell['t'], $where),
                                $this->assertSame(substr((string) $v, 0, 16), \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($cell['v'])->format('Y-m-d H:i'), $where)],
                            'date' => [$this->assertSame(DataType::TYPE_NUMERIC, $cell['t'], $where),
                                $this->assertSame((string) $v, \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($cell['v'])->format('Y-m-d'), $where)],
                            default => null,
                        };
                        if ($c['type'] === 'pct') {
                            $this->assertSame('0.0%', $cell['f'], $where);
                        }
                    }
                }
            }
            // Management summary: every card, its value typed (N/A when unavailable, never 0).
            $cards = [];
            foreach ($summary->toArray(null, false, false, false) as $row) {
                if (isset($row[3]) && is_string($row[3]) && preg_match('/^[A-Z]+\d*[a-z]?$/', $row[3])) {
                    $cards[$row[3]] = $row[1];
                }
            }
            foreach ($vm['cards'] as $card) {
                $this->assertArrayHasKey((string) $card['id'], $cards, "{$report}: card {$card['id']}");
                $card['value'] === null
                    ? $this->assertSame(KitchenWorkbook::NA, $cards[$card['id']], "{$report}: {$card['id']} unavailable")
                    : $this->assertEqualsWithDelta((float) (is_array($card['value']) ? $card['value']['value'] : $card['value']) / ($card['format'] === 'dur' ? 86400 : 1),
                        (float) $cards[$card['id']], 1e-9, "{$report}: {$card['id']}");
            }
            $book->disconnectWorksheets();
        }
        $done = $this->audits(ReportExportController::AUDIT_DONE);
        $this->assertCount(12, $done, 'every export is audited');
        $this->assertStringContainsString('report order-journey', $done[0]);
        $this->assertStringContainsString(self::D, $done[0]);
    }

    public function test_the_export_holds_every_matching_row_not_one_page_and_queries_do_not_grow_with_rows(): void
    {
        $this->kitchen();
        $u = $this->supervisor();
        $count = function (int $extra) use ($u) {
            for ($i = 0; $i < $extra; $i++) {
                $s = $this->send(7000 + $i + DB::table('kitchen_source_orders')->count(), self::D . ' 19:' . str_pad((string) ($i % 60), 2, '0', STR_PAD_LEFT) . ':00', ['table' => 'T' . $i]);
                $l = $this->line($s, 'Nasi Goreng ' . $i, 1, ['item' => 11]);
                $this->work($l, 'HOT', ['ack' => self::D . ' 19:59:00']);
            }
            $queries = 0;
            DB::connection((string) config('kitchen.app_connection'))->listen(function () use (&$queries) {
                $queries++;
            });
            $book = $this->download($u, route('kitchen.reports.export', ['order-journey', 'preset' => 'today', 'per_page' => 25, 'page' => 2]));
            $rows = count($this->mainRows($book->getSheetByName('Details'), 3));

            return [$rows, $queries];
        };
        [$rows1, $q1] = $count(0);
        $this->assertSame(8, $rows1);
        [$rows2, $q2] = $count(60);
        $this->assertSame(68, $rows2, 'page 2 of 25 asked: every row exported');
        $this->assertLessThanOrEqual($q1 + 2, $q2, 'bounded loading: no query per row');
    }

    public function test_no_quinos_query_and_no_write_but_the_audit(): void
    {
        $this->kitchen();
        $u = $this->supervisor();
        $quinos = 0;
        // Connection::listen() hears every connection's queries: keep the reports (Quinos) connection's own.
        DB::listen(function ($q) use (&$quinos) {
            if ($q->connectionName === 'reports_mysql') {
                $quinos++;
            }
        });
        $writes = [];
        DB::connection((string) config('kitchen.app_connection'))->listen(function ($q) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace|alter|create|drop)/i', $q->sql)) {
                $writes[] = $q->sql;
            }
        });
        $this->download($u, route('kitchen.reports.export', ['collection-serving', 'preset' => 'today']));
        $this->download($u, route('kitchen.reports.journey.export', 5003));
        $this->assertSame(0, $quinos);
        // Besides the export audit, only the portal's page log (user_page_logs, written for every page by its middleware).
        $writes = array_values(array_filter($writes, fn ($sql) => ! str_contains($sql, '"user_page_logs"') && ! str_contains($sql, '`user_page_logs`')));
        $this->assertCount(2, $writes);
        foreach ($writes as $sql) {
            $this->assertStringContainsString('staff_audit_logs', $sql);
        }
    }

    // ── Permissions, scope and audit ────────────────────────────────────────────────────────

    public function test_the_export_permission_is_needed_and_grants_nothing_on_its_own(): void
    {
        $this->kitchen();
        $noExport = $this->supervisor(['kitchen.analytics.export']);
        $this->actingAsStaff($noExport)->get(route('kitchen.reports.export', ['order-journey', 'preset' => 'today']))->assertForbidden();
        $this->assertStringNotContainsString(route('kitchen.reports.export', 'order-journey'), $this->actingAsStaff($noExport)
            ->get(route('kitchen.reports.show', ['order-journey', 'preset' => 'today']))->assertOk()->getContent(), 'no button without the permission');

        $exportOnly = $this->kitchenStaff(['kitchen.analytics.export'], 'Export Only');
        $this->actingAsStaff($exportOnly)->get(route('kitchen.reports.export', ['order-journey', 'preset' => 'today']))->assertForbidden();
        $this->actingAsStaff($exportOnly)->get(route('kitchen.reports.show', ['order-journey', 'preset' => 'today']))->assertForbidden();
        $this->actingAsStaff($exportOnly)->get(route('kitchen.reports.journey.export', 5003))->assertForbidden();

        // The report's own permissions: timing figures, restricted details, whole-kitchen exceptions, recovery.
        $noPerf = $this->supervisor(['kitchen.analytics.performance']);
        $this->actingAsStaff($noPerf)->get(route('kitchen.reports.export', ['preparation-time', 'preset' => 'today']))->assertForbidden();
        $noDetails = $this->supervisor(['kitchen.analytics.details']);
        $this->actingAsStaff($noDetails)->get(route('kitchen.reports.journey.export', 5003))->assertForbidden();
        $noExceptions = $this->supervisor(['kitchen.exceptions.view']);
        $this->actingAsStaff($noExceptions)->get(route('kitchen.reports.export', ['exceptions', 'preset' => 'today']))->assertForbidden();
        $this->actingAsStaff($this->supervisor())->get(route('kitchen.reports.export', ['no-such-report', 'preset' => 'today']))->assertNotFound();

        $refused = $this->audits(ReportExportController::AUDIT_REFUSED);
        $this->assertCount(7, $refused, 'every refused export is audited (the report page itself is not an export)');
        $this->assertStringContainsString('missing permission kitchen.analytics.export', $refused[0]);
        $this->assertStringContainsString('missing permission kitchen.analytics.view', $refused[1]);
        $this->assertStringContainsString('unknown report', end($refused));
        $this->assertSame([], $this->audits(ReportExportController::AUDIT_DONE));
    }

    public function test_a_station_restricted_viewer_exports_only_their_stations_and_cannot_widen_the_scope_by_url(): void
    {
        $this->kitchen();
        $hot = $this->hotViewer(['kitchen.analytics.view', 'kitchen.analytics.performance', 'kitchen.analytics.details', 'kitchen.analytics.export', 'kitchen.investigation.view']);
        $bar = $this->stations['BAR'];
        $this->actingAsStaff($hot)->get(route('kitchen.reports.export', ['station-activity', 'preset' => 'today', 'stations' => [$bar]]))->assertForbidden();
        $this->actingAsStaff($hot)->get(route('kitchen.reports.journey.export', [5003, 'stations' => [$bar]]))->assertForbidden();
        $this->assertStringContainsString('station outside the viewer\'s scope', $this->audits(ReportExportController::AUDIT_REFUSED)[0]);

        $vm = $this->vm($hot, 'station-activity');
        $book = $this->download($hot, route('kitchen.reports.export', ['station-activity', 'preset' => 'today']));
        $this->assertStringContainsString('Your stations: Hot', $this->allText($book));
        [, $data] = ReportWorkbook::table(collect($vm['tables'])->firstWhere('main', true));
        $rows = $this->mainRows($book->getSheetByName('Details'), 2);
        $this->assertCount(count($data), $rows);
        $this->assertSame(['Hot'], array_values(array_unique(array_map(fn ($r) => $r[0]['v'], $rows))), 'HOT rows only');

        // The bill workbook: HOT only; the whole-bill investigation sheets are not built at all (no hidden sheet).
        $bill = $this->download($hot, route('kitchen.reports.journey.export', 5003));
        $names = $bill->getSheetNames();
        $this->assertNotContains('Event Timeline', $names);
        $this->assertNotContains('Bill and Table History', $names);
        foreach ($bill->getAllSheets() as $s) {
            $this->assertSame(Worksheet::SHEETSTATE_VISIBLE, $s->getSheetState());
        }
        $routing = $bill->getSheetByName('Station Routing');
        $stations = array_values(array_unique(array_map(fn ($r) => $r[3]['v'], $this->mainRows($routing, 4))));
        $this->assertSame(['Hot'], $stations, 'the Platter\'s BAR work is outside the scope');
        $this->assertStringNotContainsString('Es Jeruk', $this->allText($bill), 'bill-level sales lines are whole-kitchen only');
    }

    public function test_exports_are_limited_to_ten_a_minute_per_staff_member(): void
    {
        $this->kitchen();
        $u = $this->supervisor();
        $files = [];
        for ($i = 0; $i < 10; $i++) {
            $files[] = $this->actingAsStaff($u)->get(route('kitchen.reports.export', ['cancellations', 'preset' => 'today']))->assertOk()->baseResponse->getFile()->getPathname();
        }
        $this->actingAsStaff($u)->get(route('kitchen.reports.export', ['cancellations', 'preset' => 'today']))->assertStatus(429);
        $files[] = $this->actingAsStaff($this->supervisor())->get(route('kitchen.reports.export', ['cancellations', 'preset' => 'today']))->assertOk()->baseResponse->getFile()->getPathname();
        foreach ($files as $f) {
            @unlink($f);   // a test response is never sent, so its file is not deleted after sending
        }
    }

    public function test_the_export_buttons_appear_only_where_the_export_is_allowed(): void
    {
        $this->kitchen();
        $u = $this->supervisor();
        $this->assertStringContainsString(e(route('kitchen.reports.export', ['station-activity', 'preset' => 'today'])),
            $this->actingAsStaff($u)->get(route('kitchen.reports.show', ['station-activity', 'preset' => 'today']))->assertOk()->getContent());
        $this->assertStringContainsString(route('kitchen.reports.journey.export', 5003), $this->actingAsStaff($u)->get(route('kitchen.reports.journey', 5003))->assertOk()->getContent());
        $this->assertStringContainsString(route('kitchen.reports.journey.export', 5003), $this->actingAsStaff($u)->get(route('kitchen.investigation.show', 5003))->assertOk()->getContent());
        $plain = $this->supervisor(['kitchen.analytics.export']);
        $this->assertStringNotContainsString('data-export', $this->actingAsStaff($plain)->get(route('kitchen.reports.journey', 5003))->assertOk()->getContent());
        $this->assertStringNotContainsString('data-export', $this->actingAsStaff($plain)->get(route('kitchen.investigation.show', 5003))->assertOk()->getContent());
        $this->assertStringNotContainsString('data-export', $this->actingAsStaff($u)->get(route('kitchen.reports.show', ['station-activity', 'preset' => 'custom', 'from' => '2026-11-01', 'to' => '2026-12-20']))
            ->assertOk()->getContent(), 'no export of an invalid selection');
    }

    public function test_partial_quantities_keep_their_decimals(): void
    {
        $this->kitchen();
        $s = $this->send(6101, self::D . ' 19:30:00', ['table' => 'T21']);
        $l = $this->line($s, 'Gelato Cup', 2.5, ['item' => 777]);
        $this->work($l, 'PASTRY');
        $u = $this->supervisor();
        $book = $this->download($u, route('kitchen.reports.export', ['item-preparation', 'preset' => 'today']));
        $rows = $this->mainRows($book->getSheetByName('Details'), 5);
        $gelato = array_values(array_filter($rows, fn ($r) => str_contains((string) $r[0]['v'], 'Gelato Cup')));
        $this->assertCount(1, $gelato);
        $this->assertSame(DataType::TYPE_NUMERIC, $gelato[0][2]['t']);
        $this->assertEqualsWithDelta(2.5, (float) $gelato[0][2]['v'], 1e-9);
        $this->assertSame('#,##0.0', $gelato[0][2]['f'], 'a portion quantity keeps its decimal');
    }

    // ── Per-bill investigation workbook ─────────────────────────────────────────────────────

    public function test_the_bill_workbook_has_every_sheet_with_evidence_classes_and_never_reports_paper_printed(): void
    {
        $this->kitchen();
        $u = $this->supervisor();
        $book = $this->download($u, route('kitchen.reports.journey.export', 5003));
        $this->assertSame(['Investigation Summary', 'Bill and Table History', 'Sales Items and Modifiers', 'Kitchen Records', 'Station Routing', 'Event Timeline',
            'Exceptions and Findings', 'Recovery and Reprint History'], $book->getSheetNames());
        $text = $this->allText($book);
        foreach (['Recorded fact', 'Inferred finding', 'Uncertain finding', 'Outside monitoring coverage', 'Unavailable evidence', 'Not observable'] as $class) {
            $this->assertStringContainsString($class, $text);
        }
        $this->assertDoesNotMatchRegularExpression('/paper (was )?printed: (yes|printed)/i', $text);
        $kitchen = $book->getSheetByName('Kitchen Records');
        $h = $this->headerRow($kitchen);
        $paperCol = null;
        foreach ($kitchen->toArray(null, false, false, false)[$h - 1] as $i => $label) {
            if ($label === 'Paper printed') {
                $paperCol = $i;
            }
        }
        $this->assertNotNull($paperCol);
        $rows = array_slice($kitchen->toArray(null, false, false, false), $h);
        $this->assertNotEmpty($rows);
        foreach (array_filter($rows, fn ($r) => $r[0] !== null) as $r) {
            $this->assertSame('Not observable', $r[$paperCol]);
        }
        // Bill 5003: the Platter at HOT and BAR (one kitchen item, two station rows), the missing Es Jeruk, the reprint request.
        $this->assertCount(1, array_filter($rows, fn ($r) => $r[3] === 'Platter'), 'one kitchen item for a multi-station item');
        $routing = $this->mainRows($book->getSheetByName('Station Routing'), 4);
        $this->assertSame([['Platter', 'Hot'], ['Platter', 'Bar']], array_map(fn ($r) => [$r[2]['v'], $r[3]['v']], $routing), 'one row per item and station');
        $findings = json_encode($book->getSheetByName('Exceptions and Findings')->toArray(null, false, false, false));
        $this->assertStringContainsString('Es Jeruk', $findings);
        $this->assertStringContainsString('Missing kitchen record (system-detected)', $findings);
        $reprints = $this->allText($book);
        $this->assertStringContainsString('Kitchen order reprint requested', $reprints);
        $this->assertStringContainsString('A request recorded in the Quinos activity log. It is not a confirmation that paper was printed', $reprints);
        // No staff name, only the generating staff member (permitted), and no raw-evidence link.
        $actors = DB::table('staff_users')->where('name', '!=', 'Rina Supervisor')->pluck('name')->filter()->all();
        foreach ($actors as $name) {
            $this->assertStringNotContainsString((string) $name, $text, 'no staff name in the bill workbook');
        }
        $this->assertStringNotContainsString('/investigation/raw/', $text);
    }

    public function test_the_bill_workbook_without_investigation_access_keeps_the_journey_and_says_what_is_left_out(): void
    {
        $this->kitchen();
        $u = $this->supervisor(['kitchen.investigation.view']);
        $book = $this->download($u, route('kitchen.reports.journey.export', 5001));
        $this->assertSame(['Investigation Summary', 'Sales Items and Modifiers', 'Kitchen Records', 'Station Routing', 'Exceptions and Findings', 'Recovery and Reprint History'],
            $book->getSheetNames());
        $this->assertStringContainsString('need Order Investigation access', $this->allText($book));
        $this->actingAsStaff($u)->get(route('kitchen.reports.journey.export', 999999))->assertNotFound();
    }

    // ── Untrusted text, long text, empty selections, the memory budget ─────────────────────

    public function test_formula_like_text_stays_text_and_long_indonesian_text_is_kept_whole(): void
    {
        $this->kitchen();
        $long = 'Nasi goreng kampung dengan telur mata sapi, ayam suwir, kerupuk udang dan acar timun; tanpa cabai, kecap dipisah, '
            . 'porsi anak untuk meja dekat jendela — mohon diantar bersamaan dengan minuman hangat setelah sup selesai disajikan kepada tamu.';
        $s = $this->send(6001, self::D . ' 19:00:00', ['table' => '=HYPERLINK("http://x","T")']);
        foreach (['=1+1', '+62 812', '-SUM(A1)', '@cmd', $long] as $i => $desc) {
            $l = $this->line($s, $desc, 1, ['item' => 100 + $i]);
            $this->work($l, 'HOT');
        }
        $u = $this->supervisor();
        $book = $this->download($u, route('kitchen.reports.export', ['item-preparation', 'preset' => 'today']));
        $found = [];
        foreach ($book->getAllSheets() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                foreach ($row->getCellIterator() as $cell) {
                    $v = $cell->getValue();
                    $this->assertFalse($cell->isFormula(), 'no formula anywhere: ' . $sheet->getTitle() . '!' . $cell->getCoordinate());
                    if (is_string($v) && in_array($v, ['=1+1', '+62 812', '-SUM(A1)', '@cmd'], true)) {
                        $this->assertSame(DataType::TYPE_STRING, $cell->getDataType());
                        $this->assertTrue($cell->getStyle()->getQuotePrefix(), 'quote prefix keeps it text when edited');
                        $found[$v] = true;
                    }
                    if ($v === $long) {
                        $this->assertTrue($cell->getStyle()->getAlignment()->getWrapText(), 'long text wraps');
                        $found['long'] = true;
                    }
                }
            }
        }
        $this->assertCount(5, $found, 'every untrusted value found, intact');

        $bill = $this->download($u, route('kitchen.reports.journey.export', 6001));
        foreach ($bill->getAllSheets() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                foreach ($row->getCellIterator() as $cell) {
                    $this->assertFalse($cell->isFormula());
                }
            }
        }
        $this->assertStringContainsString('=HYPERLINK("http://x","T")', $this->allText($bill));
    }

    public function test_an_empty_selection_exports_a_workbook_that_says_so_with_na_never_zero(): void
    {
        $this->kitchen();
        $u = $this->supervisor();
        $book = $this->download($u, route('kitchen.reports.export', ['acknowledgement', 'preset' => 'custom', 'from' => '2026-12-10', 'to' => '2026-12-10']));
        $details = $book->getSheetByName('Details');
        $this->assertStringContainsString('0 row(s)', $this->allText($book));
        $rows = $details->toArray(null, false, false, false);
        $this->assertNotEmpty(array_filter($rows, fn ($r) => is_string($r[0]) && str_contains($r[0], 'No ')), 'the empty statement');
        $vm = $this->vm($u, 'acknowledgement', ['preset' => 'custom', 'from' => '2026-12-10', 'to' => '2026-12-10']);
        foreach ($vm['cards'] as $c) {
            if (in_array($c['format'], ['pct', 'dur'], true)) {
                $this->assertNull($c['value'], 'zero eligible records: unavailable');
            }
        }
        $this->assertStringContainsString(KitchenWorkbook::NA, $this->allText($book));
    }

    public function test_an_invalid_selection_or_one_over_31_days_exports_nothing_and_is_audited(): void
    {
        $this->kitchen();
        $u = $this->supervisor();
        $this->actingAsStaff($u)->get(route('kitchen.reports.export', ['order-journey', 'preset' => 'custom', 'from' => '2026-11-01', 'to' => '2026-12-20']))
            ->assertRedirect();
        $this->assertStringContainsString('at most 31 days', $this->audits(ReportExportController::AUDIT_REFUSED)[0]);
        $this->assertSame([], $this->audits(ReportExportController::AUDIT_DONE));
    }

    public function test_a_workbook_over_the_budget_is_refused_whole_never_cut_short(): void
    {
        $this->kitchen();
        $u = $this->supervisor();
        config(['kitchen.exports.max_cells' => 100]);   // a ceiling below this workbook (deterministic; the memory budget is unit-tested below)
        $res = $this->actingAsStaff($u)->get(route('kitchen.reports.export', ['order-journey', 'preset' => 'today']));
        $res->assertRedirect();
        $this->assertStringStartsWith(route('kitchen.reports.show', 'order-journey') . '?preset=today', (string) $res->headers->get('Location'), 'back to the same selection');
        $res->assertSessionHas('error');
        $this->assertStringContainsString('too large', $this->audits(ReportExportController::AUDIT_REFUSED)[0]);
        $this->assertSame([], $this->audits(ReportExportController::AUDIT_DONE));

        $book = new KitchenWorkbook('t');
        $book->sheet('Details', 'x', [['type' => 'table', 'columns' => [['label' => 'a', 'type' => 'int']], 'rows' => array_fill(0, 200, [1])]]);
        $this->assertGreaterThan(100, $book->cells());
        $path = tempnam(sys_get_temp_dir(), 'kxt');
        try {
            $book->save($path);
            $this->fail('refused');
        } catch (WorkbookTooLarge $e) {
            $this->assertSame('cells', $e->measure);
            $this->assertSame(0, filesize($path), 'nothing written');
            $this->assertDirectoryDoesNotExist($path . '.parts', 'no part file left behind');
        } finally {
            @unlink($path);
        }
    }

    /** Phase 6D: the safety measure is the row volume (kitchen.exports.max_rows), checked exactly while the rows are collected. */
    public function test_the_row_volume_decides_never_the_number_of_days(): void
    {
        $this->kitchen();
        $u = $this->supervisor();
        $sends = $this->vm($u, 'order-journey')['tables'][0]['total'];   // rows of today's Order Journey
        $this->assertGreaterThan(1, $sends);
        config(['kitchen.exports.max_rows' => $sends - 1]);   // one day, but one row too many
        $temp = glob(sys_get_temp_dir() . '/gfs-kx-*') ?: [];
        $res = $this->actingAsStaff($u)->get(route('kitchen.reports.export', ['order-journey', 'preset' => 'today']));
        $res->assertRedirect();
        $res->assertSessionHas('error');
        $this->assertStringContainsString('too large for one request (rows', $this->audits(ReportExportController::AUDIT_REFUSED)[0]);
        $this->assertSame([], $this->audits(ReportExportController::AUDIT_DONE));
        $this->assertSame($temp, glob(sys_get_temp_dir() . '/gfs-kx-*') ?: [], 'no temporary file left behind');
        // Exactly the limit is accepted, and every row is exported.
        config(['kitchen.exports.max_rows' => $sends]);
        $this->travel(7)->seconds();
        $book = $this->download($u, route('kitchen.reports.export', ['order-journey', 'preset' => 'today']));
        $this->assertCount($sends, $this->mainRows($book->getSheetByName('Details'), 3));
    }

    public function test_the_memory_room_comes_from_the_request_limit_and_is_never_raised(): void
    {
        $mb = 1024 * 1024;
        $limit = ini_get('memory_limit');
        $this->assertSame((128 - 40 - 8) * $mb, KitchenWorkbook::memoryRoom(128 * $mb, 40 * $mb));
        $this->assertSame(0, KitchenWorkbook::memoryRoom(128 * $mb, 121 * $mb), 'nothing left: refused, never written partly');
        $this->assertSame(PHP_INT_MAX, KitchenWorkbook::memoryRoom(-1, 40 * $mb), 'no limit');
        config(['kitchen.exports.max_rows' => null]);
        $this->assertSame(KitchenWorkbook::DEFAULT_MAX_ROWS, KitchenWorkbook::maxRows());
        config(['kitchen.exports.max_rows' => 5000]);
        $this->assertSame(5000, KitchenWorkbook::maxRows());
        $this->assertSame($limit, ini_get('memory_limit'), 'the limit is read, never changed');
    }

    // ── Analytics rules carried into the workbook ──────────────────────────────────────────

    public function test_historical_and_observation_only_work_is_outside_compliance_in_the_workbook(): void
    {
        $this->kitchen();
        $u = $this->supervisor();
        $vm = $this->vm($u, 'collection-serving');
        $book = $this->download($u, route('kitchen.reports.export', ['collection-serving', 'preset' => 'today']));
        $text = $this->allText($book);
        $this->assertStringContainsString('Historical imports (records collected after the fact) and Observation Only work are never used for staff performance', $text);
        // Partial quantities and the multi-station item: Item Preparation's customer quantity adds up to V5, the Platter once.
        $ip = $this->vm($u, 'item-preparation');
        $main = collect($ip['tables'])->firstWhere('main', true);
        [$columns, $data] = ReportWorkbook::table($main);
        $book2 = $this->download($u, route('kitchen.reports.export', ['item-preparation', 'preset' => 'today']));
        $rows = $this->mainRows($book2->getSheetByName('Details'), count($columns));
        $this->assertCount(count($data), $rows);
        $platter = array_filter($data, fn ($r) => in_array('Platter', $r, true));
        $this->assertCount(1, $platter, 'a multi-station item is one row of customer quantity');
        $this->assertNotEmpty($vm['cards']);
    }
}
