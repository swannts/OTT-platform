<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PruneAnalyticsEvents extends Command
{
    protected $signature = 'analytics:prune-events {--days= : Retain raw events newer than this many days (defaults to platform setting / config)} {--anonymize-only : Redact viewer PII instead of deleting processed analytics_events}';

    protected $description = 'Retain configurable windows of processed analytics events, redacting PII or pruning old raw telemetry safely.';

    public function handle(): int
    {
        $configuredDays = null;
        if (Schema::hasTable('settings')) {
            $rawSetting = DB::table('settings')->where('name', 'analytics_raw_event_retention_days')->value('val');
            if ($rawSetting !== null && is_numeric($rawSetting) && (int) $rawSetting >= 7) {
                $configuredDays = (int) $rawSetting;
            }
        }
        $daysOpt = $this->option('days');
        $days = ($daysOpt !== null && $daysOpt !== '')
            ? max(1, (int) $daysOpt)
            : max(7, (int) ($configuredDays ?? config('analytics.raw_event_retention_days', 90)));
        $cutoff = now('UTC')->subDays($days);

        $diagnosticDeleted = 0;
        if (Schema::hasTable('playback_diagnostic_events')) {
            $diagnosticDeleted = DB::table('playback_diagnostic_events')
                ->where('created_at', '<', $cutoff)
                ->delete();
        }

        $visitorDeleted = 0;
        if (Schema::hasTable('visitor_analytics_events')) {
            $visitorDeleted = DB::table('visitor_analytics_events')
                ->where('created_at', '<', $cutoff)
                ->delete();
        }

        $analyticsHandled = 0;
        if (Schema::hasTable('analytics_events')) {
            $eligible = DB::table('analytics_events')
                ->whereNotNull('processed_at')
                ->where('occurred_at', '<', $cutoff);

            if ($this->option('anonymize-only')) {
                $analyticsHandled = $eligible
                    ->where(function ($q): void {
                        $q->whereNotNull('user_id')
                            ->orWhereNotNull('profile_id')
                            ->orWhereNotNull('search_query')
                            ->orWhere('viewer_key', 'not like', 'anon:archived:%');
                    })
                    ->update([
                        'user_id' => null,
                        'profile_id' => null,
                        'search_query' => null,
                        'viewer_key' => DB::raw("CONCAT('anon:archived:', LEFT(SHA2(CONCAT(id, '|', viewer_key), 256), 24))"),
                    ]);
            } else {
                // Only prune events already aggregated into processed_at rollups so unprocessed history is never lost.
                $analyticsHandled = $eligible->delete();
            }
        }

        $actionLabel = $this->option('anonymize-only') ? 'anonymized' : 'pruned';
        $this->info("Pruned {$diagnosticDeleted} diagnostic event(s), {$visitorDeleted} visitor event(s), and {$actionLabel} {$analyticsHandled} processed analytics event(s) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
