<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('verified_payments') || ! Schema::hasColumn('verified_payments', 'purchase_id')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE `verified_payments` MODIFY COLUMN `purchase_id` VARCHAR(64) NOT NULL');

            return;
        }

        Schema::table('verified_payments', function (Blueprint $table): void {
            $table->string('purchase_id', 64)->change();
        });
    }

    public function down(): void
    {
        // Forward-only compatibility migration: narrowing VARCHAR(64) back to BIGINT
        // would corrupt UUID-based pay-per-view verified_payments records.
    }
};
