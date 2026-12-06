<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class PublishCdnSessionRevocations extends Command
{
    protected $signature = 'cdn:publish-revocations {--limit=100}';

    protected $description = 'Deliver durable playback session revocations to Cloudflare KV.';

    public function handle(): int
    {
        if (strtolower(trim((string) config('media.cdn_provider'))) !== 'cloudflare') {
            return self::SUCCESS;
        }
        // Close sessions for suspended accounts or users whose paid entitlement
        // has been revoked; the playback_sessions trigger durably enqueues them.
        DB::table('playback_sessions')->join('users', 'users.id', '=', 'playback_sessions.user_id')
            ->whereNull('playback_sessions.ended_at')
            ->where(function ($query): void {
                $query->where('users.status', '!=', 1)->orWhere('users.is_banned', 1);
            })->update(['playback_sessions.ended_at' => now(), 'playback_sessions.updated_at' => now()]);

        // A lost paid entitlement invalidates already issued playback sessions.
        DB::table('playback_sessions')->whereNull('ended_at')
            ->whereExists(function ($query): void {
                $query->selectRaw('1')->from('subscriptions')
                    ->whereColumn('subscriptions.user_id', 'playback_sessions.user_id')
                    ->whereNull('subscriptions.deleted_at');
            })->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('subscriptions')
                    ->whereColumn('subscriptions.user_id', 'playback_sessions.user_id')
                    ->whereNull('subscriptions.deleted_at')->where('subscriptions.status', 'active')
                    ->where(function ($active): void {
                        $active->whereNull('subscriptions.end_date')->orWhere('subscriptions.end_date', '>', now());
                    });
            })->update(['ended_at' => now(), 'updated_at' => now()]);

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
}
