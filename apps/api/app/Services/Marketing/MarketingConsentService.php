<?php

namespace App\Services\Marketing;

use App\Contracts\Repositories\MarketingConsentRepositoryInterface;
use App\Contracts\Services\MarketingConsentServiceInterface;
use App\Models\MarketingConsent;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MarketingConsentService implements MarketingConsentServiceInterface
{
    public function __construct(
        private readonly MarketingConsentRepositoryInterface $repository,
        private readonly MarketingConsentHistoryService $history,
    ) {
    }

    public function show(User $user): Collection
    {
        $consents = $this->repository->getConsentsForUser($user->id);

        return collect(['email', 'push'])->mapWithKeys(fn (string $channel) => [
            $channel => [
                'consented' => (bool) ($consents[$channel]->consented ?? false),
                'updated_at' => $consents[$channel]->updated_at ?? null,
            ],
        ]);
    }

    public function update(User $user, string $channel, bool $consented): array
    {
        $consent = DB::transaction(function () use ($user, $channel, $consented): MarketingConsent {
            $userId = (int) $user->id;
            $this->repository->lockUser($userId);
            $consent = $this->repository->findConsentForUpdate($userId, $channel);
            $before = $consent?->consented;
            $consent ??= new MarketingConsent(['user_id' => $userId, 'channel' => $channel]);
            $consent->forceFill([
                'consented' => $consented,
                'consented_at' => $consented ? now() : null,
                'source' => 'account',
            ])->save();

            if ($before === null || (bool) $before !== $consented) {
                $this->history->record($userId, $channel, $consented, 'account', 'customer', $userId);
            }

            return $consent;
        });

        return [
            'channel' => $consent->channel,
            'consented' => $consent->consented,
            'consented_at' => $consent->consented_at,
        ];
    }

    public function unsubscribePrompt(string $token): void
    {
        abort_unless(strlen($token) === 64 && ctype_xdigit($token), 404);
        abort_unless($this->repository->hasEmailUnsubscribeToken(hash('sha256', $token)), 404);
    }

    public function unsubscribe(string $token): void
    {
        abort_unless(strlen($token) === 64 && ctype_xdigit($token), 404);

        DB::transaction(function () use ($token): void {
            $delivery = $this->repository->findEmailDeliveryByUnsubscribeTokenForUpdate(hash('sha256', $token));
            $userId = (int) $delivery->user_id;
            $this->repository->lockUser($userId);
            $consent = $this->repository->findConsentForUpdate($userId, 'email');
            if ($consent) {
                $consent->forceFill(['consented' => false, 'consented_at' => null, 'source' => 'unsubscribe_link'])->save();
            } else {
                $this->repository->createConsent([
                    'user_id' => $userId,
                    'channel' => 'email',
                    'consented' => false,
                    'consented_at' => null,
                    'source' => 'unsubscribe_link',
                ]);
            }
            $this->history->record($userId, 'email', false, 'unsubscribe_link', 'unsubscribe_link', null);
            $delivery->forceFill(['unsubscribe_token_hash' => null])->save();
        });
    }

    public function trackClick(string $token): string
    {
        abort_unless(strlen($token) === 64 && ctype_xdigit($token), 404);
        $delivery = $this->repository->findPublishedClickDelivery(hash('sha256', $token));
        abort_unless($delivery, 404);
        $this->repository->markDeliveryClicked((int) $delivery->id);
        $destination = $delivery->destination_url;
        if ($delivery->variant === 'B' && $delivery->variant_b) {
            $variant = json_decode($delivery->variant_b, true);
            $destination = $variant['destination_url'] ?? $destination;
        }
        $scheme = is_string($destination) ? parse_url($destination, PHP_URL_SCHEME) : null;
        abort_unless(
            is_string($destination)
            && filter_var($destination, FILTER_VALIDATE_URL)
            && in_array(strtolower((string) $scheme), ['http', 'https'], true),
            404
        );

        return $destination;
    }

    public function trackOpen(string $token): void
    {
        abort_unless(strlen($token) === 64 && ctype_xdigit($token), 404);
        $this->repository->markPublishedDeliveryOpened(hash('sha256', $token));
    }
}
