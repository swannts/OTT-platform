<?php

namespace App\Services\Payments;

use App\Models\Setting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class SslcommerzService
{
    public function isEnabled(): bool
    {
        $dbEnabled = Setting::get('sslcommerz_payment_method');
        if ($dbEnabled !== null && $dbEnabled !== '') {
            return (int) $dbEnabled === 1;
        }

        return (bool) config('sslcommerz.enabled', true);
    }

    public function isSandbox(): bool
    {
        $dbSandbox = Setting::get('sslcommerz_sandbox');
        if ($dbSandbox !== null && $dbSandbox !== '') {
            return (int) $dbSandbox === 1;
        }

        return (bool) config('sslcommerz.sandbox', true);
    }

    public function isConfigured(): bool
    {
        [$storeId, $storePassword] = $this->credentials();

        return $storeId !== '' && $storePassword !== '';
    }

    public function baseUrl(?bool $sandboxOverride = null): string
    {
        $sandbox = $sandboxOverride ?? $this->isSandbox();

        return $sandbox
            ? (string) config('sslcommerz.sandbox_base_url', 'https://sandbox.sslcommerz.com')
            : (string) config('sslcommerz.live_base_url', 'https://securepay.sslcommerz.com');
    }

    public function currentStoreId(?bool $sandboxOverride = null): string
    {
        [$storeId] = $this->credentials($sandboxOverride);

        return $storeId;
    }

    /**
     * Resolve environment-scoped merchant credentials with rotation and fail-closed decryption.
     *
     * @return array{0: string, 1: string}
     */
    private function credentials(?bool $sandboxOverride = null, ?string $storeIdOverride = null): array
    {
        $sandbox = $sandboxOverride ?? $this->isSandbox();
        $envPrefix = $sandbox ? 'sslcommerz_sandbox_' : 'sslcommerz_live_';

        $activeStoreId = trim((string) (
            Setting::get($envPrefix.'store_id')
            ?: config($sandbox ? 'sslcommerz.sandbox_store_id' : 'sslcommerz.live_store_id', '')
        ));

        $activePassword = $this->decryptSettingPassword($envPrefix.'store_password');
        if ($activePassword === '') {
            $activePassword = trim((string) config($sandbox ? 'sslcommerz.sandbox_store_password' : 'sslcommerz.live_store_password', ''));
        }

        // Legacy single-account credentials are pinned to the environment they were
        // configured for. A sandbox/live toggle must never carry them to the other side.
        if ($sandbox === (bool) config('sslcommerz.sandbox', true)) {
            $legacyStoreId = trim((string) (Setting::get('sslcommerz_store_id') ?: config('sslcommerz.store_id', '')));
            $legacyPassword = $this->decryptSettingPassword('sslcommerz_store_password');
            if ($legacyPassword === '') {
                $legacyPassword = trim((string) config('sslcommerz.store_password', ''));
            }
            if ($activeStoreId === '' && $activePassword === '') {
                $activeStoreId = $legacyStoreId;
                $activePassword = $legacyPassword;
            }
        }

        $requestedStoreId = $storeIdOverride !== null ? trim($storeIdOverride) : '';
        if ($requestedStoreId !== '') {
            if ($requestedStoreId === $activeStoreId && $activePassword !== '') {
                return [$activeStoreId, $activePassword];
            }

            $previousStoreId = trim((string) (Setting::get($envPrefix.'previous_store_id') ?: ''));
            if ($requestedStoreId === $previousStoreId) {
                $prevPass = $this->decryptSettingPassword($envPrefix.'previous_store_password');
                if ($prevPass !== '') {
                    return [$previousStoreId, $prevPass];
                }
            }

            $historyJson = $this->decryptSettingPassword($envPrefix.'credential_history');
            if ($historyJson !== '') {
                $history = json_decode($historyJson, true);
                if (is_array($history) && ! empty($history[$requestedStoreId]) && is_string($history[$requestedStoreId])) {
                    return [$requestedStoreId, trim($history[$requestedStoreId])];
                }
            }

            throw new RuntimeException("SSLCOMMERZ merchant credentials for store [{$requestedStoreId}] are unavailable in the requested environment.");
        }

        return [$activeStoreId, $activePassword];
    }

    private function decryptSettingPassword(string $key): string
    {
        $rawPassword = trim((string) (Setting::get($key) ?: ''));
        if ($rawPassword === '') {
            return '';
        }

        try {
            return trim(Crypt::decryptString($rawPassword));
        } catch (DecryptException) {
            throw new RuntimeException("Unable to decrypt SSLCOMMERZ credential [{$key}]. Failing closed.");
        }
    }

    /**
     * Initialize an SSLCOMMERZ v4 hosted checkout session.
     *
     * @param  array<string, mixed>  $params
     * @return array{gateway_page_url: string, sessionkey: string, raw: array<string, mixed>}
     */
    public function createSession(array $params): array
    {
        if (! $this->isEnabled()) {
            throw new RuntimeException('SSLCOMMERZ payment gateway is currently disabled.');
        }

        [$storeId, $storePassword] = $this->credentials();
        if ($storeId === '' || $storePassword === '') {
            throw new RuntimeException('SSLCOMMERZ merchant credentials are not configured.');
        }

        $payload = array_merge([
            'store_id' => $storeId,
            'store_passwd' => $storePassword,
            'currency' => strtoupper((string) ($params['currency'] ?? config('sslcommerz.currency', 'BDT'))),
            'emi_option' => 0,
            'shipping_method' => 'NO',
            'product_profile' => 'non-physical-goods',
            'cus_country' => (string) config('sslcommerz.default_country', 'Bangladesh'),
            'cus_add1' => 'Dhaka',
            'cus_city' => 'Dhaka',
        ], $params);
        $payload['cus_phone'] = $this->validateBangladeshPhone((string) ($params['cus_phone'] ?? ''));

        $response = Http::asForm()
            ->acceptJson()
            ->connectTimeout(8)
            ->timeout(20)
            ->post($this->baseUrl().'/gwprocess/v4/api.php', $payload);

        if (! $response->successful()) {
            throw new RuntimeException('SSLCOMMERZ session initialization failed (HTTP '.$response->status().').');
        }

        $body = $response->json();
        if (! is_array($body) || strtoupper((string) ($body['status'] ?? '')) !== 'SUCCESS' || empty($body['GatewayPageURL'])) {
            $reason = is_array($body) ? (string) ($body['failedreason'] ?? 'Unknown error') : 'Invalid response';
            throw new RuntimeException('SSLCOMMERZ rejected session creation: '.$reason);
        }

        return [
            'gateway_page_url' => (string) $body['GatewayPageURL'],
            'sessionkey' => (string) ($body['sessionkey'] ?? ''),
            'raw' => $body,
        ];
    }

    /**
     * Validate a transaction server-to-server using SSLCOMMERZ Validation API.
     *
     * @return array<string, mixed>
     */
    public function validateTransaction(string $valId, ?bool $sandbox = null, ?string $storeIdOverride = null): array
    {
        [$storeId, $storePassword] = $this->credentials($sandbox, $storeIdOverride);
        if ($storeId === '' || $storePassword === '') {
            throw new RuntimeException('SSLCOMMERZ merchant credentials are not configured.');
        }

        $response = Http::acceptJson()
            ->connectTimeout(8)
            ->timeout(15)
            ->get($this->baseUrl($sandbox).'/validator/api/validationserverAPI.php', [
                'val_id' => $valId,
                'store_id' => $storeId,
                'store_passwd' => $storePassword,
                'format' => 'json',
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('SSLCOMMERZ validation request failed.');
        }

        $data = $response->json();
        if (! is_array($data)) {
            throw new RuntimeException('SSLCOMMERZ validation returned an invalid payload.');
        }

        return $data;
    }

    /**
     * Query transaction status by merchant tran_id.
     *
     * @return array<string, mixed>
     */
    public function queryByTranId(string $tranId, ?bool $sandbox = null, ?string $storeIdOverride = null): array
    {
        [$storeId, $storePassword] = $this->credentials($sandbox, $storeIdOverride);
        if ($storeId === '' || $storePassword === '') {
            throw new RuntimeException('SSLCOMMERZ merchant credentials are not configured.');
        }

        $response = Http::acceptJson()
            ->connectTimeout(8)
            ->timeout(15)
            ->get($this->baseUrl($sandbox).'/validator/api/merchantTransIDvalidationAPI.php', [
                'tran_id' => $tranId,
                'store_id' => $storeId,
                'store_passwd' => $storePassword,
                'format' => 'json',
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('SSLCOMMERZ transaction query failed.');
        }

        $data = $response->json();
        if (! is_array($data)) {
            throw new RuntimeException('SSLCOMMERZ transaction query returned invalid JSON.');
        }

        return $data;
    }

    /**
     * Initiate a refund via SSLCOMMERZ Merchant Transaction Validation / Refund API.
     *
     * @return array{status: string, refund_ref_id: ?string, error_reason: ?string, raw: array<string, mixed>}
     */
    public function initiateRefund(string $bankTranId, string $merchantTranId, string $refundAmount, string $remarks, string $refId, ?bool $sandbox = null, ?string $storeIdOverride = null): array
    {
        $refundAmount = trim($refundAmount);
        if (preg_match('/^(?:0|[1-9]\d*)\.\d{2}$/', $refundAmount) !== 1) {
            throw new RuntimeException('SSLCOMMERZ refund amount must be an exact two-decimal BDT amount.');
        }
        [$storeId, $storePassword] = $this->credentials($sandbox, $storeIdOverride);
        if ($storeId === '' || $storePassword === '') {
            throw new RuntimeException('SSLCOMMERZ merchant credentials are not configured.');
        }

        $response = Http::acceptJson()
            ->connectTimeout(8)
            ->timeout(20)
            ->get($this->baseUrl($sandbox).'/validator/api/merchantTransIDvalidationAPI.php', [
                'bank_tran_id' => $bankTranId,
                'refund_amount' => $refundAmount,
                'refund_remarks' => substr(trim($remarks) ?: 'Customer refund', 0, 255),
                'refe_id' => substr($refId, 0, 50),
                'store_id' => $storeId,
                'store_passwd' => $storePassword,
                'format' => 'json',
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('SSLCOMMERZ refund initiation failed.');
        }

        $body = $response->json();
        if (! is_array($body)) {
            throw new RuntimeException('SSLCOMMERZ refund returned an invalid response.');
        }

        $status = strtolower((string) ($body['status'] ?? ''));
        if (strtoupper((string) ($body['APIConnect'] ?? '')) !== 'DONE'
            || ! in_array($status, ['success', 'processing'], true)
            || trim((string) ($body['bank_tran_id'] ?? '')) !== $bankTranId
            || trim((string) ($body['trans_id'] ?? '')) !== $merchantTranId
            || trim((string) ($body['refund_ref_id'] ?? '')) === '') {
            throw new RuntimeException((string) ($body['errorReason'] ?? 'SSLCOMMERZ refund failed.'));
        }

        return [
            // The initiation API confirms submission only. Completion requires Refund Status API evidence.
            'status' => 'processing',
            'refund_ref_id' => isset($body['refund_ref_id']) ? (string) $body['refund_ref_id'] : null,
            'error_reason' => isset($body['errorReason']) ? (string) $body['errorReason'] : null,
            'raw' => $body,
        ];
    }

    /**
     * Query refund status by SSLCOMMERZ refund_ref_id.
     *
     * @return array<string, mixed>
     */
    public function queryRefundStatus(string $refundRefId, ?bool $sandbox = null, ?string $storeIdOverride = null): array
    {
        [$storeId, $storePassword] = $this->credentials($sandbox, $storeIdOverride);
        if ($storeId === '' || $storePassword === '') {
            throw new RuntimeException('SSLCOMMERZ merchant credentials are not configured.');
        }

        $response = Http::acceptJson()
            ->connectTimeout(8)
            ->timeout(15)
            ->get($this->baseUrl($sandbox).'/validator/api/merchantTransIDvalidationAPI.php', [
                'refund_ref_id' => $refundRefId,
                'store_id' => $storeId,
                'store_passwd' => $storePassword,
                'format' => 'json',
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('SSLCOMMERZ refund status query failed.');
        }

        $body = $response->json();
        if (! is_array($body)) {
            throw new RuntimeException('SSLCOMMERZ refund status query returned invalid JSON.');
        }

        return $body;
    }

    /**
     * Validate only fields SSLCOMMERZ documents in its Refund Status API response.
     * That API does not return refund amount or currency.
     *
     * @param  array<string, mixed>  $response
     */
    public function refundIdentityMatches(array $response, string $refundRefId, string $merchantTranId, string $bankTranId): bool
    {
        return $this->refundReferenceStatusMatches($response, $refundRefId)
            && trim((string) ($response['tran_id'] ?? '')) === $merchantTranId
            && trim((string) ($response['bank_tran_id'] ?? '')) === $bankTranId;
    }

    /** @param array<string, mixed> $response */
    public function refundReferenceStatusMatches(array $response, string $refundRefId): bool
    {
        return strtoupper(trim((string) ($response['APIConnect'] ?? ''))) === 'DONE'
            && trim((string) ($response['refund_ref_id'] ?? '')) === $refundRefId;
    }

    public function validateBangladeshPhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (str_starts_with($digits, '8801') && strlen($digits) === 13) {
            $digits = '0'.substr($digits, 3);
        } elseif (str_starts_with($digits, '1') && strlen($digits) === 10) {
            $digits = '0'.$digits;
        }

        if (! preg_match('/^01[3-9]\d{8}$/', $digits)) {
            throw new RuntimeException('A valid Bangladeshi mobile number (01XXXXXXXXX) is required for SSLCOMMERZ checkout.');
        }

        return $digits;
    }
}
