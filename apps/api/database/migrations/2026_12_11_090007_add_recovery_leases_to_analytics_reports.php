<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('analytics_report_runs')) return;

        Schema::table('analytics_report_runs', function (Blueprint $table): void {
            if (! Schema::hasColumn('analytics_report_runs', 'claim_token')) $table->uuid('claim_token')->nullable();
            if (! Schema::hasColumn('analytics_report_runs', 'claimed_at')) $table->timestamp('claimed_at')->nullable();
            if (! Schema::hasColumn('analytics_report_runs', 'attempts')) $table->unsignedTinyInteger('attempts')->default(0);
        });
        Schema::table('analytics_report_runs', function (Blueprint $table): void {
            $table->index(['status', 'claimed_at', 'scheduled_at'], 'analytics_report_recovery_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('analytics_report_runs')) return;
        if (DB::table('analytics_report_runs')->whereNotNull('claim_token')->orWhere('attempts', '>', 0)->exists()) {
            throw new RuntimeException('Analytics report recovery history exists; retain lease metadata and roll back application code only.');
        }
        Schema::table('analytics_report_runs', function (Blueprint $table): void {
            $table->dropIndex('analytics_report_recovery_idx');
            $table->dropColumn(['claim_token', 'claimed_at', 'attempts']);
        });
    }
};
