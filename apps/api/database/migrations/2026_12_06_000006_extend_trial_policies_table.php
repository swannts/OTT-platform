<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('trial_policies')) {
            return;
        }

        Schema::table('trial_policies', function (Blueprint $table): void {
            if (! Schema::hasColumn('trial_policies', 'allowed_country_codes')) {
                $table->json('allowed_country_codes')->nullable()->after('requires_payment_method');
            }
            if (! Schema::hasColumn('trial_policies', 'max_redemptions')) {
                $table->unsignedInteger('max_redemptions')->nullable()->after('allowed_country_codes');
            }
            if (! Schema::hasColumn('trial_policies', 'per_user_limit')) {
                $table->unsignedSmallInteger('per_user_limit')->default(1)->after('max_redemptions');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('trial_policies')) {
            return;
        }

        Schema::table('trial_policies', function (Blueprint $table): void {
            $columns = array_values(array_filter([
                Schema::hasColumn('trial_policies', 'allowed_country_codes') ? 'allowed_country_codes' : null,
                Schema::hasColumn('trial_policies', 'max_redemptions') ? 'max_redemptions' : null,
                Schema::hasColumn('trial_policies', 'per_user_limit') ? 'per_user_limit' : null,
            ]));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
