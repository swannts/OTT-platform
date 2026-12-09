<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_tasks', function (Blueprint $table): void {
            if (! Schema::hasColumn('admin_tasks', 'reminder_at')) {
                $table->timestamp('reminder_at')->nullable()->after('due_at');
            }
            if (! Schema::hasColumn('admin_tasks', 'reminder_sent_at')) {
                $table->timestamp('reminder_sent_at')->nullable()->after('reminder_at');
            }
            $table->index(['status', 'reminder_at', 'reminder_sent_at'], 'admin_tasks_reminder_due_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_tasks') && Schema::hasColumn('admin_tasks', 'reminder_at')
            && (DB::table('admin_tasks')->whereNotNull('reminder_at')->exists()
                || (Schema::hasColumn('admin_tasks', 'reminder_sent_at') && DB::table('admin_tasks')->whereNotNull('reminder_sent_at')->exists()))) {
            throw new RuntimeException('Task reminder delivery history exists; preserve it and roll back application code only.');
        }

        Schema::table('admin_tasks', function (Blueprint $table): void {
            if (Schema::hasColumn('admin_tasks', 'reminder_sent_at')) {
                $table->dropIndex('admin_tasks_reminder_due_idx');
                $table->dropColumn(['reminder_at', 'reminder_sent_at']);
            } elseif (Schema::hasColumn('admin_tasks', 'reminder_at')) {
                $table->dropColumn('reminder_at');
            }
        });
    }
};
