<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('analytics_customer_daily')) {
            Schema::create('analytics_customer_daily', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->date('metric_date');
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('viewer_key', 128);
                $table->unsignedBigInteger('active_watch_seconds')->default(0);
                $table->unsignedBigInteger('unique_coverage_seconds')->default(0);
                $table->unsignedBigInteger('rewatch_seconds')->default(0);
                $table->unsignedInteger('sessions_count')->default(0);
                $table->timestamps();
                $table->unique(['metric_date', 'viewer_key'], 'acd_customer_date_viewer_uq');
                $table->index(['user_id', 'metric_date'], 'acd_customer_user_date_idx');
            });
        }

        if (! Schema::hasTable('analytics_customer_daily_staging')) {
            Schema::create('analytics_customer_daily_staging', function (Blueprint $table): void {
                $table->uuid('run_id');
                $table->date('metric_date');
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('viewer_key', 128);
                $table->unsignedBigInteger('active_watch_seconds')->default(0);
                $table->unsignedBigInteger('unique_coverage_seconds')->default(0);
                $table->unsignedBigInteger('rewatch_seconds')->default(0);
                $table->unsignedInteger('sessions_count')->default(0);
                $table->timestamps();
                $table->unique(['run_id', 'metric_date', 'viewer_key'], 'acustd_staging_run_viewer_uq');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('analytics_customer_daily') && DB::table('analytics_customer_daily')->exists()) {
            throw new \RuntimeException('analytics_customer_daily aggregates exist; preserve historical customer daily totals and roll back code only.');
        }
        Schema::dropIfExists('analytics_customer_daily_staging');
        Schema::dropIfExists('analytics_customer_daily');
    }
};
