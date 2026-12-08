<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ad_agencies')) {
            Schema::create('ad_agencies', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('name', 191);
                $table->string('contact_email', 191)->nullable();
                $table->string('status', 24)->default('active');
                $table->unsignedBigInteger('created_by');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('ad_advertisers')) {
            Schema::create('ad_advertisers', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('agency_id')->nullable()->index();
                $table->string('name', 191);
                $table->string('billing_email', 191)->nullable();
                $table->string('currency', 8)->default('BDT');
                $table->string('status', 24)->default('active');
                $table->unsignedBigInteger('created_by');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('ad_display_campaigns')) {
            Schema::create('ad_display_campaigns', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('advertiser_id')->index();
                $table->string('name', 191);
                $table->string('format', 32)->default('display_banner');
                $table->unsignedBigInteger('budget_minor')->default(0);
                $table->string('currency', 8)->default('BDT');
                $table->string('pacing_mode', 24)->default('even');
                $table->unsignedInteger('frequency_cap_per_day')->default(0);
                $table->boolean('consent_required')->default(true);
                $table->string('status', 24)->default('draft');
                $table->unsignedBigInteger('created_by');
                $table->unsignedBigInteger('approved_by')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('ad_invoices')) {
            Schema::create('ad_invoices', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('advertiser_id')->index();
                $table->uuid('campaign_id')->nullable();
                $table->string('invoice_number', 64)->unique();
                $table->unsignedBigInteger('amount_minor');
                $table->string('currency', 8)->default('BDT');
                $table->string('status', 24)->default('issued');
                $table->unsignedBigInteger('created_by');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('ad_delivery_events')) {
            Schema::create('ad_delivery_events', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('campaign_id')->index();
                $table->string('event_type', 24);
                $table->unsignedBigInteger('user_id')->nullable();
                $table->boolean('consent_verified')->default(false);
                $table->timestamp('occurred_at');
                $table->timestamps();
                $table->index(['campaign_id', 'event_type', 'occurred_at']);
            });
        }

        if (! Schema::hasTable('homepage_experiments')) {
            Schema::create('homepage_experiments', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('name', 191);
                $table->string('target_region', 16)->default('BD');
                $table->string('target_device', 32)->default('all');
                $table->unsignedTinyInteger('traffic_split_pct')->default(50);
                $table->json('variant_a')->nullable();
                $table->json('variant_b')->nullable();
                $table->string('status', 24)->default('draft');
                $table->unsignedBigInteger('created_by');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('executive_business_targets')) {
            Schema::create('executive_business_targets', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('period', 7);
                $table->string('department', 64);
                $table->string('metric_key', 64);
                $table->bigInteger('target_value');
                $table->string('currency', 8)->nullable();
                $table->unsignedBigInteger('created_by');
                $table->timestamps();
                $table->unique(['period', 'department', 'metric_key']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('executive_business_targets');
        Schema::dropIfExists('homepage_experiments');
        Schema::dropIfExists('ad_delivery_events');
        Schema::dropIfExists('ad_invoices');
        Schema::dropIfExists('ad_display_campaigns');
        Schema::dropIfExists('ad_advertisers');
        Schema::dropIfExists('ad_agencies');
    }
};
