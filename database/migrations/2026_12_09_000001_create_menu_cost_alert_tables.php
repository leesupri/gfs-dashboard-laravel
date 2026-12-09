<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Menu Engineering Cost Alerts: application database (db_gfs_dashboard) only. Nothing is
 * written to Quinos.
 *
 *  menu_cost_policies          cost thresholds per department / category / item (the global
 *                              default lives in app_settings, like the other settings)
 *  menu_cost_recipient_groups  who may receive alerts (addresses are entered by an administrator)
 *  menu_cost_alerts            one row per alert: reference, type, severity, sender, period,
 *                              notification status and investigation (workflow) status, kept apart
 *  menu_cost_alert_items       immutable calculation snapshot of every item in an alert
 *  menu_cost_alert_deliveries  one row per alert, channel and recipient (only "mail" today)
 *  menu_cost_snapshots         validated recipe-cost history of sales items (deduplicated, pruned)
 *  menu_cost_alert_events      fingerprints of automatically alerted issues (duplicate prevention)
 *
 * cost_source on alert items and snapshots is added by 2026_12_09_000002 (this migration had
 * already been applied on a development database when the column was introduced).
 *
 * Future external tickets (e.g. osTicket) can reference menu_cost_alerts.id / reference from a
 * table of their own in a later migration; nothing for them is created now.
 */
return new class extends Migration
{
    private const CONNECTION = 'mysql';

    public function up(): void
    {
        $this->guardAppDatabase();
        $schema = Schema::connection(self::CONNECTION);

        $schema->create('menu_cost_policies', function (Blueprint $table) {
            $table->id();
            $table->string('scope', 20);                       // department, category, item
            $table->unsignedBigInteger('scope_id');            // Quinos id of that department / category / item
            $table->string('scope_name', 150)->nullable();     // label when saved (Quinos names can change)
            $table->decimal('warning_pct', 7, 2)->nullable();  // null = inherit
            $table->decimal('high_pct', 7, 2)->nullable();
            $table->decimal('increase_pct', 7, 2)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['scope', 'scope_id']);
        });

        $schema->create('menu_cost_recipient_groups', function (Blueprint $table) {
            $table->id();
            $table->string('key', 40)->unique();
            $table->string('name', 100);
            $table->text('emails')->nullable();                // JSON list, entered by an administrator
            $table->boolean('active')->default(true);
            $table->boolean('receives_daily')->default(false); // automatic daily digest, detections, reminders
            $table->boolean('receives_weekly')->default(false);
            $table->boolean('custom')->default(false);
            $table->timestamps();
        });

        $schema->create('menu_cost_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 30)->nullable()->unique();
            $table->string('type', 20);                        // single, batch, digest, detection
            $table->string('source', 20)->default('manual');   // manual, schedule
            $table->string('severity', 20);                    // critical, high, warning, data_issue, ok
            $table->foreignId('sender_staff_id')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->string('sender_name', 100)->nullable();    // "System" for scheduled alerts
            $table->string('subject', 200);
            $table->date('period_from')->nullable();
            $table->date('period_to')->nullable();
            $table->timestamp('calculated_at')->nullable();    // when the recipe costs were calculated
            $table->unsignedTinyInteger('price_level')->default(2);
            $table->string('cost_basis', 20)->default('average');
            $table->string('scope', 20)->default('category');
            $table->unsignedInteger('item_count')->default(0);
            $table->text('summary')->nullable();               // JSON KPI snapshot
            $table->text('recipients')->nullable();            // JSON [{group_id, key, name, emails}]
            $table->text('notes')->nullable();
            $table->string('delivery_status', 20)->default('draft')->index();  // draft, queued, sent, partial, failed
            $table->string('workflow_status', 20)->default('open')->index();   // open, acknowledged, under_review, resolved, dismissed
            $table->foreignId('assigned_staff_id')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->foreignId('acknowledged_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->unsignedInteger('send_count')->default(0);
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamp('last_reminded_at')->nullable();
            $table->timestamps();
            $table->index('created_at');
        });

        $schema->create('menu_cost_alert_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('alert_id')->constrained('menu_cost_alerts')->cascadeOnDelete();
            $table->unsignedBigInteger('item_id')->index();    // Quinos tbl_items.id
            $table->string('item_code', 60)->nullable();
            $table->string('item_name', 200);
            $table->string('department', 100)->nullable();
            $table->string('category', 100)->nullable();
            $table->decimal('price', 16, 2)->nullable();
            $table->string('price_source', 20);                // price2, price1_fallback, priceN
            $table->decimal('cost', 16, 4)->nullable();        // current calculated recipe cost per portion
            $table->decimal('cost_pct', 9, 2)->nullable();
            $table->decimal('margin', 16, 2)->nullable();      // price − current recipe cost
            $table->decimal('cm_unit', 16, 2)->nullable();     // avg net sold price − current recipe cost (estimate)
            $table->decimal('qty', 16, 3)->nullable();
            $table->decimal('net_sales', 18, 2)->nullable();
            $table->decimal('cm_total', 18, 2)->nullable();
            $table->decimal('cost_at_sale', 16, 4)->nullable(); // unit cost Quinos recorded on the sales lines
            $table->string('class', 20)->nullable();           // star, plowhorse, puzzle, dog
            $table->string('severity', 20);
            $table->boolean('complete')->default(true);        // false = data issue, never compared
            $table->text('reasons')->nullable();               // JSON list of reason keys
            $table->text('thresholds')->nullable();            // JSON thresholds that applied, with their source
            $table->text('previous')->nullable();              // JSON previous verified snapshot, when compared
            $table->text('ingredients')->nullable();           // JSON top-level ingredient costs at alert time
            $table->timestamps();
        });

        $schema->create('menu_cost_alert_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('alert_id')->constrained('menu_cost_alerts')->cascadeOnDelete();
            $table->string('channel', 20)->default('mail');
            $table->string('recipient', 190);
            $table->string('group_name', 100)->nullable();
            $table->string('status', 20)->default('queued')->index(); // queued, sending, accepted, failed
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('last_error', 255)->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('accepted_at')->nullable();      // accepted by the mail server (not proof of inbox delivery)
            $table->timestamp('next_attempt_at')->nullable()->index();
            $table->timestamps();
            $table->unique(['alert_id', 'channel', 'recipient']);
        });

        $schema->create('menu_cost_snapshots', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('item_id');
            $table->string('item_code', 60)->nullable();
            $table->string('item_name', 200);
            $table->unsignedTinyInteger('price_level')->default(2);
            $table->string('cost_basis', 20)->default('average');
            $table->decimal('price', 16, 2)->nullable();
            $table->string('price_source', 20);
            $table->decimal('cost', 16, 4)->nullable();
            $table->decimal('cost_pct', 9, 2)->nullable();
            $table->decimal('margin', 16, 2)->nullable();
            $table->string('severity', 20)->nullable();
            $table->boolean('complete')->default(false);
            $table->text('ingredients')->nullable();           // JSON [{item_id, code, name, unit_cost, cost}]
            $table->string('state_hash', 40);
            $table->timestamp('calculated_at');
            $table->timestamp('created_at')->nullable();
            $table->index(['item_id', 'cost_basis', 'price_level', 'calculated_at'], 'menu_cost_snapshots_lookup');
            $table->index('calculated_at');
        });

        $schema->create('menu_cost_alert_events', function (Blueprint $table) {
            $table->id();
            $table->string('fingerprint', 40)->unique();
            $table->unsignedBigInteger('item_id')->index();
            $table->string('reason', 40);
            $table->string('severity', 20);
            $table->decimal('cost', 16, 4)->nullable();
            $table->foreignId('last_alert_id')->nullable()->constrained('menu_cost_alerts')->nullOnDelete();
            $table->timestamp('last_notified_at')->nullable();
            $table->timestamp('cleared_at')->nullable();
            $table->timestamps();
        });

        // The recipient groups the sender can choose from. No address is invented: an
        // administrator enters them in Settings → Menu Cost Alerts → Recipients.
        $now = now();
        foreach ([
            ['finance', 'Finance / Accounting'],
            ['purchasing', 'Purchasing'],
            ['kitchen', 'Kitchen'],
            ['bar', 'Beverage / Bar'],
            ['store', 'Inventory / Store'],
            ['management', 'Management'],
        ] as [$key, $name]) {
            DB::connection(self::CONNECTION)->table('menu_cost_recipient_groups')->insert([
                'key' => $key, 'name' => $name, 'emails' => '[]', 'active' => true,
                'receives_daily' => false, 'receives_weekly' => false, 'custom' => false,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        $this->guardAppDatabase();
        $schema = Schema::connection(self::CONNECTION);
        $schema->dropIfExists('menu_cost_alert_events');
        $schema->dropIfExists('menu_cost_snapshots');
        $schema->dropIfExists('menu_cost_alert_deliveries');
        $schema->dropIfExists('menu_cost_alert_items');
        $schema->dropIfExists('menu_cost_alerts');
        $schema->dropIfExists('menu_cost_recipient_groups');
        $schema->dropIfExists('menu_cost_policies');
    }

    /**
     * Refuse to touch anything that could be Quinos:
     *  - the migration run itself was started on the Quinos connection (--database=reports_mysql);
     *  - the app connection's database is db_gundaling (the Quinos database name);
     *  - the app connection's database has the same name as the Quinos connection's database, on
     *    any host ("localhost" and "127.0.0.1" can be the same server), or is the same SQLite file.
     */
    private function guardAppDatabase(): void
    {
        $app    = (array) config('database.connections.' . self::CONNECTION, []);
        $quinos = (array) config('database.connections.reports_mysql', []);
        $appDb  = strtolower(trim((string) ($app['database'] ?? '')));
        $qDb    = strtolower(trim((string) ($quinos['database'] ?? '')));

        $refuse = match (true) {
            DB::getDefaultConnection() === 'reports_mysql' => 'the migration was started on the Quinos connection (reports_mysql)',
            $appDb === 'db_gundaling'                       => 'the app connection points at db_gundaling',
            $appDb !== '' && $appDb !== ':memory:' && $appDb === $qDb => 'the app connection uses the same database as reports_mysql',
            default                                         => null,
        };
        if ($refuse !== null) {
            throw new RuntimeException("Menu cost alert migration refused: {$refuse}. Nothing was changed.");
        }
    }
};
