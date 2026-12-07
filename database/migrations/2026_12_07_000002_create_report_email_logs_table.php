<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per recipient per send (scheduled or manual).
        Schema::create('report_email_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('report_schedule_id')->nullable()->constrained('report_schedules')->nullOnDelete();
            $table->string('source', 10);                 // schedule | manual
            $table->string('schedule_name', 100)->nullable(); // kept even if the schedule is deleted
            $table->string('sent_by', 100)->nullable();   // staff name; null = automatic
            $table->string('recipient', 255);
            $table->string('subject', 255)->nullable();
            $table->json('reports');                      // report labels
            $table->json('attachments')->nullable();      // [{name, size}]
            $table->date('period_from')->nullable();
            $table->date('period_to')->nullable();
            $table->string('status', 10);                 // sent | failed
            $table->text('error')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('created_at');
            $table->index(['report_schedule_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_email_logs');
    }
};
