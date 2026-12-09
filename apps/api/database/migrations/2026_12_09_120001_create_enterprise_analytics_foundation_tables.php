<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('analytics_events')) {
            Schema::create('analytics_events', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('event_id')->unique();
                $table->string('schema_version', 16)->default('1.0');
                $table->string('event_category', 32);
                $table->string('event_type', 48);
                $table->timestamp('occurred_at');
                $table->timestamp('received_at');
                $table->string('app_id', 32)->default('web');
                $table->string('app_version', 32)->nullable();
                $table->string('viewer_key', 128);
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->unsignedBigInteger('profile_id')->nullable();
                $table->uuid('playback_session_id')->nullable();
                $table->string('content_type', 24)->nullable();
                $table->unsignedBigInteger('content_id')->nullable();
                $table->string('media_version', 64)->nullable();
                $table->string('device_class', 32)->nullable();
                $table->string('os_name', 32)->nullable();
                $table->string('browser_name', 32)->nullable();
                $table->string('country_code', 8)->nullable();
                $table->string('division_name', 64)->nullable();
                $table->string('search_query', 160)->nullable();
                $table->unsignedInteger('search_results_count')->nullable();
                $table->unsignedInteger('position_seconds')->nullable();
                $table->unsignedInteger('watched_seconds')->nullable();
                $table->unsignedInteger('buffer_ms')->nullable();
                $table->unsignedInteger('bitrate_kbps')->nullable();
                $table->string('resolution', 24)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamp('processed_at')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index(['event_category', 'event_type', 'occurred_at'], 'ae_cat_type_occ_idx');
                $table->index(['content_type', 'content_id', 'occurred_at'], 'ae_content_occ_idx');
                $table->index(['playback_session_id', 'occurred_at'], 'ae_session_occ_idx');
                $table->index(['processed_at', 'occurred_at'], 'ae_processed_occ_idx');
            });
        }

        if (! Schema::hasTable('analytics_content_daily')) {
            Schema::create('analytics_content_daily', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->date('metric_date');
                $table->string('content_type', 24);
                $table->unsignedBigInteger('content_id');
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
                $table->unsignedBigInteger('ppv_conversions')->default(0);
                $table->unsignedBigInteger('subscription_conversions')->default(0);
                $table->timestamps();
                $table->unique(['metric_date', 'content_type', 'content_id'], 'acd_date_content_unique');
            });
        }

        if (! Schema::hasTable('analytics_content_retention')) {
            Schema::create('analytics_content_retention', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('content_type', 24);
                $table->unsignedBigInteger('content_id');
                $table->string('media_version', 64)->default('v1');
                $table->unsignedSmallInteger('bucket_index');
                $table->unsignedInteger('bucket_start_sec');
                $table->unsignedInteger('bucket_end_sec');
                $table->unsignedBigInteger('viewers_reached')->default(0);
                $table->unsignedBigInteger('watch_seconds')->default(0);
                $table->unsignedBigInteger('replay_count')->default(0);
                $table->unsignedBigInteger('seek_forward_count')->default(0);
                $table->unsignedBigInteger('seek_backward_count')->default(0);
                $table->unsignedBigInteger('abandonment_count')->default(0);
                $table->timestamp('updated_at')->nullable();
                $table->unique(['content_type', 'content_id', 'media_version', 'bucket_index'], 'acr_content_ver_bucket_unique');
            });
        }

        if (! Schema::hasTable('analytics_content_cost_allocations')) {
            Schema::create('analytics_content_cost_allocations', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('period', 7);
                $table->string('content_type', 24);
                $table->unsignedBigInteger('content_id');
                $table->string('cost_category', 32);
                $table->unsignedBigInteger('amount_minor');
                $table->string('currency', 8)->default('BDT');
                $table->string('source_ref', 120)->nullable();
                $table->string('notes', 500)->nullable();
                $table->unsignedBigInteger('created_by');
                $table->timestamps();
                $table->index(['period', 'content_type', 'content_id'], 'acca_period_content_idx');
            });
        }

        if (! Schema::hasTable('analytics_attribution_policies')) {
            Schema::create('analytics_attribution_policies', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('policy_key', 64)->unique();
                $table->string('method', 32);
                $table->boolean('is_active')->default(false);
                $table->json('config')->nullable();
                $table->unsignedInteger('version')->default(1);
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('analytics_metric_definitions')) {
            Schema::create('analytics_metric_definitions', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('metric_key', 64)->unique();
                $table->string('display_name', 120);
                $table->string('module', 64);
                $table->text('definition');
                $table->string('formula', 500);
                $table->string('numerator', 255);
                $table->string('denominator', 255);
                $table->string('unit', 32);
                $table->string('data_source', 255);
                $table->string('aggregation_method', 64);
                $table->string('timezone_semantics', 64)->default('UTC stored / Asia/Dhaka reporting');
                $table->unsignedInteger('min_sample_size')->default(1);
                $table->unsignedInteger('freshness_sla_minutes')->default(60);
                $table->string('permission_name', 120);
                $table->string('classification', 24)->default('measured');
                $table->unsignedInteger('version')->default(1);
                $table->date('effective_date');
                $table->text('limitations')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('analytics_dashboard_views')) {
            Schema::create('analytics_dashboard_views', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('name', 120);
                $table->string('scope', 24)->default('personal');
                $table->uuid('department_id')->nullable()->index();
                $table->unsignedBigInteger('owner_id')->index();
                $table->json('widgets');
                $table->json('filters')->nullable();
                $table->boolean('is_default')->default(false);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('analytics_alert_rules')) {
            Schema::create('analytics_alert_rules', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('name', 120);
                $table->string('metric_key', 64)->index();
                $table->string('operator', 8)->default('gte');
                $table->bigInteger('warning_threshold');
                $table->bigInteger('critical_threshold');
                $table->unsignedInteger('window_minutes')->default(60);
                $table->unsignedInteger('min_sample_size')->default(10);
                $table->unsignedInteger('cooldown_minutes')->default(60);
                $table->uuid('department_id')->nullable();
                $table->string('severity', 16)->default('warning');
                $table->boolean('is_active')->default(true);
                $table->unsignedBigInteger('created_by');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('analytics_alert_events')) {
            Schema::create('analytics_alert_events', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('rule_id')->index();
                $table->string('severity', 16);
                $table->string('metric_key', 64);
                $table->bigInteger('observed_value');
                $table->bigInteger('threshold_value');
                $table->string('status', 24)->default('open')->index();
                $table->unsignedBigInteger('acknowledged_by')->nullable();
                $table->timestamp('acknowledged_at')->nullable();
                $table->unsignedBigInteger('resolved_by')->nullable();
                $table->timestamp('resolved_at')->nullable();
                $table->unsignedBigInteger('incident_id')->nullable();
                $table->json('context')->nullable();
                $table->timestamp('triggered_at');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('analytics_aggregation_runs')) {
            Schema::create('analytics_aggregation_runs', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('job_name', 64)->index();
                $table->timestamp('window_start');
                $table->timestamp('window_end');
                $table->string('status', 24)->default('running');
                $table->unsignedBigInteger('events_processed')->default(0);
                $table->text('error_message')->nullable();
                $table->timestamp('started_at');
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('analytics_aggregation_runs');
        Schema::dropIfExists('analytics_alert_events');
        Schema::dropIfExists('analytics_alert_rules');
        Schema::dropIfExists('analytics_dashboard_views');
        Schema::dropIfExists('analytics_metric_definitions');
        Schema::dropIfExists('analytics_attribution_policies');
        Schema::dropIfExists('analytics_content_cost_allocations');
        Schema::dropIfExists('analytics_content_retention');
        Schema::dropIfExists('analytics_content_daily');
        Schema::dropIfExists('analytics_events');
    }
};
