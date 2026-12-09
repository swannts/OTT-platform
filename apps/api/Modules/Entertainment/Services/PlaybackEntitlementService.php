<?php

namespace Modules\Entertainment\Services;

use App\Models\ContentLicenseWindow;
use App\Models\Device;
use App\Models\User;
use App\Models\UserMultiProfile;
use App\Support\Playback\TrustedCountryResolver;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Entertainment\Models\Entertainment;
use Modules\Episode\Models\Episode;
use Modules\Frontend\Models\PayPerView;
use Modules\Subscriptions\Models\Subscription;
use Modules\Subscriptions\Services\PlanEntitlementSnapshot;
use Modules\Video\Models\Video;

class PlaybackEntitlementService
{
    public function maximumVideoQuality(User $user): ?int
    {
        $subscription = Subscription::query()
            ->where('user_id', $user->id)
            ->whereIn('status', ['active', 'scheduled'])
            ->where(fn ($query) => $query->whereNull('start_date')->orWhere('start_date', '<=', now('UTC')))
            ->where(fn ($query) => $query->whereNull('end_date')->orWhere('end_date', '>', now('UTC')))
            ->latest('id')
            ->first();

        return PlanEntitlementSnapshot::integerLimit($subscription?->plan_type, 'max-video-quality');
    }

    /** @return array{content: Entertainment, profile: UserMultiProfile, pay_per_view_id?: int|null} */
    public function authorize(User $user, string $contentId, string $type, int $profileId, Request $request): array
    {
        $accountIsEligible = User::query()
            ->whereKey($user->getKey())
            ->where('status', 1)
            ->where('is_banned', 0)
            ->exists();

        if (! $accountIsEligible) {
            throw new AuthorizationException('This account is not eligible for playback.');
        }

        $profile = UserMultiProfile::query()
            ->where('id', $profileId)
            ->where('user_id', $user->id)
            ->first();

        if (! $profile) {
            throw new AuthorizationException('The selected profile is unavailable.');
        }

        $token = $user->currentAccessToken();
        if (! $token instanceof PersonalAccessToken) {
            throw new AuthorizationException('A registered playback session is required.');
        }

        $device = Device::query()
            ->where('user_id', $user->id)
            ->where('sanctum_token_id', $token->getKey())
            ->where('active_profile', $profile->id)
            ->whereNull('deleted_at')
            ->first();
        if (! $device) {
            throw new AuthorizationException('Select this profile on the current device before playback.');
        }
        $activityUpdateBefore = now()->subMinutes(5);
        if ($device->last_activity === null || $device->last_activity->lessThanOrEqualTo($activityUpdateBefore)) {
            Device::query()->whereKey($device->getKey())
                ->where(function ($query) use ($activityUpdateBefore): void {
                    $query->whereNull('last_activity')->orWhere('last_activity', '<=', $activityUpdateBefore);
                })
                ->update(['last_activity' => now()]);
        }

        $model = match ($type) {
            'movie', 'tvshow' => Entertainment::class,
            'episode' => Episode::class,
            'video' => Video::class,
            default => null,
        };

        if (! $model) {
            throw new AuthorizationException('This content type is not available for playback.');
        }

        $contentQuery = $model::query()
            ->with('plan:id,level')
            ->whereKey($contentId)
            ->where('status', 1)
            ->whereNull('deleted_at');
        if ($model === Entertainment::class) {
            $contentQuery->where('type', $type);
        }
        $content = $contentQuery->first();

        if (! $content) {
            throw new AuthorizationException('This content is unavailable.');
        }

        $this->assertWithinLicensingWindow($content, $type);
        $this->assertAllowedTerritories($content, $type, $request);

        if ((int) $profile->is_child_profile === 1 && (int) $content->is_restricted === 1) {
            throw new AuthorizationException('This title is not available for a child profile.');
        }

        $access = strtolower((string) ($content->movie_access ?? $content->access));
        $validPpv = null;
        $subscriberLevel = null;
        $requiredLevel = (int) ($content->plan?->level ?? 0);

        if (in_array($access, ['pay-per-view', 'unlock'], true)) {
            $validPpv = $this->validPpvQuery((int) $user->id, (string) $content->id, [$type, (string) $content->type])
                ->latest('pay_per_views.id')->first();
            $hasValidPpv = $validPpv !== null;

            if (self::evaluateAccessPolicy($access, null, $requiredLevel, $hasValidPpv)) {
                return ['content' => $content, 'profile' => $profile, 'pay_per_view_id' => $validPpv?->id];
            }

            throw new AuthorizationException('An active purchase is required to watch this title.');
        }

        if (in_array($access, ['paid', 'premium', 'subscription'], true)) {
            $subscription = Subscription::query()
                ->with('plan:id,level')
                ->where('user_id', $user->id)
                ->whereIn('status', ['active', 'scheduled'])
                ->where(fn ($query) => $query->whereNull('start_date')->orWhere('start_date', '<=', now('UTC')))
                ->where(fn ($query) => $query->whereNull('end_date')->orWhere('end_date', '>', now('UTC')))
                ->latest('id')
                ->first();

            $subscriberLevel = $subscription ? (int) ($subscription->plan?->level ?? $subscription->level ?? 0) : null;

            if (self::evaluateAccessPolicy($access, $subscriberLevel, $requiredLevel, false)) {
                return ['content' => $content, 'profile' => $profile];
            }

            throw new AuthorizationException('An active subscription with the required plan is needed.');
        }

        if (self::evaluateAccessPolicy($access, null, $requiredLevel, false)) {
            return ['content' => $content, 'profile' => $profile];
        }

        throw new AuthorizationException('This title does not have a valid access policy.');
    }

    /** @param string|list<string> $types */
    public function startPpvPlayback(User $user, string $contentId, string|array $types, ?int $purchaseId = null): bool
    {
        return DB::transaction(function () use ($user, $contentId, $types, $purchaseId): bool {
            $query = $this->validPpvQuery((int) $user->id, $contentId, (array) $types);
            if ($purchaseId !== null) $query->whereKey($purchaseId);
            $purchase = $query
                ->orderByDesc('pay_per_views.id')->lockForUpdate()->first();
            if (! $purchase) return false;

            if ($purchase->first_play_date === null) {
                $purchase->forceFill(['first_play_date' => now(), 'view_expiry_date' => null])->save();
            }

            return true;
        }, 3);
    }

    /** @param list<string> $types */
    private function validPpvQuery(int $userId, string $contentId, array $types): Builder
    {
        return PayPerView::query()->where('user_id', $userId)->where('movie_id', $contentId)
            ->whereIn('type', array_values(array_unique($types)))
            ->availableForPlayback()
            ->whereExists(function ($query): void {
                $query->selectRaw('1')->from('payperviewstransactions')
                    ->whereColumn('payperviewstransactions.pay_per_view_id', 'pay_per_views.id')
                    ->where(function ($transaction): void {
                        $transaction->where(function ($free): void {
                            $free->where('payperviewstransactions.payment_type', 'free')
                                ->where('payperviewstransactions.amount', 0);
                        })->orWhereExists(function ($receipt): void {
                            $receipt->selectRaw('1')->from('verified_payments')
                                ->whereColumn('verified_payments.gateway', 'payperviewstransactions.payment_type')
                                ->whereColumn('verified_payments.provider_reference', 'payperviewstransactions.transaction_id')
                                ->whereColumn('verified_payments.user_id', 'payperviewstransactions.user_id')
                                ->where('verified_payments.purchase_type', 'pay_per_view')
                                ->where('verified_payments.fulfillment_type', 'pay_per_view')
                                ->whereColumn('verified_payments.fulfillment_id', 'payperviewstransactions.pay_per_view_id')
                                ->whereNotNull('verified_payments.fulfilled_at')
                                ->whereNull('verified_payments.gateway_metadata->entitlement_revoked_at')
                                ->where(function ($status): void {
                                    $status->whereNull('verified_payments.gateway_metadata->status')
                                        ->orWhereNotIn('verified_payments.gateway_metadata->status', ['refunded', 'risk_rejected']);
                                });
                        });
                    });
            });
    }

    public static function evaluateAccessPolicy(string $access, ?int $subscriberLevel, int $requiredPlanLevel, bool $hasValidPpv): bool
    {
        $normalized = strtolower(trim($access));
        if ($normalized === 'free') {
            return true;
        }
        if (in_array($normalized, ['pay-per-view', 'unlock'], true)) {
            return $hasValidPpv;
        }
        if (in_array($normalized, ['paid', 'premium', 'subscription'], true)) {
            return $subscriberLevel !== null && $requiredPlanLevel > 0 && $subscriberLevel >= $requiredPlanLevel;
        }

        return false;
    }

    public static function isLicenseWindowActive(ContentLicenseWindow $window, CarbonInterface $now): bool
    {
        return ! (($window->starts_at && $window->starts_at->greaterThan($now))
            || ($window->ends_at && $window->ends_at->lessThanOrEqualTo($now))
            || ($window->starts_at && $window->ends_at && $window->ends_at->lessThanOrEqualTo($window->starts_at)));
    }

    private function assertWithinLicensingWindow(object $content, string $type): void
    {
        $contentType = match ($type) {
            'movie', 'tvshow' => 'entertainment',
            'episode' => 'episode',
            'video' => 'video',
        };

        $windows = collect();
        if ($type === 'episode' && $content->entertainment_id) {
            $parentWindow = ContentLicenseWindow::query()
                ->where('content_type', 'entertainment')
                ->where('content_id', (string) $content->entertainment_id)
                ->first();
            if ($parentWindow) {
                $windows->push($parentWindow);
            }
        }

        $window = ContentLicenseWindow::query()
            ->where('content_type', $contentType)
            ->where('content_id', (string) $content->getKey())
            ->first();
        if ($window) {
            $windows->push($window);
        }

        $now = now();
        foreach ($windows as $licenseWindow) {
            if (! self::isLicenseWindowActive($licenseWindow, $now)) {
                throw new AuthorizationException('This title is outside its licensed playback window.');
            }
        }
    }

    private function assertAllowedTerritories(object $content, string $type, Request $request): void
    {
        $contentType = match ($type) {
            'movie', 'tvshow' => 'entertainment',
            'episode' => 'episode',
            'video' => 'video',
        };
        $licensedItems = [];

        if ($type === 'episode' && $content->entertainment_id) {
            $licensedItems[] = ['entertainment', (string) $content->entertainment_id];
        }
        $licensedItems[] = [$contentType, (string) $content->getKey()];

        $policies = [];
        foreach ($licensedItems as [$licensedType, $licensedId]) {
            $allowedCountryCodes = DB::table('content_license_territories')
                ->where('content_type', $licensedType)
                ->where('content_id', $licensedId)
                ->pluck('country_code')
                ->all();

            if ($allowedCountryCodes !== []) {
                $policies[] = $allowedCountryCodes;
            }
        }

        if ($policies === []) {
            return;
        }

        $countryCode = app(TrustedCountryResolver::class)->resolve($request);
        foreach ($policies as $allowedCountryCodes) {
            if ($countryCode === null || ! in_array($countryCode, $allowedCountryCodes, true)) {
                throw new AuthorizationException('This title is not licensed for playback in this territory.');
            }
        }
    }
}
