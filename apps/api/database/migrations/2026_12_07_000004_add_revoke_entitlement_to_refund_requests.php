<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('refund_requests', 'revoke_entitlement')) {
            Schema::table('refund_requests', function (Blueprint $table): void {
                $table->boolean('revoke_entitlement')->default(false)->after('provider_refund_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('refund_requests', 'revoke_entitlement')) {
            Schema::table('refund_requests', function (Blueprint $table): void {
                $table->dropColumn('revoke_entitlement');
            });
        }
    }
};
