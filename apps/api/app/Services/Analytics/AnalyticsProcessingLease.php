<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Coordinates exclusive lock ownership, fencing generation tokens, and lease
 * expiry across analytics incremental rollups, staged backfills, pruning/pseudonymization,
 * and customer privacy deletion mutations.
 */
final class AnalyticsProcessingLease
{
    public const LOCK_KEY = 'analytics-rollup';

    /** @return array{owner: string, generation: int, operation: string}|null */
    public function acquire(string $operation = 'analytics_rollup', int $ttlMinutes = 20): ?array
    {
        if (! Schema::hasTable('analytics_rollup_leases')) {
            return null;
        }

        $owner = (string) Str::uuid7();
        $now = now('UTC');

        $lease = DB::transaction(function () use ($owner, $now, $ttlMinutes, $operation): ?array {
            DB::table('analytics_rollup_leases')->insertOrIgnore([
                'lock_key' => self::LOCK_KEY,
                'owner_token' => null,
                'generation' => 0,
                'expires_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $row = DB::table('analytics_rollup_leases')
                ->where('lock_key', self::LOCK_KEY)
                ->lockForUpdate()
                ->first();
            if ($row && $row->owner_token !== null && Carbon::parse((string) $row->expires_at, 'UTC')->isAfter($now)) {
                return null;
            }

            $generation = (int) ($row->generation ?? 0) + 1;
            DB::table('analytics_rollup_leases')
                ->where('lock_key', self::LOCK_KEY)
                ->update([
                    'owner_token' => $owner,
                    'generation' => $generation,
                    'expires_at' => $now->copy()->addMinutes(max(1, $ttlMinutes)),
                    'updated_at' => $now,
                ]);

            return [
                'owner' => $owner,
                'generation' => $generation,
                'operation' => $operation,
            ];
        });

        if ($lease !== null && Schema::hasTable('analytics_aggregation_runs')) {
            // Only expire stale running records once an exclusive lease is acquired
            // so crashed workers become resumable by subsequent owners.
            DB::table('analytics_aggregation_runs')
                ->whereIn('job_name', ['analytics_rollup_incremental', 'analytics_rollup_backfill'])
                ->where('status', 'running')
                ->where('started_at', '<', $now->copy()->subMinutes(20))
                ->update([
                    'status' => 'failed',
                    'error_message' => 'Worker lease expired; the run can be safely resumed.',
                    'finished_at' => $now,
                    'updated_at' => $now,
                ]);
        }

        return $lease;
    }

    /** @return array{owner: string, generation: int, operation: string}|null */
    public function acquireWithWait(string $operation, int $ttlMinutes = 10, int $maxWaitMs = 3000): ?array
    {
        $deadline = microtime(true) + max(0, $maxWaitMs) / 1000.0;
        do {
            $lease = $this->acquire($operation, $ttlMinutes);
            if ($lease !== null) {
                return $lease;
            }
            if (microtime(true) >= $deadline) {
                break;
            }
            usleep(150_000);
        } while (true);

        return null;
    }

    /** The caller must invoke this inside the transaction that protects its aggregate writes. */
    public function assertAndRenew(array $lease, int $ttlMinutes = 20): void
    {
        $row = DB::table('analytics_rollup_leases')
            ->where('lock_key', self::LOCK_KEY)
            ->lockForUpdate()
            ->first();
        $now = now('UTC');

        if (! $row
            || $row->owner_token === null
            || ! hash_equals((string) $row->owner_token, (string) ($lease['owner'] ?? ''))
            || (int) $row->generation !== (int) ($lease['generation'] ?? -1)
            || ! Carbon::parse((string) $row->expires_at, 'UTC')->isAfter($now)) {
            throw new \RuntimeException('Analytics processing lease was lost before mutation commit.');
        }

        DB::table('analytics_rollup_leases')
            ->where('lock_key', self::LOCK_KEY)
            ->where('owner_token', $lease['owner'])
            ->where('generation', $lease['generation'])
            ->update([
                'expires_at' => $now->copy()->addMinutes(max(1, $ttlMinutes)),
                'updated_at' => $now,
            ]);
    }

    public function release(array $lease): void
    {
        if (! Schema::hasTable('analytics_rollup_leases')) {
            return;
        }

        DB::table('analytics_rollup_leases')
            ->where('lock_key', self::LOCK_KEY)
            ->where('owner_token', $lease['owner'] ?? '')
            ->where('generation', (int) ($lease['generation'] ?? -1))
            ->update([
                'owner_token' => null,
                'expires_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
    }

    public function isLocked(?Carbon $nowUtc = null): bool
    {
        if (! Schema::hasTable('analytics_rollup_leases')) {
            return false;
        }

        $now = $nowUtc ?? now('UTC');

        return DB::table('analytics_rollup_leases')
            ->where('lock_key', self::LOCK_KEY)
            ->whereNotNull('owner_token')
            ->where('expires_at', '>', $now)
            ->exists();
    }
}
