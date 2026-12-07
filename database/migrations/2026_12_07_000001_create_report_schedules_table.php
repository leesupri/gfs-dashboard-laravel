<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->boolean('enabled')->default(true);
            $table->json('reports');                         // ReportMailer::REPORTS keys
            $table->text('recipients');                      // comma-separated emails
            $table->string('frequency', 10)->default('daily'); // daily | weekly | monthly
            $table->unsignedTinyInteger('day')->nullable();  // weekly: 1=Mon … 7=Sun; monthly: 1–28
            $table->string('send_time', 5)->default('07:00'); // HH:MM
            $table->string('period', 20)->default('yesterday'); // ReportMailer::PERIODS key
            $table->text('note')->nullable();
            $table->date('last_sent_on')->nullable();
            $table->text('last_result')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_schedules');
    }
};
