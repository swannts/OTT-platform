<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('playback_sessions')) {
            return;
        }

        Schema::table('playback_sessions', function (Blueprint $table): void {
            $table->index(['created_at', 'user_id'], 'playback_sessions_created_viewer_idx');
            $table->index(['ended_at', 'expires_at'], 'playback_sessions_live_lease_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('playback_sessions')) {
            return;
        }

        Schema::table('playback_sessions', function (Blueprint $table): void {
            $table->dropIndex('playback_sessions_created_viewer_idx');
            $table->dropIndex('playback_sessions_live_lease_idx');
        });
    }
};
