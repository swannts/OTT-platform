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
            $table->index(['status', 'due_at', 'assigned_to', 'created_by'], 'admin_tasks_escalation_due_idx');
        });

        Schema::create('admin_task_escalations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('task_id')->constrained('admin_tasks')->restrictOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('assigned_to')->constrained('users')->restrictOnDelete();
            $table->timestamp('due_at');
            $table->char('idempotency_key', 64)->unique('admin_task_escalations_idempotency_uq');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['task_id', 'created_at'], 'admin_task_escalations_task_created_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_task_escalations') && DB::table('admin_task_escalations')->exists()) {
            throw new RuntimeException('Task escalation history exists; preserve it and roll back application code only.');
        }

        Schema::table('admin_tasks', function (Blueprint $table): void {
            $table->dropIndex('admin_tasks_escalation_due_idx');
        });
        Schema::dropIfExists('admin_task_escalations');
    }
};
