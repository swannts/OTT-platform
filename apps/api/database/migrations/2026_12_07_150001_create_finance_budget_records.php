<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_budget_scopes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->char('period', 7);
            $table->string('category', 40);
            $table->char('currency', 3);
            $table->unsignedInteger('next_revision')->default(1);
            $table->timestamps();
            $table->unique(['period', 'category', 'currency']);
        });

        Schema::create('finance_budget_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('scope_id')->constrained('finance_budget_scopes')->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->unsignedBigInteger('amount_minor');
            $table->string('status', 24)->default('pending_approval')->index();
            $table->text('submission_reason');
            $table->uuid('idempotency_key')->unique();
            $table->char('request_hash', 64);
            $table->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->timestamps();
            $table->unique(['scope_id', 'revision']);
            $table->index(['status', 'scope_id']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('finance_budget_versions') && DB::table('finance_budget_versions')->exists()) {
            throw new RuntimeException('Finance budget history exists; preserve approved allocation and review provenance.');
        }

        Schema::dropIfExists('finance_budget_versions');
        Schema::dropIfExists('finance_budget_scopes');
    }
};
