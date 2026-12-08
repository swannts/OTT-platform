<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->index(['deleted_at', 'created_at'], 'admin_customers_registered_idx');
        });
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->index(['user_id', 'deleted_at', 'status', 'end_date', 'is_trial'], 'admin_customers_sub_lifecycle_idx');
        });
        Schema::table('devices', function (Blueprint $table): void {
            $table->index(['user_id', 'deleted_at'], 'admin_customers_devices_idx');
        });
    }

    public function down(): void
    {
        Schema::table('devices', fn (Blueprint $table) => $table->dropIndex('admin_customers_devices_idx'));
        Schema::table('subscriptions', fn (Blueprint $table) => $table->dropIndex('admin_customers_sub_lifecycle_idx'));
        Schema::table('users', fn (Blueprint $table) => $table->dropIndex('admin_customers_registered_idx'));
    }
};
