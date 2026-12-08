<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('admin_approval_escalations')) return;

        Schema::create('admin_approval_escalations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('domain', 32);
            $table->string('subject_id', 64);
            $table->timestamp('submitted_at');
            $table->timestamp('due_at');
            $table->string('escalation_role', 64);
            $table->string('status', 32);
            $table->unsignedInteger('recipient_count')->default(0);
            $table->timestamp('created_at');
            $table->unique(['domain', 'subject_id', 'due_at', 'escalation_role'], 'admin_approval_escalation_subject_due_role_uq');
            $table->index(['domain', 'created_at'], 'admin_approval_escalation_domain_created_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_approval_escalations') && DB::table('admin_approval_escalations')->exists()) {
            throw new RuntimeException('Approval escalation history exists; preserve it and roll back application code only.');
        }

        Schema::dropIfExists('admin_approval_escalations');
    }
};
