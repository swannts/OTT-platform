<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('media_assets')) {
            return;
        }

        Schema::table('media_assets', function (Blueprint $table): void {
            if (! Schema::hasColumn('media_assets', 'drm_required')) {
                $table->boolean('drm_required')->nullable()->default(null)->after('status');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('media_assets')) {
            return;
        }

        Schema::table('media_assets', function (Blueprint $table): void {
            if (Schema::hasColumn('media_assets', 'drm_required')) {
                $table->dropColumn('drm_required');
            }
        });
    }
};
