<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Classifies analytics viewer identities and detects historical pseudonymization
 * boundaries so distinct-viewer counts are never misleadingly merged across
 * incompatible identity regimes.
 */
final class ViewerIdentityPolicy
{
    public const PREFIX_IDENTIFIABLE = 'user:';
    public const PREFIX_PSEUDONYM_ACTIVE = 'anon:';
    public const PREFIX_PSEUDONYM_ARCHIVED = 'anon:archived:';
    public const PREFIX_ERASED_IRREVERSIBLE = 'anon:erased:';
    public const SETTING_PSEUDONYM_CUTOFF_DATE = 'analytics_last_pseudonymization_cutoff_date';

    public function classifyViewerKey(string $viewerKey): string
    {
        if (str_starts_with($viewerKey, self::PREFIX_ERASED_IRREVERSIBLE)) {
            return 'erased_irreversible';
        }
        if (str_starts_with($viewerKey, self::PREFIX_PSEUDONYM_ARCHIVED)) {
            return 'pseudonymized_archived';
        }
        if (str_starts_with($viewerKey, self::PREFIX_PSEUDONYM_ACTIVE)) {
            return 'pseudonymized_active';
        }
        if (str_starts_with($viewerKey, self::PREFIX_IDENTIFIABLE)) {
            return 'identifiable';
        }

        return 'other';
    }

    public function recordPseudonymizationCutoff(string $dhakaDate): void
    {
        if (! Schema::hasTable('settings')) {
            return;
        }

        $existing = $this->lastPseudonymizationCutoffDate();
        $effective = ($existing !== null && $existing > $dhakaDate) ? $existing : $dhakaDate;
        $now = now('UTC');

        $row = DB::table('settings')->where('name', self::SETTING_PSEUDONYM_CUTOFF_DATE)->first();
        if ($row) {
            DB::table('settings')->where('name', self::SETTING_PSEUDONYM_CUTOFF_DATE)->update([
                'val' => $effective,
                'updated_at' => $now,
            ]);
        } else {
            DB::table('settings')->insert([
                'name' => self::SETTING_PSEUDONYM_CUTOFF_DATE,
                'val' => $effective,
                'type' => 'string',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function lastPseudonymizationCutoffDate(): ?string
    {
        if (! Schema::hasTable('settings')) {
            return null;
        }

        $val = DB::table('settings')->where('name', self::SETTING_PSEUDONYM_CUTOFF_DATE)->value('val');
        $trimmed = $val !== null ? trim((string) $val) : '';

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1 ? $trimmed : null;
    }

    /**
     * Evaluate distinct viewer continuity across $from..$to (Asia/Dhaka dates).
     * If the window contains both archived pseudonyms (anon:archived:...) and
     * active keys (user:... or non-archived anon:...), cross-date distinct counts
     * would double-count any viewer whose older records were pseudonymized while
     * recent records retain their active key. Mark cross-boundary totals non-comparable.
     *
     * @param callable(\Illuminate\Database\Query\Builder): mixed|null $scope
     * @return array{
     *   status: 'ready'|'non_comparable',
     *   distinct_viewers: int|null,
     *   identity_continuity: 'consistent'|'pseudonymization_boundary_crossed',
     *   boundary_cutoff_date: string|null,
     *   explanation: string|null
     * }
     */
    public function analyzeDistinctViewers(string $table, string $from, string $to, ?callable $scope = null): array
    {
        $cutoff = $this->lastPseudonymizationCutoffDate();

        $base = DB::table($table)->whereBetween('metric_date', [$from, $to]);
        if ($scope !== null) {
            $scope($base);
        }

        $stats = (clone $base)
            ->selectRaw("
                SUM(CASE WHEN viewer_key LIKE 'anon:archived:%' THEN 1 ELSE 0 END) as archived_rows,
                SUM(CASE WHEN viewer_key LIKE 'user:%' OR (viewer_key LIKE 'anon:%' AND viewer_key NOT LIKE 'anon:archived:%' AND viewer_key NOT LIKE 'anon:erased:%') THEN 1 ELSE 0 END) as active_rows,
                COUNT(DISTINCT viewer_key) as distinct_count
            ")
            ->first();

        $hasArchived = (int) ($stats->archived_rows ?? 0) > 0;
        $hasActive = (int) ($stats->active_rows ?? 0) > 0;

        if ($hasArchived && $hasActive) {
            return [
                'status' => 'non_comparable',
                'distinct_viewers' => null,
                'identity_continuity' => 'pseudonymization_boundary_crossed',
                'boundary_cutoff_date' => $cutoff,
                'explanation' => 'Reporting window spans an archival pseudonymization boundary mixing archived pseudonyms and active viewer identities; single-day figures remain valid, while cross-period distinct viewer deduplication is marked non-comparable.',
            ];
        }

        return [
            'status' => 'ready',
            'distinct_viewers' => (int) ($stats->distinct_count ?? 0),
            'identity_continuity' => 'consistent',
            'boundary_cutoff_date' => $cutoff,
            'explanation' => null,
        ];
    }

    /**
     * Variant for raw event tables indexed by UTC occurred_at rather than metric_date.
     *
     * @return array{
     *   status: 'ready'|'non_comparable',
     *   distinct_viewers: int|null,
     *   identity_continuity: 'consistent'|'pseudonymization_boundary_crossed',
     *   boundary_cutoff_date: string|null,
     *   explanation: string|null
     * }
     */
    public function analyzeDistinctViewersByOccurredAt(string $table, string $startUtc, string $endUtc): array
    {
        $cutoff = $this->lastPseudonymizationCutoffDate();

        $stats = DB::table($table)
            ->whereBetween('occurred_at', [$startUtc, $endUtc])
            ->selectRaw("
                SUM(CASE WHEN viewer_key LIKE 'anon:archived:%' THEN 1 ELSE 0 END) as archived_rows,
                SUM(CASE WHEN viewer_key LIKE 'user:%' OR (viewer_key LIKE 'anon:%' AND viewer_key NOT LIKE 'anon:archived:%' AND viewer_key NOT LIKE 'anon:erased:%') THEN 1 ELSE 0 END) as active_rows,
                COUNT(DISTINCT viewer_key) as distinct_count
            ")
            ->first();

        $hasArchived = (int) ($stats->archived_rows ?? 0) > 0;
        $hasActive = (int) ($stats->active_rows ?? 0) > 0;

        if ($hasArchived && $hasActive) {
            return [
                'status' => 'non_comparable',
                'distinct_viewers' => null,
                'identity_continuity' => 'pseudonymization_boundary_crossed',
                'boundary_cutoff_date' => $cutoff,
                'explanation' => 'Reporting window spans an archival pseudonymization boundary mixing archived pseudonyms and active viewer identities; distinct viewer count is non-comparable.',
            ];
        }

        return [
            'status' => 'ready',
            'distinct_viewers' => (int) ($stats->distinct_count ?? 0),
            'identity_continuity' => 'consistent',
            'boundary_cutoff_date' => $cutoff,
            'explanation' => null,
        ];
    }
}
