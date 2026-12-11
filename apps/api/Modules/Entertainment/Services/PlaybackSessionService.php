<?php

namespace Modules\Entertainment\Services;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Subscriptions\Models\Subscription;
use Modules\Subscriptions\Services\PlanEntitlementSnapshot;

class PlaybackSessionService
{
    private const HEARTBEAT_TTL_SECONDS = 120;

    /** @return array{session_id:string, expires_at:string, media_version:string, viewer_key:string} */
    public function start(User $user, PersonalAccessToken $token, int $profileId, string $contentId, string $contentType, ?string $mediaVersion = null): array
    {
        return DB::transaction(function () use ($user, $token, $profileId, $contentId, $contentType, $mediaVersion): array {
            // Serialize starts per account so simultaneous requests cannot exceed the limit.
            $account = DB::table('users')->where('id', $user->id)->lockForUpdate()->first();
            if (! $account || (int) $account->status !== 1 || (int) $account->is_banned !== 0) {
                throw new AuthorizationException('This account is not eligible for playback.');
            }

            $viewerKey = 'user:'.$user->id;
            $resolvedMediaVersion = ($mediaVersion !== null && trim($mediaVersion) !== '') ? trim($mediaVersion) : 'v1';
            $hasViewerCol = Schema::hasColumn('playback_sessions', 'viewer_key');
            $hasVersionCol = Schema::hasColumn('playback_sessions', 'media_version');

            $now = now();
            DB::table('playback_sessions')
                ->where('user_id', $user->id)
                ->whereNull('ended_at')
                ->where('expires_at', '<=', $now)
                ->update(['ended_at' => $now, 'updated_at' => $now]);

            $active = DB::table('playback_sessions')
                ->where('user_id', $user->id)
                ->whereNull('ended_at')
                ->where('expires_at', '>', $now)
                ->where('device_token_id', $token->getKey())
                ->where('profile_id', $profileId)
                ->where('content_id', $contentId)
                ->where('content_type', $contentType)
                ->lockForUpdate()
                ->first();

            // Do not silently reuse an active session bound to a different media version.
            if ($active && $hasVersionCol && ! empty($active->media_version) && (string) $active->media_version !== $resolvedMediaVersion) {
                DB::table('playback_sessions')->where('id', $active->id)->update([
                    'ended_at' => $now,
                    'updated_at' => $now,
                ]);
                $active = null;
            }

            if (! $active) {
                $limit = $this->concurrentStreamLimit($user);
                $activeCount = DB::table('playback_sessions')
                    ->where('user_id', $user->id)
                    ->whereNull('ended_at')
                    ->where('expires_at', '>', $now)
                    ->count();
                if ($activeCount >= $limit) {
                    throw new AuthorizationException('The simultaneous stream limit has been reached.');
                }

                $sessionId = (string) Str::uuid();
                $insertRow = [
                    'session_id' => $sessionId,
                    'user_id' => $user->id,
                    'device_token_id' => $token->getKey(),
                    'profile_id' => $profileId,
                    'content_id' => $contentId,
                    'content_type' => $contentType,
                    'last_heartbeat_at' => $now,
                    'expires_at' => $now->copy()->addSeconds(self::HEARTBEAT_TTL_SECONDS),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if ($hasViewerCol) {
                    $insertRow['viewer_key'] = $viewerKey;
                }
                if ($hasVersionCol) {
                    $insertRow['media_version'] = $resolvedMediaVersion;
                }
                DB::table('playback_sessions')->insert($insertRow);
            } else {
                $sessionId = $active->session_id;
                $updateRow = [
                    'last_heartbeat_at' => $now,
                    'expires_at' => $now->copy()->addSeconds(self::HEARTBEAT_TTL_SECONDS),
                    'updated_at' => $now,
                ];
                if ($hasViewerCol && empty($active->viewer_key)) {
                    $updateRow['viewer_key'] = $viewerKey;
                }
                if ($hasVersionCol && ! empty($active->media_version)) {
                    $resolvedMediaVersion = (string) $active->media_version;
                } elseif ($hasVersionCol) {
                    $updateRow['media_version'] = $resolvedMediaVersion;
                }
                DB::table('playback_sessions')->where('id', $active->id)->update($updateRow);
            }

            return [
                'session_id' => $sessionId,
                'expires_at' => $now->copy()->addSeconds(self::HEARTBEAT_TTL_SECONDS)->toIso8601String(),
                'media_version' => $resolvedMediaVersion,
                'viewer_key' => $viewerKey,
            ];
        }, 3);
    }

    public function heartbeat(User $user, PersonalAccessToken $token, string $sessionId): string
    {
        return DB::transaction(function () use ($user, $token, $sessionId): string {
            $account = DB::table('users')->where('id', $user->id)->lockForUpdate()->first();
            if (! $account || (int) $account->status !== 1 || (int) $account->is_banned !== 0) {
                throw new AuthorizationException('This account is not eligible for playback.');
            }

            $now = now();
            $updated = DB::table('playback_sessions')
                ->where('session_id', $sessionId)
                ->where('user_id', $user->id)
                ->where('device_token_id', $token->getKey())
                ->whereNull('ended_at')
                ->where('expires_at', '>', $now)
                ->update([
                    'last_heartbeat_at' => $now,
                    'expires_at' => $now->copy()->addSeconds(self::HEARTBEAT_TTL_SECONDS),
                    'updated_at' => $now,
                ]);

            if ($updated !== 1) {
                throw new AuthorizationException('Playback session has expired or was revoked.');
            }

            return $now->copy()->addSeconds(self::HEARTBEAT_TTL_SECONDS)->toIso8601String();
        }, 3);
    }

    /** @return array{content_type:string, content_id:string}|null Session details only when this call ended it. */
    public function end(User $user, PersonalAccessToken $token, string $sessionId): ?array
    {
        return DB::transaction(function () use ($user, $token, $sessionId): ?array {
            $session = DB::table('playback_sessions')
                ->where('session_id', $sessionId)
                ->where('user_id', $user->id)
                ->where('device_token_id', $token->getKey())
                ->lockForUpdate()
                ->first();

            if (! $session) {
                throw new AuthorizationException('Playback session has expired or was revoked.');
            }

            if ($session->ended_at) {
                return null;
            }

            DB::table('playback_sessions')->where('id', $session->id)->update([
                'ended_at' => now(),
                'updated_at' => now(),
            ]);

            return ['content_type' => (string) $session->content_type, 'content_id' => (string) $session->content_id];
        }, 3);
    }

    private function concurrentStreamLimit(User $user): int
    {
        $subscription = Subscription::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->where(fn ($query) => $query->whereNull('end_date')->orWhere('end_date', '>', now()))
            ->latest('id')
            ->first();
        $limit = PlanEntitlementSnapshot::integerLimit($subscription?->plan_type, 'simultaneous-streams')
            ?? PlanEntitlementSnapshot::integerLimit($subscription?->plan_type, 'concurrent-streams');

        return $limit === null ? 1 : min(10, $limit);
    }
}
