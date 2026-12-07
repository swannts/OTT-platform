<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PruneAnalyticsEvents extends Command
{
    protected $signature = 'analytics:prune-events {--days=90 : Retain events newer than this many days}';

    protected $description = 'Prune playback diagnostic events and visitor analytics events older than the retention window.';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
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

        $this->info("Pruned {$diagnosticDeleted} playback diagnostic event(s) and {$visitorDeleted} visitor analytics event(s) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
