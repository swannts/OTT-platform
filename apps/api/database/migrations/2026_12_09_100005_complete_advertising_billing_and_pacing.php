<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ad_invoices')) {
            Schema::table('ad_invoices', function (Blueprint $table): void {
                if (! Schema::hasColumn('ad_invoices', 'verified_impressions')) {
                    $table->unsignedBigInteger('verified_impressions')->default(0)->after('amount_minor');
                }
                if (! Schema::hasColumn('ad_invoices', 'verified_clicks')) {
                    $table->unsignedBigInteger('verified_clicks')->default(0)->after('verified_impressions');
                }
                if (! Schema::hasColumn('ad_invoices', 'verified_completions')) {
                    $table->unsignedBigInteger('verified_completions')->default(0)->after('verified_clicks');
                }
                if (! Schema::hasColumn('ad_invoices', 'paid_at')) {
                    $table->timestamp('paid_at')->nullable()->after('status');
                }
                if (! Schema::hasColumn('ad_invoices', 'paid_by')) {
                    $table->unsignedBigInteger('paid_by')->nullable()->after('paid_at');
                }
                if (! Schema::hasColumn('ad_invoices', 'payment_reference')) {
                    $table->string('payment_reference', 120)->nullable()->after('paid_by');
                }
            });
        }

        if (Schema::hasTable('ad_display_campaigns')) {
            Schema::table('ad_display_campaigns', function (Blueprint $table): void {
                if (! Schema::hasColumn('ad_display_campaigns', 'daily_budget_minor')) {
                    $table->unsignedBigInteger('daily_budget_minor')->default(0)->after('budget_minor');
                }
                if (! Schema::hasColumn('ad_display_campaigns', 'cpm_minor')) {
                    $table->unsignedBigInteger('cpm_minor')->default(0)->after('daily_budget_minor');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ad_display_campaigns')) {
            Schema::table('ad_display_campaigns', function (Blueprint $table): void {
                foreach (['cpm_minor', 'daily_budget_minor'] as $column) {
                    if (Schema::hasColumn('ad_display_campaigns', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (Schema::hasTable('ad_invoices')) {
            Schema::table('ad_invoices', function (Blueprint $table): void {
                foreach (['payment_reference', 'paid_by', 'paid_at', 'verified_completions', 'verified_clicks', 'verified_impressions'] as $column) {
                    if (Schema::hasColumn('ad_invoices', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
