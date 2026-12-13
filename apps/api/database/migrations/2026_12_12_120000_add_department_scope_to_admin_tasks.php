<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('admin_tasks', 'department_id')) {
            Schema::table('admin_tasks', function (Blueprint $table): void {
                $table->foreignUuid('department_id')->nullable()->after('assigned_to')->constrained('admin_departments')->nullOnDelete();
                $table->index(['department_id', 'status', 'due_at'], 'admin_tasks_department_state_due_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('admin_tasks', 'department_id') && DB::table('admin_tasks')->whereNotNull('department_id')->exists()) {
            throw new RuntimeException('Department-scoped task history exists; preserve it and roll back application code only.');
        }

        if (Schema::hasColumn('admin_tasks', 'department_id')) {
            Schema::table('admin_tasks', function (Blueprint $table): void {
                // MySQL may use the composite index to satisfy this foreign key,
                // so remove the constraint before dropping its supporting index.
                $table->dropForeign(['department_id']);
                $table->dropIndex('admin_tasks_department_state_due_idx');
                $table->dropColumn('department_id');
            });
        }
    }
};
