<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('analytics_aggregation_runs')) {
            Schema::table('analytics_aggregation_runs', function (Blueprint $table): void {
                if (! Schema::hasColumn('analytics_aggregation_runs', 'from_date')) {
                    $table->date('from_date')->nullable()->after('window_start');
                }
                if (! Schema::hasColumn('analytics_aggregation_runs', 'to_date')) {
                    $table->date('to_date')->nullable()->after('window_end');
                }
                if (! Schema::hasColumn('analytics_aggregation_runs', 'input_cutoff_at')) {
                    $table->timestamp('input_cutoff_at')->nullable()->after('to_date');
                }
                if (! Schema::hasColumn('analytics_aggregation_runs', 'processing_phase')) {
                    $table->string('processing_phase', 32)->nullable()->after('stage_status');
                }
                if (! Schema::hasColumn('analytics_aggregation_runs', 'current_group_session_id')) {
                    $table->string('current_group_session_id', 100)->nullable()->after('last_processed_session_id');
                }
                if (! Schema::hasColumn('analytics_aggregation_runs', 'non_session_last_event_at')) {
                    $table->timestamp('non_session_last_event_at')->nullable()->after('last_processed_event_id');
                }
                if (! Schema::hasColumn('analytics_aggregation_runs', 'non_session_last_event_id')) {
                    $table->string('non_session_last_event_id', 64)->nullable()->after('non_session_last_event_at');
                }
                if (! Schema::hasColumn('analytics_aggregation_runs', 'policy_version')) {
                    $table->string('policy_version', 32)->nullable()->after('is_authoritative');
                }
            });
        }

        if (! Schema::hasTable('analytics_session_rollups_staging')) {
            Schema::create('analytics_session_rollups_staging', function (Blueprint $table): void {
                $table->uuid('run_id');
                $table->string('playback_session_id', 100);
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('viewer_key', 120);
                $table->string('content_type', 40);
                $table->string('content_id', 64);
                $table->string('media_version', 64)->default('v1');
                $table->unsignedInteger('content_duration_seconds')->nullable();
                $table->unsignedInteger('accumulated_watched_seconds')->default(0);
                $table->unsignedInteger('unique_coverage_seconds')->default(0);
                $table->unsignedBigInteger('rewatch_coverage_seconds')->default(0);
                $table->unsignedInteger('rewatch_seconds')->default(0);
                $table->unsignedInteger('paused_seconds')->default(0);
                $table->unsignedInteger('buffering_seconds')->default(0);
                $table->decimal('last_playback_speed', 4, 2)->default(1.00);
                $table->boolean('qualified_counted')->default(false);
                $table->unsignedInteger('last_position_seconds')->default(0);
                $table->unsignedInteger('last_sequence')->default(0);
                $table->unsignedInteger('max_position_seconds')->default(0);
                $table->json('watched_intervals')->nullable();
                $table->boolean('is_paused')->default(false);
                $table->timestamp('paused_started_at')->nullable();
                $table->boolean('is_buffering')->default(false);
                $table->timestamp('buffering_started_at')->nullable();
                $table->boolean('completed')->default(false);
                $table->boolean('end_reached')->default(false);
                $table->boolean('abandoned')->default(false);
                $table->timestamp('last_heartbeat_at')->nullable();
                $table->timestamp('last_lifecycle_at')->nullable();
                $table->timestamp('first_started_at')->nullable();
                $table->timestamps();
                $table->unique(['run_id', 'playback_session_id'], 'uniq_asrs_run_session');
            });
        }

        if (! Schema::hasTable('analytics_backfill_session_snapshots')) {
            Schema::create('analytics_backfill_session_snapshots', function (Blueprint $table): void {
                $table->uuid('run_id');
                $table->string('playback_session_id', 100);
                $table->json('snapshot_payload');
                $table->boolean('history_pruned')->default(false);
                $table->timestamp('snapshot_captured_at');
                $table->timestamp('created_at')->useCurrent();
                $table->unique(['run_id', 'playback_session_id'], 'uniq_abss_run_session');
            });
        }

        if (! Schema::hasTable('analytics_daily_viewer_uniques_staging')) {
            Schema::create('analytics_daily_viewer_uniques_staging', function (Blueprint $table): void {
                $table->uuid('run_id');
                $table->date('metric_date');
                $table->string('content_type', 40);
                $table->string('content_id', 64);
                $table->string('viewer_key', 120);
                $table->boolean('is_authenticated')->default(false);
                $table->timestamp('created_at')->useCurrent();
                $table->unique(['run_id', 'metric_date', 'content_type', 'content_id', 'viewer_key'], 'uniq_advus_run_date_content_viewer');
                $table->index(['run_id', 'metric_date', 'content_type', 'content_id'], 'idx_advus_run_date_content');
            });
        }

        if (! Schema::hasTable('analytics_retention_viewer_reach_staging')) {
            Schema::create('analytics_retention_viewer_reach_staging', function (Blueprint $table): void {
                $table->uuid('run_id');
                $table->date('metric_date');
                $table->string('content_type', 32);
                $table->string('content_id', 64);
                $table->string('media_version', 40)->default('v1');
                $table->unsignedSmallInteger('bucket_index');
                $table->string('viewer_key', 120);
                $table->timestamp('created_at')->useCurrent();
                $table->unique(['run_id', 'metric_date', 'content_type', 'content_id', 'media_version', 'bucket_index', 'viewer_key'], 'uniq_arvrs_run_date_content_ver_bucket_viewer');
            });
        }

        if (! Schema::hasTable('analytics_backfill_processed_events_staging')) {
            Schema::create('analytics_backfill_processed_events_staging', function (Blueprint $table): void {
                $table->uuid('run_id');
                $table->char('event_id', 36);
                $table->timestamp('created_at')->useCurrent();
                $table->unique(['run_id', 'event_id'], 'uniq_abpes_run_event');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('analytics_aggregation_runs')
            && Schema::hasColumn('analytics_aggregation_runs', 'processing_phase')
            && DB::table('analytics_aggregation_runs')->whereNotNull('processing_phase')->exists()) {
            throw new \RuntimeException('analytics_aggregation_runs staged cursor metadata exists; retain tables/columns and roll back application code only.');
        }

        Schema::dropIfExists('analytics_backfill_processed_events_staging');
        Schema::dropIfExists('analytics_retention_viewer_reach_staging');
        Schema::dropIfExists('analytics_daily_viewer_uniques_staging');
        Schema::dropIfExists('analytics_backfill_session_snapshots');
        Schema::dropIfExists('analytics_session_rollups_staging');

        if (Schema::hasTable('analytics_aggregation_runs')) {
            Schema::table('analytics_aggregation_runs', function (Blueprint $table): void {
                foreach ([
                    'policy_version',
                    'non_session_last_event_id',
                    'non_session_last_event_at',
                    'current_group_session_id',
                    'processing_phase',
                    'input_cutoff_at',
                    'to_date',
                    'from_date',
                ] as $col) {
                    if (Schema::hasColumn('analytics_aggregation_runs', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
