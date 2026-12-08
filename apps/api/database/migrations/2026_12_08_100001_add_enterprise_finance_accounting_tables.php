<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('finance_expense_claims') && ! Schema::hasColumn('finance_expense_claims', 'paid_at')) {
            Schema::table('finance_expense_claims', function (Blueprint $table): void {
                $table->timestamp('paid_at')->nullable()->after('reviewed_at');
                $table->string('payment_reference', 120)->nullable()->after('paid_at');
                $table->unsignedBigInteger('paid_by')->nullable()->after('payment_reference');
                $table->index(['status', 'paid_at']);
            });
        }

        if (! Schema::hasTable('finance_periods')) {
            Schema::create('finance_periods', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('period', 7)->unique();
                $table->string('status', 20)->default('open');
                $table->unsignedBigInteger('closed_by')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->unsignedBigInteger('locked_by')->nullable();
                $table->timestamp('locked_at')->nullable();
                $table->string('notes', 500)->nullable();
                $table->timestamps();
                $table->index('status');
            });
        }

        if (! Schema::hasTable('finance_tax_rules')) {
            Schema::create('finance_tax_rules', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('code', 64)->unique();
                $table->string('name', 120);
                $table->string('scope', 32)->default('general');
                $table->unsignedInteger('rate_bps')->default(0);
                $table->boolean('is_inclusive')->default(false);
                $table->boolean('is_active')->default(false);
                $table->date('effective_from')->nullable();
                $table->date('effective_to')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->index(['scope', 'is_active']);
            });
        }

        if (! Schema::hasTable('finance_settlement_batches')) {
            Schema::create('finance_settlement_batches', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('gateway', 32)->default('sslcommerz');
                $table->string('period', 7);
                $table->string('reference_no', 120)->unique();
                $table->string('currency', 8)->default('BDT');
                $table->unsignedBigInteger('total_gross_minor')->default(0);
                $table->unsignedBigInteger('total_fee_minor')->default(0);
                $table->unsignedBigInteger('total_net_minor')->default(0);
                $table->unsignedInteger('line_count')->default(0);
                $table->unsignedInteger('matched_count')->default(0);
                $table->unsignedInteger('mismatch_count')->default(0);
                $table->string('status', 24)->default('imported');
                $table->unsignedBigInteger('imported_by')->nullable();
                $table->unsignedBigInteger('posted_by')->nullable();
                $table->timestamp('posted_at')->nullable();
                $table->timestamps();
                $table->index(['period', 'status']);
            });
        }

        if (! Schema::hasTable('finance_settlement_lines')) {
            Schema::create('finance_settlement_lines', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('batch_id');
                $table->string('tran_id', 191);
                $table->string('bank_tran_id', 191)->nullable();
                $table->unsignedBigInteger('verified_payment_id')->nullable();
                $table->unsignedBigInteger('gross_minor');
                $table->unsignedBigInteger('gateway_fee_minor')->default(0);
                $table->unsignedBigInteger('net_minor');
                $table->string('currency', 8)->default('BDT');
                $table->timestamp('settled_at')->nullable();
                $table->string('match_status', 24)->default('unmatched');
                $table->string('discrepancy_note', 500)->nullable();
                $table->timestamps();
                $table->foreign('batch_id')->references('id')->on('finance_settlement_batches')->cascadeOnDelete();
                $table->index(['batch_id', 'match_status']);
                $table->index('tran_id');
            });
        }

        if (! Schema::hasTable('finance_gl_accounts')) {
            Schema::create('finance_gl_accounts', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('code', 32)->unique();
                $table->string('name', 120);
                $table->string('account_type', 24);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('finance_gl_entries')) {
            Schema::create('finance_gl_entries', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('period', 7);
                $table->date('entry_date');
                $table->string('account_code', 32);
                $table->unsignedBigInteger('debit_minor')->default(0);
                $table->unsignedBigInteger('credit_minor')->default(0);
                $table->string('currency', 8)->default('BDT');
                $table->string('source_type', 64);
                $table->string('source_id', 64);
                $table->string('description', 500);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->index(['period', 'account_code']);
                $table->index(['source_type', 'source_id']);
            });
        }

        if (! Schema::hasTable('finance_ap_ar_documents')) {
            Schema::create('finance_ap_ar_documents', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('doc_type', 24);
                $table->string('doc_number', 64)->unique();
                $table->string('counterparty_name', 191);
                $table->string('counterparty_ref', 120)->nullable();
                $table->string('currency', 8)->default('BDT');
                $table->unsignedBigInteger('subtotal_minor');
                $table->unsignedBigInteger('tax_minor')->default(0);
                $table->unsignedBigInteger('total_minor');
                $table->unsignedBigInteger('settled_minor')->default(0);
                $table->string('status', 24)->default('pending_approval');
                $table->date('due_date')->nullable();
                $table->string('period', 7);
                $table->unsignedBigInteger('submitted_by');
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamp('settled_at')->nullable();
                $table->string('review_note', 500)->nullable();
                $table->uuid('idempotency_key')->unique();
                $table->timestamps();
                $table->index(['doc_type', 'status', 'period']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('finance_gl_entries') && DB::table('finance_gl_entries')->exists()) {
            throw new RuntimeException('Refusing to drop populated finance_gl_entries history.');
        }

        Schema::dropIfExists('finance_ap_ar_documents');
        Schema::dropIfExists('finance_gl_entries');
        Schema::dropIfExists('finance_gl_accounts');
        Schema::dropIfExists('finance_settlement_lines');
        Schema::dropIfExists('finance_settlement_batches');
        Schema::dropIfExists('finance_tax_rules');
        Schema::dropIfExists('finance_periods');
    }
};
