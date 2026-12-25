<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 6E.3C Part C: durable ticket submission identification (docs/portal-quality-audit/34-ticket-submission-reliability.md).
 *
 *  - submission_key: an HMAC of the form's one-time key (never the key itself, nothing personal), unique. The ticket and
 *    its key are written in one transaction, so a form that was saved can never be saved again, however late the
 *    resend comes (the cache claim alone expired after 120 s).
 *  - notified_at: set when the "ticket created" mails are claimed (once, by a conditional update). A resend of a form
 *    whose request died after saving but before mailing sends them; no resend can send them twice.
 *
 * Application database only; additive and nullable, so existing tickets stay valid (null = before the column existed,
 * or a form without a key). Never run on the populated development database without the owner's approval.
 */
return new class extends Migration
{
    private const CONNECTION = 'mysql';

    public function up(): void
    {
        $this->guardAppDatabase();
        $schema = Schema::connection(self::CONNECTION);

        if (! $schema->hasColumn('tickets', 'submission_key')) {
            $schema->table('tickets', function (Blueprint $t) {
                $t->char('submission_key', 64)->nullable()->after('ticket_number');
                $t->unique('submission_key', 'tickets_submission_key_unique');
            });
        }
        if (! $schema->hasColumn('tickets', 'notified_at')) {
            $schema->table('tickets', function (Blueprint $t) {
                $t->timestamp('notified_at')->nullable()->after('resolved_at');
            });
        }
    }

    public function down(): void
    {
        $this->guardAppDatabase();
        $schema = Schema::connection(self::CONNECTION);

        if ($schema->hasColumn('tickets', 'submission_key')) {
            $schema->table('tickets', function (Blueprint $t) {
                $t->dropUnique('tickets_submission_key_unique');
                $t->dropColumn('submission_key');
            });
        }
        if ($schema->hasColumn('tickets', 'notified_at')) {
            $schema->table('tickets', fn (Blueprint $t) => $t->dropColumn('notified_at'));
        }
    }

    /** Same refusal rules as the other app-database migrations: never anything that could be Quinos. */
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
            throw new RuntimeException("Ticket submission migration refused: {$refuse}. Nothing was changed.");
        }
    }
};
