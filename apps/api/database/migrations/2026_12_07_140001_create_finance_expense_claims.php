<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_expense_claims', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('supplier_name', 160);
            $table->string('supplier_invoice_number', 120);
            $table->char('supplier_invoice_key', 64)->unique();
            $table->string('category', 40)->index();
            $table->text('description');
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->date('incurred_on')->index();
            $table->string('evidence_reference', 255);
            $table->text('submission_reason');
            $table->string('status', 24)->default('pending_approval')->index();
            $table->uuid('idempotency_key')->unique();
            $table->char('request_hash', 64);
            $table->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->timestamps();
            $table->index(['status', 'category', 'incurred_on']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('finance_expense_claims') && DB::table('finance_expense_claims')->exists()) {
            throw new RuntimeException('Finance expense claims exist; retain finance approval and evidence references.');
        }

        Schema::dropIfExists('finance_expense_claims');
    }
};
