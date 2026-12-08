<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('subscription_entitlement_periods')) {
            Schema::create('subscription_entitlement_periods', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('verified_payment_id')->constrained('verified_payments')->restrictOnDelete()->unique();
                // The legacy subscriptions table uses signed INT identifiers.
                $table->integer('subscription_id')->index();
                $table->integer('user_id')->index();
                $table->unsignedBigInteger('duration_seconds');
                $table->dateTime('period_start_at');
                $table->dateTime('period_end_at');
                $table->foreignId('refund_request_id')->nullable()->constrained('refund_requests')->restrictOnDelete();
                $table->timestamp('refunded_at')->nullable();
                $table->timestamps();
                $table->index(['subscription_id', 'refunded_at'], 'sub_entitlement_periods_sub_refund_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_entitlement_periods');
    }
};
