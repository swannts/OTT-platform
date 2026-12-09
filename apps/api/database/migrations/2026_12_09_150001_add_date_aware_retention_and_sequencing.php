<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('analytics_content_retention_daily')) {
            Schema::create('analytics_content_retention_daily', function (Blueprint $table): void {
                $table->char('id', 36)->primary();
                $table->date('metric_date');
                $table->string('content_type', 24);
                $table->string('content_id', 64);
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
                $table->timestamps();

                $table->unique(
                    ['metric_date', 'content_type', 'content_id', 'media_version', 'bucket_index'],
                    'uniq_acrd_date_content_ver_bucket'
                );
                $table->index(['content_type', 'content_id', 'media_version', 'metric_date'], 'idx_acrd_content_ver_date');
            });
        }

        if (Schema::hasTable('analytics_session_rollups')) {
            Schema::table('analytics_session_rollups', function (Blueprint $table): void {
                if (! Schema::hasColumn('analytics_session_rollups', 'last_sequence')) {
                    $table->unsignedBigInteger('last_sequence')->default(0)->after('last_position_seconds');
                }
                if (! Schema::hasColumn('analytics_session_rollups', 'content_duration_seconds')) {
                    $table->unsignedInteger('content_duration_seconds')->nullable()->after('media_version');
                }
                if (! Schema::hasColumn('analytics_session_rollups', 'end_reached')) {
                    $table->boolean('end_reached')->default(false)->after('completed');
                }
                if (! Schema::hasColumn('analytics_session_rollups', 'first_started_at')) {
                    $table->timestamp('first_started_at')->nullable()->after('last_heartbeat_at');
                }
            });
        }

        if (Schema::hasTable('analytics_events')) {
            Schema::table('analytics_events', function (Blueprint $table): void {
                if (! Schema::hasColumn('analytics_events', 'sequence_number')) {
                    $table->unsignedBigInteger('sequence_number')->nullable()->after('position_seconds');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('analytics_events') && Schema::hasColumn('analytics_events', 'sequence_number')) {
            Schema::table('analytics_events', fn (Blueprint $table) => $table->dropColumn('sequence_number'));
        }

        if (Schema::hasTable('analytics_session_rollups')) {
            Schema::table('analytics_session_rollups', function (Blueprint $table): void {
                foreach (['last_sequence', 'content_duration_seconds', 'end_reached', 'first_started_at'] as $col) {
                    if (Schema::hasColumn('analytics_session_rollups', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        Schema::dropIfExists('analytics_content_retention_daily');
    }
};
