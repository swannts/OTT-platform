<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refund_requests', function (Blueprint $table): void {
            $table->dropUnique('refund_requests_provider_refund_id_unique');
            $table->string('provider_refund_gateway', 32)->nullable()->after('provider_refund_id');
            $table->string('provider_refund_environment', 16)->nullable()->after('provider_refund_gateway');
            $table->string('provider_merchant_id', 64)->nullable()->after('provider_refund_environment');
            $table->char('provider_refund_identity', 64)->nullable()->after('provider_merchant_id')->unique();
            $table->string('provider_refund_source', 24)->nullable()->after('provider_refund_identity');
            $table->index('provider_refund_id', 'refund_requests_provider_refund_id_idx');
        });

        DB::table('refund_requests')->whereNotNull('provider_refund_id')->orderBy('id')->chunkById(200, function ($refunds): void {
            foreach ($refunds as $refund) {
                $payment = DB::table('verified_payments')->where('id', $refund->verified_payment_id)->first();
                $metadata = json_decode((string) ($payment->gateway_metadata ?? ''), true) ?: [];
                $gateway = strtolower((string) ($payment->gateway ?? 'unknown'));
                $sandbox = array_key_exists('sandbox', $metadata) ? ((bool) $metadata['sandbox'] ? 'sandbox' : 'production') : 'unknown';
                $merchantId = trim((string) ($metadata['store_id'] ?? '')) ?: 'unknown';
                $merchantId = substr($merchantId, 0, 64);
                $identity = hash('sha256', implode("\0", [$gateway, $sandbox, $merchantId, (string) $refund->provider_refund_id]));

                DB::table('refund_requests')->where('id', $refund->id)->update([
                    'provider_refund_gateway' => $gateway,
                    'provider_refund_environment' => $sandbox,
                    'provider_merchant_id' => $merchantId,
                    'provider_refund_identity' => $identity,
                    'provider_refund_source' => 'legacy_unverified',
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('refund_requests', function (Blueprint $table): void {
            $table->dropUnique('refund_requests_provider_refund_identity_unique');
            $table->dropIndex('refund_requests_provider_refund_id_idx');
            $table->dropColumn([
                'provider_refund_gateway',
                'provider_refund_environment',
                'provider_merchant_id',
                'provider_refund_identity',
                'provider_refund_source',
            ]);
            $table->unique('provider_refund_id');
        });
    }
};
