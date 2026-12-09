<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Support\Collection;

interface MarketingConsentServiceInterface
{
    public function show(User $user): Collection;

    public function update(User $user, string $channel, bool $consented): array;

    public function unsubscribePrompt(string $token): void;

    public function unsubscribe(string $token): void;

    public function trackClick(string $token): string;

    public function trackOpen(string $token): void;
}
