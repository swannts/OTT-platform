<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('verified_payments', function (Blueprint $table): void {
            $table->index(['fulfilled_at', 'user_id'], 'verified_payments_fulfilled_user_idx');
        });

        Schema::table('refund_requests', function (Blueprint $table): void {
            $table->index(['status', 'executed_at'], 'refund_requests_status_executed_idx');
        });
    }

    public function down(): void
    {
        Schema::table('refund_requests', function (Blueprint $table): void {
            $table->dropIndex('refund_requests_status_executed_idx');
        });

        Schema::table('verified_payments', function (Blueprint $table): void {
            $table->dropIndex('verified_payments_fulfilled_user_idx');
        });
    }
};
