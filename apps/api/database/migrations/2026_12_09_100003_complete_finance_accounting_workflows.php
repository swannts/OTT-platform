<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('finance_accounting_adjustments')) {
            Schema::create('finance_accounting_adjustments', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('period', 7)->index();
                $table->date('entry_date');
                $table->string('adjustment_type', 32)->default('manual_adjustment');
                $table->uuid('reference_batch_id')->nullable()->index();
                $table->string('currency', 8)->default('BDT');
                $table->string('reason', 500);
                $table->json('lines');
                $table->unsignedBigInteger('total_minor');
                $table->string('status', 24)->default('pending_approval')->index();
                $table->unsignedBigInteger('submitted_by');
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->string('review_note', 500)->nullable();
                $table->uuid('gl_journal_id')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('finance_accounting_policies')) {
            Schema::create('finance_accounting_policies', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('policy_key', 64)->unique();
                $table->json('policy_value');
                $table->string('description', 500)->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_accounting_policies');
        Schema::dropIfExists('finance_accounting_adjustments');
    }
};
