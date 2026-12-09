<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('subscription_adjustments')) {
            Schema::create('subscription_adjustments', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->unsignedBigInteger('user_id')->index();
                $table->unsignedBigInteger('subscription_id')->nullable()->index();
                $table->unsignedBigInteger('plan_id')->nullable();
                $table->string('adjustment_type', 32);
                $table->unsignedInteger('days')->default(0);
                $table->string('reason', 500);
                $table->string('status', 24)->default('pending_approval');
                $table->unsignedBigInteger('submitted_by');
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamp('applied_at')->nullable();
                $table->string('review_note', 500)->nullable();
                $table->uuid('idempotency_key')->unique();
                $table->timestamps();
                $table->index(['status', 'created_at']);
            });
        }

        if (! Schema::hasTable('support_ticket_surveys')) {
            Schema::create('support_ticket_surveys', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->unsignedBigInteger('ticket_id')->unique();
                $table->unsignedTinyInteger('rating');
                $table->string('feedback', 1000)->nullable();
                $table->timestamp('submitted_at');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('admin_temporary_permissions')) {
            Schema::create('admin_temporary_permissions', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->unsignedBigInteger('grantee_id')->index();
                $table->string('permission', 120);
                $table->string('department_scope', 64)->nullable();
                $table->timestamp('expires_at')->index();
                $table->string('reason', 500);
                $table->string('status', 24)->default('pending_approval');
                $table->unsignedBigInteger('requested_by');
                $table->unsignedBigInteger('approved_by')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->timestamp('revoked_at')->nullable();
                $table->timestamps();
                $table->index(['grantee_id', 'status', 'expires_at']);
            });
        }

        if (! Schema::hasTable('admin_approval_delegations')) {
            Schema::create('admin_approval_delegations', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->unsignedBigInteger('delegator_id')->index();
                $table->unsignedBigInteger('delegate_id')->index();
                $table->string('domain', 64);
                $table->timestamp('starts_at');
                $table->timestamp('expires_at')->index();
                $table->string('reason', 500);
                $table->string('status', 24)->default('active');
                $table->timestamp('revoked_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('admin_access_reviews')) {
            Schema::create('admin_access_reviews', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->unsignedBigInteger('subject_staff_id')->index();
                $table->string('decision', 24);
                $table->string('notes', 500);
                $table->unsignedBigInteger('reviewed_by');
                $table->timestamp('reviewed_at');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('admin_security_cases')) {
            Schema::create('admin_security_cases', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('case_type', 32);
                $table->string('severity', 16)->default('medium');
                $table->string('status', 24)->default('open');
                $table->unsignedBigInteger('subject_user_id')->nullable()->index();
                $table->unsignedBigInteger('assigned_to')->nullable()->index();
                $table->string('summary', 500);
                $table->string('resolution_note', 1000)->nullable();
                $table->unsignedBigInteger('opened_by');
                $table->unsignedBigInteger('resolved_by')->nullable();
                $table->timestamp('resolved_at')->nullable();
                $table->timestamps();
                $table->index(['status', 'severity']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_security_cases');
        Schema::dropIfExists('admin_access_reviews');
        Schema::dropIfExists('admin_approval_delegations');
        Schema::dropIfExists('admin_temporary_permissions');
        Schema::dropIfExists('support_ticket_surveys');
        Schema::dropIfExists('subscription_adjustments');
    }
};
