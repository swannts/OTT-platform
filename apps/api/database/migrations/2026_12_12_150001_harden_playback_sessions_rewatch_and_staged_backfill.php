<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('playback_sessions')) {
            Schema::table('playback_sessions', function (Blueprint $table): void {
                if (! Schema::hasColumn('playback_sessions', 'viewer_key')) {
                    $table->string('viewer_key', 128)->nullable()->after('user_id')->index();
                }
                if (! Schema::hasColumn('playback_sessions', 'media_version')) {
                    $table->string('media_version', 64)->nullable()->after('content_type');
                }
            });
        }

        if (Schema::hasTable('analytics_session_rollups')) {
            Schema::table('analytics_session_rollups', function (Blueprint $table): void {
                if (! Schema::hasColumn('analytics_session_rollups', 'rewatch_coverage_seconds')) {
                    $table->unsignedBigInteger('rewatch_coverage_seconds')->default(0)->after('rewatch_seconds');
                }
            });
        }

        if (Schema::hasTable('analytics_aggregation_runs')) {
            Schema::table('analytics_aggregation_runs', function (Blueprint $table): void {
                if (! Schema::hasColumn('analytics_aggregation_runs', 'stage_status')) {
                    $table->string('stage_status', 32)->nullable()->after('status');
                }
                if (! Schema::hasColumn('analytics_aggregation_runs', 'last_processed_session_id')) {
                    $table->string('last_processed_session_id', 64)->nullable()->after('checkpoint_cursor');
                }
                if (! Schema::hasColumn('analytics_aggregation_runs', 'last_processed_event_at')) {
                    $table->timestamp('last_processed_event_at')->nullable()->after('last_processed_session_id');
                }
                if (! Schema::hasColumn('analytics_aggregation_runs', 'last_processed_event_id')) {
                    $table->string('last_processed_event_id', 64)->nullable()->after('last_processed_event_at');
                }
                if (! Schema::hasColumn('analytics_aggregation_runs', 'pruned_history_detected')) {
                    $table->boolean('pruned_history_detected')->default(false)->after('last_processed_event_id');
                }
                if (! Schema::hasColumn('analytics_aggregation_runs', 'is_authoritative')) {
                    $table->boolean('is_authoritative')->default(true)->after('pruned_history_detected');
                }
            });
        }

        if (! Schema::hasTable('analytics_content_daily_staging')) {
            Schema::create('analytics_content_daily_staging', function (Blueprint $table): void {
                $table->uuid('run_id');
                $table->date('metric_date');
                $table->string('content_type', 24);
                $table->string('content_id', 64);
                $table->unsignedBigInteger('impressions')->default(0);
                $table->unsignedBigInteger('detail_visits')->default(0);
                $table->unsignedBigInteger('playback_requests')->default(0);
                $table->unsignedBigInteger('playback_starts')->default(0);
                $table->unsignedBigInteger('qualified_views')->default(0);
                $table->unsignedBigInteger('unique_viewers')->default(0);
                $table->unsignedBigInteger('total_watch_seconds')->default(0);
                $table->unsignedBigInteger('completions')->default(0);
                $table->unsignedBigInteger('early_abandonments')->default(0);
                $table->unsignedBigInteger('watchlist_adds')->default(0);
                $table->unsignedBigInteger('favorites')->default(0);
                $table->unsignedBigInteger('playback_errors')->default(0);
                $table->timestamps();
                $table->unique(['run_id', 'metric_date', 'content_type', 'content_id'], 'acd_staging_run_content_uq');
            });
        }

        if (! Schema::hasTable('analytics_content_retention_daily_staging')) {
            Schema::create('analytics_content_retention_daily_staging', function (Blueprint $table): void {
                $table->uuid('run_id');
                $table->date('metric_date');
                $table->string('content_type', 24);
                $table->string('content_id', 64);
                $table->string('media_version', 64)->default('v1');
                $table->unsignedInteger('bucket_index');
                $table->unsignedInteger('bucket_start_sec');
                $table->unsignedInteger('bucket_end_sec');
                $table->unsignedBigInteger('viewers_reached')->default(0);
                $table->unsignedBigInteger('watch_seconds')->default(0);
                $table->unsignedBigInteger('replay_count')->default(0);
                $table->unsignedBigInteger('seek_forward_count')->default(0);
                $table->unsignedBigInteger('seek_backward_count')->default(0);
                $table->unsignedBigInteger('abandonment_count')->default(0);
                $table->timestamps();
                $table->unique(['run_id', 'metric_date', 'content_type', 'content_id', 'media_version', 'bucket_index'], 'acrd_staging_run_bucket_uq');
            });
        }
    }

    public function down(): void
    {
        // Deliberate data-preservation policy: refuse destructive column drops if any operational telemetry/run state exists.
        if (Schema::hasTable('playback_sessions')
            && Schema::hasColumn('playback_sessions', 'viewer_key')
            && DB::table('playback_sessions')->whereNotNull('viewer_key')->exists()) {
            throw new \RuntimeException('playback_sessions identity bindings exist; retain columns and roll back application code only.');
        }
        if (Schema::hasTable('analytics_session_rollups')
            && Schema::hasColumn('analytics_session_rollups', 'rewatch_coverage_seconds')
            && DB::table('analytics_session_rollups')->where('rewatch_coverage_seconds', '>', 0)->exists()) {
            throw new \RuntimeException('analytics_session_rollups rewatch coverage data exists; retain columns and roll back application code only.');
        }
        if (Schema::hasTable('analytics_aggregation_runs')
            && Schema::hasColumn('analytics_aggregation_runs', 'stage_status')
            && DB::table('analytics_aggregation_runs')->whereNotNull('stage_status')->exists()) {
            throw new \RuntimeException('analytics_aggregation_runs staged backfill metadata exists; retain columns and roll back application code only.');
        }

        Schema::dropIfExists('analytics_content_retention_daily_staging');
        Schema::dropIfExists('analytics_content_daily_staging');

        if (Schema::hasTable('analytics_aggregation_runs')) {
            Schema::table('analytics_aggregation_runs', function (Blueprint $table): void {
                foreach (['is_authoritative', 'pruned_history_detected', 'last_processed_event_id', 'last_processed_event_at', 'last_processed_session_id', 'stage_status'] as $col) {
                    if (Schema::hasColumn('analytics_aggregation_runs', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('analytics_session_rollups') && Schema::hasColumn('analytics_session_rollups', 'rewatch_coverage_seconds')) {
            Schema::table('analytics_session_rollups', function (Blueprint $table): void {
                $table->dropColumn('rewatch_coverage_seconds');
            });
        }

        if (Schema::hasTable('playback_sessions')) {
            Schema::table('playback_sessions', function (Blueprint $table): void {
                if (Schema::hasColumn('playback_sessions', 'viewer_key')) {
                    $table->dropIndex(['viewer_key']);
                    $table->dropColumn('viewer_key');
                }
                if (Schema::hasColumn('playback_sessions', 'media_version')) {
                    $table->dropColumn('media_version');
                }
            });
        }
    }
};
