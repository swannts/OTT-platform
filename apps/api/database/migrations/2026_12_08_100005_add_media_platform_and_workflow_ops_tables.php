<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('media_transcode_profiles')) {
            Schema::create('media_transcode_profiles', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('name', 120)->unique();
                $table->json('heights');
                $table->string('video_codec', 32)->default('h264');
                $table->unsignedInteger('audio_bitrate_kbps')->default(128);
                $table->boolean('is_default')->default(false);
                $table->boolean('is_active')->default(true);
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('operations_alert_thresholds')) {
            Schema::create('operations_alert_thresholds', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('metric_key', 64)->unique();
                $table->unsignedInteger('warning_threshold');
                $table->unsignedInteger('critical_threshold');
                $table->boolean('is_active')->default(true);
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('platform_feature_flags')) {
            Schema::create('platform_feature_flags', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('flag_key', 64)->unique();
                $table->string('description', 255)->nullable();
                $table->boolean('is_enabled')->default(false);
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('platform_translation_overrides')) {
            Schema::create('platform_translation_overrides', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('locale', 8);
                $table->string('translation_key', 120);
                $table->text('translation_value');
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->unique(['locale', 'translation_key']);
            });
        }

        if (! Schema::hasTable('admin_approval_policies')) {
            Schema::create('admin_approval_policies', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('domain', 64)->unique();
                $table->unsignedInteger('default_sla_hours')->default(24);
                $table->string('escalation_role', 64)->nullable();
                $table->boolean('is_active')->default(true);
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('admin_recurring_tasks')) {
            Schema::create('admin_recurring_tasks', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('title', 191);
                $table->string('cadence', 24);
                $table->string('priority', 16)->default('medium');
                $table->unsignedBigInteger('assigned_to')->nullable();
                $table->timestamp('next_run_at');
                $table->boolean('is_active')->default(true);
                $table->unsignedBigInteger('created_by');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_recurring_tasks');
        Schema::dropIfExists('admin_approval_policies');
        Schema::dropIfExists('platform_translation_overrides');
        Schema::dropIfExists('platform_feature_flags');
        Schema::dropIfExists('operations_alert_thresholds');
        Schema::dropIfExists('media_transcode_profiles');
    }
};
