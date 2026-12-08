<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('admin_access_reviews')) return;

        Schema::table('admin_access_reviews', function (Blueprint $table): void {
            if (! Schema::hasColumn('admin_access_reviews', 'access_snapshot')) $table->json('access_snapshot')->nullable();
            if (! Schema::hasColumn('admin_access_reviews', 'snapshot_hash')) $table->char('snapshot_hash', 64)->nullable();
            if (! Schema::hasColumn('admin_access_reviews', 'snapshot_role_count')) $table->unsignedSmallInteger('snapshot_role_count')->nullable();
            if (! Schema::hasColumn('admin_access_reviews', 'snapshot_permission_count')) $table->unsignedSmallInteger('snapshot_permission_count')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('admin_access_reviews')) return;

        if (Schema::hasColumn('admin_access_reviews', 'access_snapshot')
            && DB::table('admin_access_reviews')->whereNotNull('access_snapshot')->exists()) {
            throw new RuntimeException('Access review snapshots exist; preserve the review evidence and roll back application code only.');
        }

        Schema::table('admin_access_reviews', function (Blueprint $table): void {
            foreach (['access_snapshot', 'snapshot_hash', 'snapshot_role_count', 'snapshot_permission_count'] as $column) {
                if (Schema::hasColumn('admin_access_reviews', $column)) $table->dropColumn($column);
            }
        });
    }
};
