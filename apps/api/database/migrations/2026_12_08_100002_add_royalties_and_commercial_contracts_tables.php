<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('royalty_rules')) {
            Schema::create('royalty_rules', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('partner_id');
                $table->string('content_type', 32)->nullable();
                $table->unsignedBigInteger('content_id')->nullable();
                $table->unsignedInteger('rule_version')->default(1);
                $table->string('licensing_model', 32);
                $table->unsignedInteger('percentage_bps')->nullable();
                $table->unsignedBigInteger('fixed_fee_minor')->default(0);
                $table->unsignedBigInteger('minimum_guarantee_minor')->default(0);
                $table->string('currency', 8)->default('BDT');
                $table->string('allocation_rule', 64)->default('contract_explicit');
                $table->date('effective_from');
                $table->date('effective_to')->nullable();
                $table->string('status', 24)->default('draft');
                $table->unsignedBigInteger('created_by');
                $table->unsignedBigInteger('approved_by')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->timestamps();
                $table->index(['partner_id', 'status']);
            });
        }

        if (! Schema::hasTable('royalty_statements')) {
            Schema::create('royalty_statements', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('partner_id');
                $table->uuid('rule_id');
                $table->unsignedInteger('rule_version');
                $table->string('period', 7);
                $table->string('currency', 8)->default('BDT');
                $table->unsignedBigInteger('eligible_revenue_minor')->default(0);
                $table->unsignedBigInteger('deductions_minor')->default(0);
                $table->unsignedBigInteger('calculated_royalty_minor')->default(0);
                $table->bigInteger('adjustments_minor')->default(0);
                $table->unsignedBigInteger('net_payable_minor')->default(0);
                $table->json('calculation_inputs')->nullable();
                $table->string('inputs_hash', 64);
                $table->string('status', 24)->default('draft');
                $table->unsignedBigInteger('generated_by');
                $table->unsignedBigInteger('approved_by')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->timestamp('settled_at')->nullable();
                $table->string('settlement_reference', 120)->nullable();
                $table->timestamps();
                $table->unique(['partner_id', 'rule_id', 'period']);
                $table->index(['period', 'status']);
            });
        }

        if (! Schema::hasTable('royalty_adjustments')) {
            Schema::create('royalty_adjustments', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('statement_id');
                $table->bigInteger('amount_minor');
                $table->string('currency', 8)->default('BDT');
                $table->string('reason', 500);
                $table->unsignedBigInteger('created_by');
                $table->timestamps();
                $table->foreign('statement_id')->references('id')->on('royalty_statements')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('royalty_disputes')) {
            Schema::create('royalty_disputes', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('partner_id');
                $table->uuid('statement_id')->nullable();
                $table->string('summary', 500);
                $table->string('status', 24)->default('open');
                $table->string('resolution_note', 500)->nullable();
                $table->unsignedBigInteger('opened_by');
                $table->unsignedBigInteger('resolved_by')->nullable();
                $table->timestamp('resolved_at')->nullable();
                $table->timestamps();
                $table->index(['partner_id', 'status']);
            });
        }

        if (! Schema::hasTable('content_acquisition_commercials')) {
            Schema::create('content_acquisition_commercials', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('opportunity_id')->unique();
                $table->unsignedBigInteger('budget_minor')->default(0);
                $table->unsignedBigInteger('approved_cost_minor')->default(0);
                $table->string('currency', 8)->default('BDT');
                $table->unsignedBigInteger('signed_contract_id')->nullable();
                $table->string('licensor_document_ref', 255)->nullable();
                $table->unsignedInteger('contract_version')->default(1);
                $table->json('obligations')->nullable();
                $table->string('approval_status', 24)->default('draft');
                $table->unsignedBigInteger('submitted_by');
                $table->unsignedBigInteger('approved_by')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('royalty_statements') && DB::table('royalty_statements')->exists()) {
            throw new RuntimeException('Refusing to drop populated royalty_statements history.');
        }

        Schema::dropIfExists('content_acquisition_commercials');
        Schema::dropIfExists('royalty_disputes');
        Schema::dropIfExists('royalty_adjustments');
        Schema::dropIfExists('royalty_statements');
        Schema::dropIfExists('royalty_rules');
    }
};
