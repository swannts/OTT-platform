<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Align content_id to varchar(64) to match playback_sessions, entertainments, episodes, and live_tv_channel UUIDs as well as numeric video IDs
        foreach ([
            'analytics_events' => true,
            'analytics_content_daily' => false,
            'analytics_daily_viewer_uniques' => false,
            'analytics_content_retention' => false,
            'analytics_retention_viewer_reach' => false,
            'analytics_session_rollups' => false,
            'analytics_content_cost_allocations' => false,
        ] as $table => $nullable) {
            if (Schema::hasTable($table)) {
                $nullSql = $nullable ? 'NULL' : 'NOT NULL';
                DB::statement("ALTER TABLE `{$table}` MODIFY COLUMN `content_id` VARCHAR(64) {$nullSql}");
            }
        }

        // 2. Include metric_date in analytics_retention_viewer_reach uniqueness so multi-day viewers are counted per day and date-range filtered accurately
        if (Schema::hasTable('analytics_retention_viewer_reach')) {
            Schema::table('analytics_retention_viewer_reach', function (Blueprint $table): void {
                try {
                    $table->dropUnique('uniq_arvr_content_ver_bucket_viewer');
                } catch (\Throwable) {
                    // Index may already be updated
                }
                $table->unique(
                    ['metric_date', 'content_type', 'content_id', 'media_version', 'bucket_index', 'viewer_key'],
                    'uniq_arvr_date_content_ver_bucket_viewer'
                );
            });
        }

        // 3. Separate elapsed watch time, unique content coverage, and rewatch duration in analytics_session_rollups
        if (Schema::hasTable('analytics_session_rollups')) {
            Schema::table('analytics_session_rollups', function (Blueprint $table): void {
                if (! Schema::hasColumn('analytics_session_rollups', 'unique_coverage_seconds')) {
                    $table->unsignedInteger('unique_coverage_seconds')->default(0)->after('accumulated_watched_seconds');
                }
                if (! Schema::hasColumn('analytics_session_rollups', 'rewatch_seconds')) {
                    $table->unsignedInteger('rewatch_seconds')->default(0)->after('unique_coverage_seconds');
                }
            });
        }

        // 4. Add task_id (char(36)) on analytics_alert_events to link admin_tasks alongside numeric operations_incidents.id
        if (Schema::hasTable('analytics_alert_events')) {
            Schema::table('analytics_alert_events', function (Blueprint $table): void {
                if (! Schema::hasColumn('analytics_alert_events', 'task_id')) {
                    $table->char('task_id', 36)->nullable()->after('incident_id');
                }
            });
        }

        // 5. Immutable revenue allocation snapshots for approved attribution policies
        if (! Schema::hasTable('analytics_revenue_snapshots')) {
            Schema::create('analytics_revenue_snapshots', function (Blueprint $table): void {
                $table->char('id', 36)->primary();
                $table->string('period', 7)->index();
                $table->string('policy_key', 64);
                $table->unsignedInteger('policy_version');
                $table->string('content_type', 24);
                $table->string('content_id', 64);
                $table->string('currency', 8)->default('BDT');
                $table->bigInteger('direct_revenue_minor')->default(0);
                $table->bigInteger('attributed_subscription_minor')->default(0);
                $table->bigInteger('attributed_advertising_minor')->default(0);
                $table->bigInteger('subscription_pool_minor')->default(0);
                $table->bigInteger('advertising_pool_minor')->default(0);
                $table->json('calculation_inputs')->nullable();
                $table->unsignedBigInteger('approved_by')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->timestamps();

                $table->unique(['period', 'policy_key', 'policy_version', 'content_type', 'content_id'], 'uniq_ars_period_policy_content');
            });
        }

        // 6. Add approved_by / approved_at to analytics_attribution_policies for independent approval & immutable versions
        if (Schema::hasTable('analytics_attribution_policies')) {
            Schema::table('analytics_attribution_policies', function (Blueprint $table): void {
                if (! Schema::hasColumn('analytics_attribution_policies', 'approved_by')) {
                    $table->unsignedBigInteger('approved_by')->nullable()->after('updated_by');
                }
                if (! Schema::hasColumn('analytics_attribution_policies', 'approved_at')) {
                    $table->timestamp('approved_at')->nullable()->after('approved_by');
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('analytics_revenue_snapshots');

        if (Schema::hasTable('analytics_alert_events') && Schema::hasColumn('analytics_alert_events', 'task_id')) {
            Schema::table('analytics_alert_events', fn (Blueprint $table) => $table->dropColumn('task_id'));
        }

        if (Schema::hasTable('analytics_session_rollups')) {
            Schema::table('analytics_session_rollups', function (Blueprint $table): void {
                foreach (['unique_coverage_seconds', 'rewatch_seconds'] as $col) {
                    if (Schema::hasColumn('analytics_session_rollups', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
