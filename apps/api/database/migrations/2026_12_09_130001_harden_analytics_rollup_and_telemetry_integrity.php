<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('analytics_session_rollups')) {
            Schema::create('analytics_session_rollups', function (Blueprint $table): void {
                $table->id();
                $table->string('playback_session_id', 100)->unique('uniq_asr_session');
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('viewer_key', 120)->index();
                $table->string('content_type', 40);
                $table->unsignedBigInteger('content_id');
                $table->string('media_version', 40)->default('v1');
                $table->unsignedInteger('accumulated_watched_seconds')->default(0);
                $table->boolean('qualified_counted')->default(false);
                $table->unsignedInteger('last_position_seconds')->default(0);
                $table->unsignedInteger('max_position_seconds')->default(0);
                $table->json('watched_intervals')->nullable();
                $table->boolean('is_paused')->default(false);
                $table->boolean('is_buffering')->default(false);
                $table->boolean('completed')->default(false);
                $table->boolean('abandoned')->default(false);
                $table->timestamp('last_heartbeat_at')->nullable();
                $table->timestamps();

                $table->index(['content_type', 'content_id', 'media_version'], 'idx_asr_content_ver');
            });
        }

        if (! Schema::hasTable('analytics_daily_viewer_uniques')) {
            Schema::create('analytics_daily_viewer_uniques', function (Blueprint $table): void {
                $table->id();
                $table->date('metric_date');
                $table->string('content_type', 40);
                $table->unsignedBigInteger('content_id');
                $table->string('viewer_key', 120);
                $table->boolean('is_authenticated')->default(false);
                $table->timestamp('created_at')->useCurrent();

                $table->unique(['metric_date', 'content_type', 'content_id', 'viewer_key'], 'uniq_advu_date_content_viewer');
                $table->index(['metric_date', 'viewer_key'], 'idx_advu_date_viewer');
                $table->index(['content_type', 'content_id', 'metric_date'], 'idx_advu_content_date');
            });
        }

        if (! Schema::hasTable('analytics_retention_viewer_reach')) {
            Schema::create('analytics_retention_viewer_reach', function (Blueprint $table): void {
                $table->id();
                $table->date('metric_date');
                $table->string('content_type', 40);
                $table->unsignedBigInteger('content_id');
                $table->string('media_version', 40)->default('v1');
                $table->unsignedSmallInteger('bucket_index');
                $table->string('viewer_key', 120);
                $table->timestamp('created_at')->useCurrent();

                $table->unique(['content_type', 'content_id', 'media_version', 'bucket_index', 'viewer_key'], 'uniq_arvr_content_ver_bucket_viewer');
                $table->index(['content_type', 'content_id', 'media_version', 'metric_date'], 'idx_arvr_content_ver_date');
            });
        }

        Schema::table('analytics_events', function (Blueprint $table): void {
            if (! Schema::hasColumn('analytics_events', 'claim_token')) {
                $table->string('claim_token', 64)->nullable()->after('processed_at')->index('idx_ae_claim_token');
            }
            if (! Schema::hasColumn('analytics_events', 'claimed_at')) {
                $table->timestamp('claimed_at')->nullable()->after('claim_token');
            }
            if (! Schema::hasColumn('analytics_events', 'is_server_verified')) {
                $table->boolean('is_server_verified')->default(false)->after('claimed_at');
            }
            if (! Schema::hasColumn('analytics_events', 'telemetry_source')) {
                $table->string('telemetry_source', 32)->default('client')->after('is_server_verified');
            }
        });

        Schema::table('analytics_aggregation_runs', function (Blueprint $table): void {
            if (! Schema::hasColumn('analytics_aggregation_runs', 'checkpoint_cursor')) {
                $table->unsignedBigInteger('checkpoint_cursor')->nullable()->after('events_processed');
            }
            if (! Schema::hasColumn('analytics_aggregation_runs', 'lock_owner')) {
                $table->string('lock_owner', 64)->nullable()->after('checkpoint_cursor');
            }
        });

        Schema::table('analytics_alert_rules', function (Blueprint $table): void {
            if (! Schema::hasColumn('analytics_alert_rules', 'last_evaluated_at')) {
                $table->timestamp('last_evaluated_at')->nullable()->after('is_active');
            }
        });

        Schema::table('analytics_alert_events', function (Blueprint $table): void {
            if (! Schema::hasColumn('analytics_alert_events', 'dedupe_key')) {
                $table->string('dedupe_key', 128)->nullable()->after('rule_id')->index('idx_aae_dedupe_key');
            }
        });
    }

    public function down(): void
    {
        Schema::table('analytics_alert_events', function (Blueprint $table): void {
            if (Schema::hasColumn('analytics_alert_events', 'dedupe_key')) {
                $table->dropIndex('idx_aae_dedupe_key');
                $table->dropColumn('dedupe_key');
            }
        });

        Schema::table('analytics_alert_rules', function (Blueprint $table): void {
            if (Schema::hasColumn('analytics_alert_rules', 'last_evaluated_at')) {
                $table->dropColumn('last_evaluated_at');
            }
        });

        Schema::table('analytics_aggregation_runs', function (Blueprint $table): void {
            foreach (['checkpoint_cursor', 'lock_owner'] as $col) {
                if (Schema::hasColumn('analytics_aggregation_runs', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('analytics_events', function (Blueprint $table): void {
            if (Schema::hasColumn('analytics_events', 'claim_token')) {
                $table->dropIndex('idx_ae_claim_token');
            }
            foreach (['claim_token', 'claimed_at', 'is_server_verified', 'telemetry_source'] as $col) {
                if (Schema::hasColumn('analytics_events', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::dropIfExists('analytics_retention_viewer_reach');
        Schema::dropIfExists('analytics_daily_viewer_uniques');
        Schema::dropIfExists('analytics_session_rollups');
    }
};
