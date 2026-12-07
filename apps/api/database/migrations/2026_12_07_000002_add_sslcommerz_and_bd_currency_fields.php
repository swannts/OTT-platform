<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('verified_payments')) {
            Schema::table('verified_payments', function (Blueprint $table): void {
                if (! Schema::hasColumn('verified_payments', 'bank_tran_id')) {
                    $table->string('bank_tran_id', 100)->nullable()->index();
                }
                if (! Schema::hasColumn('verified_payments', 'val_id')) {
                    $table->string('val_id', 100)->nullable();
                }
                if (! Schema::hasColumn('verified_payments', 'risk_level')) {
                    $table->unsignedTinyInteger('risk_level')->nullable();
                }
                if (! Schema::hasColumn('verified_payments', 'card_type')) {
                    $table->string('card_type', 64)->nullable();
                }
                if (! Schema::hasColumn('verified_payments', 'gateway_metadata')) {
                    $table->json('gateway_metadata')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('verified_payments')) {
            Schema::table('verified_payments', function (Blueprint $table): void {
                $columns = array_values(array_filter([
                    Schema::hasColumn('verified_payments', 'bank_tran_id') ? 'bank_tran_id' : null,
                    Schema::hasColumn('verified_payments', 'val_id') ? 'val_id' : null,
                    Schema::hasColumn('verified_payments', 'risk_level') ? 'risk_level' : null,
                    Schema::hasColumn('verified_payments', 'card_type') ? 'card_type' : null,
                    Schema::hasColumn('verified_payments', 'gateway_metadata') ? 'gateway_metadata' : null,
                ]));
                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }
    }
};
