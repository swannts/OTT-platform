<?php

namespace App\Console\Commands;

use App\Models\MediaAsset;
use App\Services\Media\BunnyMediaSynchronizationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

final class ReconcileBunnyMedia extends Command
{
    protected $signature = 'media:bunny-reconcile {--limit=50}';
    protected $description = 'Reconcile recent active Bunny Stream media records with the provider API';

    public function handle(BunnyMediaSynchronizationService $synchronizer): int
    {
        if (! app(\App\Services\Integrations\IntegrationSettingsService::class)->bunny('enabled')) return self::SUCCESS;
        $limit = min(100, max(1, (int) $this->option('limit')));
        $assets = MediaAsset::query()->where('processing_provider', 'bunny')
            ->where('upload_status', 'uploaded')->whereIn('status', ['uploaded', 'processing'])
            ->where('updated_at', '>=', now()->subDays(7))
            ->where(fn ($query) => $query->whereNull('provider_sync_attempted_at')->orWhere('provider_sync_attempted_at', '<=', now()->subMinutes(5)))
            ->orderBy('provider_sync_attempted_at')->orderBy('updated_at')->limit($limit)->get();

        foreach ($assets as $asset) {
            try {
                $synchronizer->synchronize($asset);
            } catch (\Throwable $exception) {
                Log::notice('Bunny media reconciliation attempt failed.', [
                    'media_asset_id' => $asset->id, 'exception' => $exception::class,
                ]);
            }
        }
        $this->info("Reconciled {$assets->count()} eligible Bunny media records.");
        return self::SUCCESS;
    }
}
