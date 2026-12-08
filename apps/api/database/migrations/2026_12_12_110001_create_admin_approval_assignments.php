<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_approval_assignments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('domain', 32);
            $table->string('subject_id', 64);
            $table->foreignId('assigned_to')->constrained('users')->restrictOnDelete();
            $table->foreignId('assigned_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['domain', 'subject_id'], 'admin_approval_assignment_subject_uq');
            $table->index(['assigned_to', 'domain'], 'admin_approval_assignment_reviewer_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_approval_assignments') && DB::table('admin_approval_assignments')->exists()) {
            throw new RuntimeException('Approval assignments exist; preserve the assignments and roll back application code only.');
        }

        Schema::dropIfExists('admin_approval_assignments');
    }
};
