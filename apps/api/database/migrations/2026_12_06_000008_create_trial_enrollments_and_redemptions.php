<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trial_stripe_customers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->string('stripe_customer_id')->unique();
            $table->timestamps();
        });

        Schema::create('trial_enrollments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('plan_id')->index();
            $table->string('stripe_customer_id');
            $table->string('setup_intent_id')->unique();
            $table->unsignedBigInteger('subscription_id')->nullable()->unique();
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['user_id', 'plan_id', 'expires_at']);
        });

        Schema::create('trial_redemptions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('policy_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('plan_id')->index();
            $table->unsignedBigInteger('subscription_id')->unique();
            $table->uuid('enrollment_id')->nullable()->unique();
            $table->timestamp('created_at');
            $table->index(['policy_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trial_redemptions');
        Schema::dropIfExists('trial_enrollments');
        Schema::dropIfExists('trial_stripe_customers');
    }
};
