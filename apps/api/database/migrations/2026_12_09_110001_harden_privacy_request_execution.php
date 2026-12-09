<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('admin_privacy_requests')) {
            Schema::table('admin_privacy_requests', function (Blueprint $table): void {
                if (! Schema::hasColumn('admin_privacy_requests', 'execution_status')) {
                    $table->string('execution_status', 24)->default('pending')->after('executed_at');
                }
                if (! Schema::hasColumn('admin_privacy_requests', 'execution_error')) {
                    $table->text('execution_error')->nullable()->after('execution_status');
                }
                if (! Schema::hasColumn('admin_privacy_requests', 'export_expires_at')) {
                    $table->timestamp('export_expires_at')->nullable()->after('export_path');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_privacy_requests')) {
            Schema::table('admin_privacy_requests', function (Blueprint $table): void {
                foreach (['export_expires_at', 'execution_error', 'execution_status'] as $column) {
                    if (Schema::hasColumn('admin_privacy_requests', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
