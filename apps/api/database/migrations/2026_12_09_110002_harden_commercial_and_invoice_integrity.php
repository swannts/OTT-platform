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
                if (! Schema::hasColumn('ad_invoices', 'billing_period_start')) {
                    $table->date('billing_period_start')->nullable()->after('campaign_id');
                }
                if (! Schema::hasColumn('ad_invoices', 'billing_period_end')) {
                    $table->date('billing_period_end')->nullable()->after('billing_period_start');
                }
            });
        }

        if (Schema::hasTable('ad_delivery_events')) {
            Schema::table('ad_delivery_events', function (Blueprint $table): void {
                if (! Schema::hasColumn('ad_delivery_events', 'ad_invoice_id')) {
                    $table->uuid('ad_invoice_id')->nullable()->after('consent_verified')->index('ad_delivery_events_invoice_idx');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ad_delivery_events') && Schema::hasColumn('ad_delivery_events', 'ad_invoice_id')) {
            Schema::table('ad_delivery_events', function (Blueprint $table): void {
                $table->dropIndex('ad_delivery_events_invoice_idx');
                $table->dropColumn('ad_invoice_id');
            });
        }

        if (Schema::hasTable('ad_invoices')) {
            Schema::table('ad_invoices', function (Blueprint $table): void {
                foreach (['billing_period_end', 'billing_period_start'] as $column) {
                    if (Schema::hasColumn('ad_invoices', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
