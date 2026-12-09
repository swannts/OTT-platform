<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('analytics_session_rollups')) {
            Schema::table('analytics_session_rollups', function (Blueprint $table): void {
                if (! Schema::hasColumn('analytics_session_rollups', 'paused_seconds')) {
                    $table->unsignedInteger('paused_seconds')->default(0)->after('rewatch_seconds');
                }
                if (! Schema::hasColumn('analytics_session_rollups', 'buffering_seconds')) {
                    $table->unsignedInteger('buffering_seconds')->default(0)->after('paused_seconds');
                }
                if (! Schema::hasColumn('analytics_session_rollups', 'last_playback_speed')) {
                    $table->decimal('last_playback_speed', 4, 2)->default(1.00)->after('buffering_seconds');
                }
                if (! Schema::hasColumn('analytics_session_rollups', 'paused_started_at')) {
                    $table->timestamp('paused_started_at')->nullable()->after('is_paused');
                }
                if (! Schema::hasColumn('analytics_session_rollups', 'buffering_started_at')) {
                    $table->timestamp('buffering_started_at')->nullable()->after('is_buffering');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('analytics_session_rollups')) {
            Schema::table('analytics_session_rollups', function (Blueprint $table): void {
                foreach (['paused_seconds', 'buffering_seconds', 'last_playback_speed', 'paused_started_at', 'buffering_started_at'] as $col) {
                    if (Schema::hasColumn('analytics_session_rollups', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
