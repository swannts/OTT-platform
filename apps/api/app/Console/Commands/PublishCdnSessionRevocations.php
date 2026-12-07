<?php

namespace App\Console\Commands;

use App\Models\ContentLicenseWindow;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\Entertainment\Models\Entertainment;
use Modules\Episode\Models\Episode;
use Modules\Frontend\Models\PayPerView;
use Modules\Subscriptions\Models\Subscription;
use Modules\Video\Models\Video;

final class PublishCdnSessionRevocations extends Command
{
    protected $signature = 'cdn:publish-revocations {--limit=100}';

    protected $description = 'Close unentitled playback sessions and deliver durable revocations to Cloudflare KV.';

    public function handle(): int
    {
        $this->revokeUnentitledSessions();

        if (strtolower(trim((string) config('media.cdn_provider'))) !== 'cloudflare') {
            return self::SUCCESS;
        }

        $account = trim((string) config('media.cloudflare_account_id'));
        $namespace = trim((string) config('media.cloudflare_revocation_namespace_id'));
        $token = trim((string) config('media.cloudflare_api_token'));
        if ($account === '' || $namespace === '' || $token === '') {
            $this->error('Cloudflare revocation delivery is not configured.');
            return self::FAILURE;
        }

        $limit = max(1, min((int) $this->option('limit'), 500));
        $ids = DB::table('cdn_session_revocations')->whereNull('delivered_at')
            ->where('next_attempt_at', '<=', now())->orderBy('id')->limit($limit)->pluck('id');
        foreach ($ids as $id) {
            $row = DB::transaction(function () use ($id) {
                $record = DB::table('cdn_session_revocations')->where('id', $id)->lockForUpdate()->first();
                if (! $record || $record->delivered_at || $record->next_attempt_at > now()) return null;
                DB::table('cdn_session_revocations')->where('id', $id)->update([
                    'attempts' => $record->attempts + 1,
                    'next_attempt_at' => now()->addMinutes(2),
                    'updated_at' => now(),
                ]);
                return $record;
            });
            if (! $row) continue;

            // Keep the marker long enough for the longest outstanding signed URL.
            $expires = max(now()->addMinutes(2)->timestamp, strtotime($row->session_expires_at) + 3600);
            try {
                $response = Http::withToken($token)->timeout(10)
                    ->send('PUT', 'https://api.cloudflare.com/client/v4/accounts/'.rawurlencode($account)
                        .'/storage/kv/namespaces/'.rawurlencode($namespace)
                        .'/values/'.rawurlencode('revoked:'.$row->session_id).'?expiration='.$expires,
                        ['body' => '1', 'headers' => ['Content-Type' => 'text/plain']]);
                if ($response->successful() && $response->json('success') === true) {
                    DB::table('cdn_session_revocations')->where('id', $id)->update([
                        'delivered_at' => now(), 'updated_at' => now(),
                    ]);
                    continue;
                }
            } catch (\Throwable) {
                // The durable row is retried on the next scheduled run.
            }
            $delay = min(3600, 30 * (2 ** min(7, (int) $row->attempts)));
            DB::table('cdn_session_revocations')->where('id', $id)->whereNull('delivered_at')->update([
                'next_attempt_at' => now()->addSeconds($delay), 'updated_at' => now(),
            ]);
        }
        return self::SUCCESS;
    }

    private function revokeUnentitledSessions(): void
    {
        $now = now('UTC');

        DB::table('playback_sessions')
            ->whereNull('ended_at')
            ->orderBy('id')
            ->chunkById(200, function (Collection $sessions) use ($now): void {
                $revokeIds = $this->findUnentitledSessionIds($sessions, $now);

                if ($revokeIds !== []) {
                    DB::table('playback_sessions')
                        ->whereIn('id', $revokeIds)
                        ->whereNull('ended_at')
                        ->update([
                            'ended_at' => $now,
                            'updated_at' => $now,
                        ]);
                }
            });
    }

    /** @return list<int> */
    private function findUnentitledSessionIds(Collection $sessions, Carbon $now): array
    {
        $userIds = $sessions->pluck('user_id')->filter()->unique()->values()->all();

        $users = $userIds === []
            ? collect()
            : User::query()
                ->whereIn('id', $userIds)
                ->whereNull('deleted_at')
                ->get(['id', 'status', 'is_banned'])
                ->keyBy('id');

        $activeSubscriptionLevels = $this->loadActiveSubscriptionLevels($userIds, $now);
        $contents = $this->loadActiveContents($sessions);
        $licenseWindows = $this->loadLicenseWindows($sessions, $contents['episode'] ?? collect());
        $validPpvKeys = $this->loadValidPayPerViewKeys($sessions, $contents, $now);

        $revokeIds = [];
        foreach ($sessions as $session) {
            if (! $this->isSessionEntitled($session, $users, $activeSubscriptionLevels, $contents, $licenseWindows, $validPpvKeys, $now)) {
                $revokeIds[] = (int) $session->id;
            }
        }

        return $revokeIds;
    }

    /** @return array<int, int> */
    private function loadActiveSubscriptionLevels(array $userIds, Carbon $now): array
    {
        if ($userIds === []) {
            return [];
        }

        $activeStatus = config('constant.SUBSCRIPTION_STATUS.ACTIVE', 'active');
        $levels = [];

        $subscriptions = Subscription::query()
            ->with('plan:id,level')
            ->whereIn('user_id', $userIds)
            ->where('status', $activeStatus)
            ->where(function ($query) use ($now): void {
                $query->whereNull('end_date')->orWhere('end_date', '>=', $now);
            })
            ->get(['id', 'user_id', 'plan_id', 'level']);

        foreach ($subscriptions as $subscription) {
            $userId = (int) $subscription->user_id;
            $level = (int) ($subscription->plan?->level ?? $subscription->level ?? 0);
            $levels[$userId] = max($levels[$userId] ?? 0, $level);
        }

        return $levels;
    }

    /** @return array{movie: Collection, tvshow: Collection, episode: Collection, video: Collection} */
    private function loadActiveContents(Collection $sessions): array
    {
        $idsByType = [
            'movie' => [],
            'tvshow' => [],
            'episode' => [],
            'video' => [],
        ];

        foreach ($sessions as $session) {
            $type = (string) $session->content_type;
            if (array_key_exists($type, $idsByType)) {
                $idsByType[$type][] = $session->content_id;
            }
        }

        $entertainmentIds = array_values(array_unique(array_merge($idsByType['movie'], $idsByType['tvshow'])));
        $entertainments = $entertainmentIds === []
            ? collect()
            : Entertainment::query()
                ->with('plan:id,level')
                ->whereIn('id', $entertainmentIds)
                ->where('status', 1)
                ->get(['id', 'type', 'movie_access', 'plan_id'])
                ->groupBy('type');

        $episodeIds = array_values(array_unique($idsByType['episode']));
        $episodes = $episodeIds === []
            ? collect()
            : Episode::query()
                ->with('plan:id,level')
                ->whereIn('id', $episodeIds)
                ->where('status', 1)
                ->get(['id', 'entertainment_id', 'access', 'plan_id'])
                ->keyBy('id');

        $videoIds = array_values(array_unique($idsByType['video']));
        $videos = $videoIds === []
            ? collect()
            : Video::query()
                ->with('plan:id,level')
                ->whereIn('id', $videoIds)
                ->where('status', 1)
                ->get(['id', 'access', 'plan_id'])
                ->keyBy('id');

        return [
            'movie' => ($entertainments->get('movie') ?? collect())->keyBy('id'),
            'tvshow' => ($entertainments->get('tvshow') ?? collect())->keyBy('id'),
            'episode' => $episodes,
            'video' => $videos,
        ];
    }

    private function loadLicenseWindows(Collection $sessions, Collection $episodes): Collection
    {
        $pairs = [];

        foreach ($sessions as $session) {
            $licenseType = match ((string) $session->content_type) {
                'movie', 'tvshow' => 'entertainment',
                'episode' => 'episode',
                'video' => 'video',
                default => null,
            };

            if ($licenseType === null) {
                continue;
            }

            $contentId = (string) $session->content_id;
            $pairs["{$licenseType}:{$contentId}"] = [$licenseType, $contentId];

            if ($session->content_type === 'episode') {
                $episode = $episodes->get($session->content_id);
                if ($episode && $episode->entertainment_id) {
                    $parentId = (string) $episode->entertainment_id;
                    $pairs["entertainment:{$parentId}"] = ['entertainment', $parentId];
                }
            }
        }

        if ($pairs === []) {
            return collect();
        }

        return ContentLicenseWindow::query()
            ->where(function ($query) use ($pairs): void {
                foreach ($pairs as [$type, $id]) {
                    $query->orWhere(function ($pairQuery) use ($type, $id): void {
                        $pairQuery->where('content_type', $type)->where('content_id', $id);
                    });
                }
            })
            ->get()
            ->keyBy(fn (ContentLicenseWindow $window): string => "{$window->content_type}:{$window->content_id}");
    }

    /** @return array<string, true> */
    private function loadValidPayPerViewKeys(Collection $sessions, array $contents, Carbon $now): array
    {
        $ppvUserIds = [];
        $ppvContentIds = [];

        foreach ($sessions as $session) {
            $type = (string) $session->content_type;
            $content = isset($contents[$type]) ? $contents[$type]->get($session->content_id) : null;
            if (! $content) {
                continue;
            }

            $access = strtolower((string) ($content->movie_access ?? $content->access ?? ''));
            if (in_array($access, ['pay-per-view', 'unlock'], true)) {
                $ppvUserIds[] = (int) $session->user_id;
                $ppvContentIds[] = $session->content_id;
            }
        }

        $ppvUserIds = array_values(array_unique($ppvUserIds));
        $ppvContentIds = array_values(array_unique($ppvContentIds));

        if ($ppvUserIds === [] || $ppvContentIds === []) {
            return [];
        }

        $rows = PayPerView::query()
            ->whereIn('user_id', $ppvUserIds)
            ->whereIn('movie_id', $ppvContentIds)
            ->whereExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('payperviewstransactions')
                    ->whereColumn('payperviewstransactions.pay_per_view_id', 'pay_per_views.id')
                    ->where(function ($transaction): void {
                        $transaction->where(function ($free): void {
                            $free->where('payperviewstransactions.payment_type', 'free')
                                ->where('payperviewstransactions.amount', 0);
                        })->orWhereExists(function ($receipt): void {
                            $receipt->selectRaw('1')
                                ->from('verified_payments')
                                ->whereColumn('verified_payments.gateway', 'payperviewstransactions.payment_type')
                                ->whereColumn('verified_payments.provider_reference', 'payperviewstransactions.transaction_id')
                                ->whereColumn('verified_payments.user_id', 'payperviewstransactions.user_id')
                                ->where('verified_payments.purchase_type', 'pay_per_view')
                                ->where('verified_payments.fulfillment_type', 'pay_per_view')
                                ->whereColumn('verified_payments.fulfillment_id', 'payperviewstransactions.pay_per_view_id')
                                ->whereNotNull('verified_payments.fulfilled_at');
                        });
                    });
            })
            ->where(function ($query) use ($now): void {
                $query->whereNull('view_expiry_date')->orWhere('view_expiry_date', '>', $now);
            })
            ->get(['user_id', 'movie_id', 'type']);

        $keys = [];
        foreach ($rows as $row) {
            $keys["{$row->user_id}:{$row->type}:{$row->movie_id}"] = true;
        }

        return $keys;
    }

    private function isSessionEntitled(
        object $session,
        Collection $users,
        array $activeSubscriptionLevels,
        array $contents,
        Collection $licenseWindows,
        array $validPpvKeys,
        Carbon $now
    ): bool {
        $user = $users->get($session->user_id);
        if (! $user || (int) $user->status !== 1 || (int) $user->is_banned !== 0) {
            return false;
        }

        $type = (string) $session->content_type;
        $content = isset($contents[$type]) ? $contents[$type]->get($session->content_id) : null;
        if (! $content) {
            return false;
        }

        if (! $this->isWithinLicenseWindows($type, $content, $licenseWindows, $now)) {
            return false;
        }

        $access = strtolower((string) ($content->movie_access ?? $content->access ?? ''));
        if ($access === 'free') {
            return true;
        }

        if (in_array($access, ['pay-per-view', 'unlock'], true)) {
            return isset($validPpvKeys["{$session->user_id}:{$type}:{$session->content_id}"]);
        }

        if (in_array($access, ['paid', 'premium', 'subscription'], true)) {
            $subscriberLevel = $activeSubscriptionLevels[(int) $session->user_id] ?? null;
            if ($subscriberLevel === null) {
                return false;
            }

            $requiredLevel = (int) ($content->plan?->level ?? 0);

            return $subscriberLevel >= $requiredLevel;
        }

        return false;
    }

    private function isWithinLicenseWindows(string $type, object $content, Collection $licenseWindows, Carbon $now): bool
    {
        $licenseType = match ($type) {
            'movie', 'tvshow' => 'entertainment',
            'episode' => 'episode',
            'video' => 'video',
        };

        $windowsToCheck = [];
        if ($type === 'episode' && $content->entertainment_id) {
            $parentWindow = $licenseWindows->get("entertainment:{$content->entertainment_id}");
            if ($parentWindow) {
                $windowsToCheck[] = $parentWindow;
            }
        }

        $ownWindow = $licenseWindows->get("{$licenseType}:{$content->id}");
        if ($ownWindow) {
            $windowsToCheck[] = $ownWindow;
        }

        foreach ($windowsToCheck as $window) {
            if (($window->starts_at && $window->starts_at->greaterThan($now))
                || ($window->ends_at && $window->ends_at->lessThanOrEqualTo($now))
                || ($window->starts_at && $window->ends_at && $window->ends_at->lessThanOrEqualTo($window->starts_at))) {
                return false;
            }
        }

        return true;
    }
}
