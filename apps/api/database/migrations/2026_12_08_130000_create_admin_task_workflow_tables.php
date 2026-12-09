<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_tasks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('title', 160);
            $table->text('description')->nullable();
            $table->string('status', 24)->default('open');
            $table->string('priority', 16)->default('normal');
            $table->timestamp('due_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index('title', 'admin_tasks_title_idx');
            $table->index(['assigned_to', 'status', 'due_at'], 'admin_tasks_assignee_state_due_idx');
            $table->index(['created_by', 'status', 'created_at'], 'admin_tasks_creator_state_created_idx');
        });

        Schema::create('admin_task_comments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('task_id')->constrained('admin_tasks')->restrictOnDelete();
            $table->foreignId('author_id')->constrained('users')->restrictOnDelete();
            $table->text('body');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['task_id', 'created_at'], 'admin_task_comments_task_created_idx');
        });

        Schema::create('admin_task_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('task_id')->constrained('admin_tasks')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('event_type', 32);
            $table->json('before_values')->nullable();
            $table->json('after_values')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['task_id', 'created_at'], 'admin_task_events_task_created_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_tasks') && DB::table('admin_tasks')->exists()) {
            throw new RuntimeException('Administrative task history exists; preserve the task, comment, and event records.');
        }

        Schema::dropIfExists('admin_task_events');
        Schema::dropIfExists('admin_task_comments');
        Schema::dropIfExists('admin_tasks');
    }
};
