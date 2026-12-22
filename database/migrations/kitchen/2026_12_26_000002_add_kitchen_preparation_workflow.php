<?php

use App\Services\Kitchen\Support\KitchenMigrationGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen Operations, Phase 4: station preparation progress, cancellation notices and supervisor
 * corrections (workflow-and-statuses.md; phase4-implementation.md). Application database only:
 * nothing here writes to Quinos.
 *
 * kitchen_work_items (one kitchen line at one station) gains:
 *  - status values preparing and ready besides pending and acknowledged;
 *  - quantity progress (qty_started, qty_ready; decimal, as Quinos quantities) and the source
 *    quantity last reconciled (src_quantity_seen, src_void_seen, qty_active_seen);
 *  - timings: first screen receipt, preparation start, first partial and full readiness;
 *  - the cancellation notice (observed, required or automatic, acknowledged by whom and when);
 *  - needs_review with its reason, for source evidence that conflicts with recorded progress.
 * kitchen_work_item_events stays append-only and gains the transition (from/to status), quantity,
 * source version, reason and the event a correction refers to. A request id is unique per work
 * item, so a repeated submission can never be applied twice.
 *
 * Existing acknowledgements are kept as they are: every new column is nullable or defaults to zero.
 * down() refuses while any preparation progress, cancellation acknowledgement, review, screen
 * receipt or Phase 4 event exists.
 */
return new class extends Migration
{
    private const ITEM_COLUMNS = ['qty_started', 'qty_ready', 'qty_active_seen', 'src_quantity_seen', 'src_void_seen', 'screen_seen_at', 'screen_seen_by',
        'prep_started_at', 'prep_started_by', 'first_ready_at', 'ready_at', 'ready_by', 'cancel_notice', 'cancel_observed_at', 'cancel_notice_qty',
        'cancel_ack_at', 'cancel_ack_by', 'needs_review', 'review_reason', 'source_note'];

    private const EVENT_COLUMNS = ['actor_type', 'from_status', 'to_status', 'quantity', 'source_version', 'reason', 'corrects_event_id'];

    public function up(): void
    {
        $name = KitchenMigrationGuard::assertSafe();
        $db = DB::connection($name);
        // The unique key below needs one event per work item and request id; refuse before changing anything.
        $dupes = $db->table('kitchen_work_item_events')->whereNotNull('request_id')->select('work_item_id', 'request_id')
            ->groupBy('work_item_id', 'request_id')->havingRaw('COUNT(*) > 1')->limit(1)->get();
        if ($dupes->isNotEmpty()) {
            throw new RuntimeException('Kitchen migration refused: kitchen_work_item_events has a repeated request id for one work item. Nothing was changed.');
        }
        $schema = Schema::connection($name);

        $schema->table('kitchen_work_items', function (Blueprint $t) {
            $t->decimal('qty_started', 12, 3)->default(0)->after('acknowledged_by');   // portions started (includes ready)
            $t->decimal('qty_ready', 12, 3)->default(0)->after('qty_started');
            $t->decimal('qty_active_seen', 12, 3)->nullable()->after('qty_ready');        // active quantity at the last reconciliation
            $t->decimal('src_quantity_seen', 12, 3)->nullable()->after('qty_active_seen'); // Quinos quantity / voidQuantity then
            $t->decimal('src_void_seen', 12, 3)->nullable()->after('src_quantity_seen');
            $t->dateTime('screen_seen_at')->nullable()->after('src_void_seen');           // first screen receipt (not staff, not printing)
            $t->unsignedBigInteger('screen_seen_by')->nullable()->after('screen_seen_at');
            $t->dateTime('prep_started_at')->nullable()->after('screen_seen_by');
            $t->unsignedBigInteger('prep_started_by')->nullable()->after('prep_started_at');
            $t->dateTime('first_ready_at')->nullable()->after('prep_started_by');        // first partial completion
            $t->dateTime('ready_at')->nullable()->after('first_ready_at');               // fully ready
            $t->unsignedBigInteger('ready_by')->nullable()->after('ready_at');
            $t->string('cancel_notice', 12)->nullable()->after('ready_by');              // required, acknowledged, automatic
            $t->dateTime('cancel_observed_at')->nullable()->after('cancel_notice');
            $t->decimal('cancel_notice_qty', 12, 3)->nullable()->after('cancel_observed_at');
            $t->dateTime('cancel_ack_at')->nullable()->after('cancel_notice_qty');
            $t->unsignedBigInteger('cancel_ack_by')->nullable()->after('cancel_ack_at');
            $t->boolean('needs_review')->default(false)->after('cancel_ack_by');
            $t->string('review_reason', 255)->nullable()->after('needs_review');
            $t->string('source_note', 255)->nullable()->after('review_reason');          // bill movement, as last reconciled
            $t->index(['station_key', 'ready_at'], 'kitchen_work_items_station_ready_index');
            $t->index('eligible_at', 'kitchen_work_items_eligible_index');   // reconciliation window
        });

        $schema->table('kitchen_work_item_events', function (Blueprint $t) {
            $t->string('actor_type', 10)->default('staff')->after('actor_id');          // staff, system, screen
            $t->string('from_status', 16)->nullable()->after('event');
            $t->string('to_status', 16)->nullable()->after('from_status');
            $t->decimal('quantity', 12, 3)->nullable()->after('to_status');
            $t->string('source_version', 40)->nullable()->after('quantity');           // kitchen line row hash when acted on
            $t->string('reason', 255)->nullable()->after('source_version');
            $t->unsignedBigInteger('corrects_event_id')->nullable()->after('reason');
            $t->unique(['work_item_id', 'request_id'], 'kitchen_work_item_events_item_request_unique');
        });
    }

    public function down(): void
    {
        $name = KitchenMigrationGuard::assertSafe();
        $schema = Schema::connection($name);
        if (! $schema->hasColumn('kitchen_work_items', 'qty_started')) {
            return;
        }
        $db = DB::connection($name);
        $held = $db->table('kitchen_work_items')->where(fn ($q) => $q->whereIn('status', ['preparing', 'ready'])->orWhere('qty_started', '>', 0)
            ->orWhere('qty_ready', '>', 0)->orWhereNotNull('cancel_notice')->orWhereNotNull('screen_seen_at')->orWhere('needs_review', true))->exists()
            || $db->table('kitchen_work_item_events')->where(fn ($q) => $q->where('event', '!=', 'acknowledged')->orWhereNotNull('quantity')->orWhereNotNull('reason'))->exists();
        if ($held) {
            throw new RuntimeException('Kitchen migration rollback refused: work items hold preparation progress, cancellation notices, reviews or screen receipts. '
                . 'They are portal records; export and delete them on purpose first. Acknowledgements and collected evidence are not affected.');
        }
        $schema->table('kitchen_work_item_events', function (Blueprint $t) {
            $t->dropUnique('kitchen_work_item_events_item_request_unique');
        });
        $schema->table('kitchen_work_item_events', function (Blueprint $t) {
            $t->dropColumn(self::EVENT_COLUMNS);
        });
        $schema->table('kitchen_work_items', function (Blueprint $t) {
            $t->dropIndex('kitchen_work_items_station_ready_index');
            $t->dropIndex('kitchen_work_items_eligible_index');
        });
        $schema->table('kitchen_work_items', function (Blueprint $t) {
            $t->dropColumn(self::ITEM_COLUMNS);
        });
    }
};
