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
            if (! Schema::hasColumn('media_assets', 'purging_at')) {
                $table->timestamp('purging_at')->nullable()->index()->after('archived_at');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('media_assets')) {
            return;
        }

        Schema::table('media_assets', function (Blueprint $table): void {
            if (Schema::hasColumn('media_assets', 'purging_at')) {
                $table->dropIndex(['purging_at']);
                $table->dropColumn('purging_at');
            }
        });
    }
};
