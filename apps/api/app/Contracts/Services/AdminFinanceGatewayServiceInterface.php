<?php

namespace App\Contracts\Services;

use App\Models\User;
use App\Models\VerifiedPayment;

interface AdminFinanceGatewayServiceInterface
{
    public function sslcommerzSettings(): array;

    public function updateSslcommerzSettings(User $actor, array $data): array;

    public function riskReview(User $actor, VerifiedPayment $payment, array $data): VerifiedPayment;

    public function recoverPayment(User $actor, VerifiedPayment $payment): array;
}
