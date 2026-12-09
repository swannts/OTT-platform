<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('analytics_session_rollups') && ! Schema::hasColumn('analytics_session_rollups', 'last_lifecycle_at')) {
            Schema::table('analytics_session_rollups', function (Blueprint $table): void {
                $table->timestamp('last_lifecycle_at')->nullable()->after('last_heartbeat_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('analytics_session_rollups') && Schema::hasColumn('analytics_session_rollups', 'last_lifecycle_at')) {
            Schema::table('analytics_session_rollups', fn (Blueprint $table) => $table->dropColumn('last_lifecycle_at'));
        }
    }
};
