<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_automation_rules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 120);
            $table->string('trigger_type', 64);
            $table->string('action_type', 64);
            $table->string('breach_kind', 24);
            $table->string('status', 16)->default('draft')->index();
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->text('change_reason');
            $table->timestamps();
            $table->index(['trigger_type', 'status'], 'automation_rules_trigger_status_idx');
        });

        Schema::create('admin_automation_rule_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('rule_id')->constrained('admin_automation_rules')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('name', 120);
            $table->string('trigger_type', 64);
            $table->string('action_type', 64);
            $table->string('breach_kind', 24);
            $table->string('status', 16);
            $table->foreignId('changed_by')->constrained('users')->restrictOnDelete();
            $table->text('change_reason');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['rule_id', 'version'], 'automation_rule_version_unique');
        });

        Schema::create('admin_automation_executions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('rule_id')->constrained('admin_automation_rules')->restrictOnDelete();
            $table->unsignedInteger('rule_version');
            $table->string('idempotency_key', 64);
            $table->string('source_type', 24);
            $table->string('source_id', 36);
            $table->string('event_type', 24);
            $table->string('status', 16)->default('pending')->index();
            $table->json('context');
            $table->unsignedTinyInteger('attempt_count')->default(0);
            $table->text('failure_reason')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['rule_id', 'idempotency_key'], 'automation_execution_idempotency_unique');
            $table->index(['rule_id', 'created_at'], 'automation_execution_rule_created_idx');
            $table->index(['rule_id', 'source_type', 'source_id', 'event_type'], 'automation_execution_source_event_idx');
        });
    }

    public function down(): void
    {
        foreach (['admin_automation_executions', 'admin_automation_rule_versions', 'admin_automation_rules'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Automation rules or execution history exist; preserve the operational history.');
            }
        }

        Schema::dropIfExists('admin_automation_executions');
        Schema::dropIfExists('admin_automation_rule_versions');
        Schema::dropIfExists('admin_automation_rules');
    }
};
