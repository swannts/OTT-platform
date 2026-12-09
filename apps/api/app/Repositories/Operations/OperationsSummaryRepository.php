<?php

namespace App\Repositories\Operations;

use App\Contracts\Repositories\OperationsSummaryRepositoryInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class OperationsSummaryRepository implements OperationsSummaryRepositoryInterface
{
    public function getMediaSummary(): array
    {
        $assetsAvailable = Schema::hasTable('media_assets');
        $jobsAvailable = Schema::hasTable('media_processing_jobs');
        $assetStatuses = $assetsAvailable
            ? DB::table('media_assets')->whereNull('deleted_at')->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status')
            : collect();
        $jobStatuses = $jobsAvailable
            ? DB::table('media_processing_jobs')->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status')
            : collect();
        $baseAssets = $assetsAvailable ? DB::table('media_assets')->whereNull('deleted_at') : null;
        $storageByCategory = $assetsAvailable && Schema::hasColumn('media_assets', 'category')
            ? DB::table('media_assets')->whereNull('deleted_at')->selectRaw('category, SUM(size_bytes) AS bytes')->groupBy('category')->pluck('bytes', 'category')
            : null;
        $hasDisplayName = $assetsAvailable && Schema::hasColumn('media_assets', 'display_name');
        $recentUploadColumns = ['id', 'original_name', 'status', 'size_bytes', 'created_at'];
        if ($hasDisplayName) {
            $recentUploadColumns[] = 'display_name';
        }
        $recentFailureColumns = ['jobs.id', 'jobs.media_asset_id', 'jobs.failure_code', 'jobs.updated_at', 'assets.original_name'];
        if ($hasDisplayName) {
            $recentFailureColumns[] = 'assets.display_name';
        }
        $recentFailures = $jobsAvailable
            ? DB::table('media_processing_jobs as jobs')
                ->join('media_assets as assets', 'assets.id', '=', 'jobs.media_asset_id')
                ->where('jobs.status', 'failed')
                ->whereNull('assets.deleted_at')
                ->orderByDesc('jobs.updated_at')
                ->limit(8)
                ->get($recentFailureColumns)
            : null;

        return [
            'published_videos' => $this->countWhere('videos', 'status', 1),
            'published_catalog_items' => $this->countWhere('entertainments', 'status', 1),
            'pending_reviews' => $this->countWhere('admin_content_review_submissions', 'status', 'in_review'),
            'total_assets' => $assetsAvailable ? (int) (clone $baseAssets)->count() : null,
            'uploaded_assets' => $assetStatuses['uploaded'] ?? ($assetsAvailable ? 0 : null),
            'queued_assets' => $assetStatuses['queued'] ?? ($assetsAvailable ? 0 : null),
            'processing_assets' => $assetStatuses['processing'] ?? ($assetsAvailable ? 0 : null),
            'ready_assets' => $assetStatuses['ready'] ?? ($assetsAvailable ? 0 : null),
            'failed_assets' => $assetStatuses['failed'] ?? ($assetsAvailable ? 0 : null),
            'awaiting_quality_review' => $assetsAvailable && Schema::hasColumn('media_assets', 'quality_status')
                ? (clone $baseAssets)->whereIn('quality_status', ['pending_inspection', 'awaiting_manual_review'])->count() : null,
            'archived_assets' => $assetsAvailable ? DB::table('media_assets')->whereNotNull('deleted_at')->count() : null,
            'active_processing_jobs' => $jobStatuses['processing'] ?? ($jobsAvailable ? 0 : null),
            'queued_processing_jobs' => $jobStatuses['queued'] ?? ($jobsAvailable ? 0 : null),
            'failed_processing_jobs' => $jobStatuses['failed'] ?? ($jobsAvailable ? 0 : null),
            'source_storage_bytes_estimated' => $assetsAvailable ? (int) (clone $baseAssets)->sum('size_bytes') : null,
            'storage_by_category_bytes_estimated' => $storageByCategory,
            'recent_uploads' => $assetsAvailable ? (clone $baseAssets)->orderByDesc('created_at')->limit(8)->get($recentUploadColumns) : null,
            'recent_processing_failures' => $recentFailures,
            'storage_usage_kind' => 'application metadata estimate; not provider-reported object storage usage',
        ];
    }

    public function getSubscriptionsSummary(): array
    {
        $currentSubscriptions = DB::table('subscriptions')
            ->join('users', 'users.id', '=', 'subscriptions.user_id')
            ->where('subscriptions.status', 'active')
            ->whereNull('subscriptions.deleted_at')
            ->whereNull('users.deleted_at')
            ->where('users.status', 1)
            ->where('users.is_banned', false)
            ->where(function ($query): void {
                $query->whereNull('subscriptions.end_date')->orWhere('subscriptions.end_date', '>', now('UTC'));
            });

        return [
            'plans' => Schema::hasTable('plan') ? DB::table('plan')->count() : 0,
            'active_subscriptions' => (clone $currentSubscriptions)->count(),
            'subscribed_accounts' => (clone $currentSubscriptions)->where(function ($query): void {
                $query->where('subscriptions.is_trial', false)->orWhereNull('subscriptions.is_trial');
            })->distinct()->count('subscriptions.user_id'),
            'trial_subscribers' => (clone $currentSubscriptions)->where('subscriptions.is_trial', true)->distinct()->count('subscriptions.user_id'),
        ];
    }

    public function getFinanceSummary(): array
    {
        $transactionTables = ['subscriptions_transactions', 'payperviewstransactions'];
        $available = array_values(array_filter($transactionTables, fn (string $table): bool => Schema::hasTable($table)));

        return [
            'transaction_tables_available' => count($available),
            'payment_records' => array_sum(array_map(fn (string $table): int => DB::table($table)->count(), $available)),
        ];
    }

    public function getMarketingSummary(): array
    {
        return [
            'banners' => Schema::hasTable('banners') ? DB::table('banners')->count() : 0,
            'notification_templates' => Schema::hasTable('notification_templates') ? DB::table('notification_templates')->count() : 0,
        ];
    }

    public function getAnalyticsSummary(): array
    {
        return [
            'customer_accounts' => $this->countWhere('users', 'user_type', 'user'),
            'subscribed_accounts' => $this->countWhere('users', 'is_subscribe', 1),
            'published_movies' => $this->countWhere('entertainments', 'status', 1, 'movie'),
            'published_series' => $this->countWhere('entertainments', 'status', 1, 'tvshow'),
        ];
    }

    public function getOperationsHealth(): array
    {
        $database = 'ok';
        try {
            DB::select('select 1');
        } catch (\Throwable) {
            $database = 'unavailable';
        }

        return [
            'application' => 'ok',
            'database' => $database,
            'failed_jobs' => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : null,
            'queued_jobs' => Schema::hasTable('jobs') ? DB::table('jobs')->count() : null,
        ];
    }

    private function countWhere(string $table, string $column, mixed $value, ?string $type = null): int
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return 0;
        }
        $query = DB::table($table)->where($column, $value);
        if ($type !== null && Schema::hasColumn($table, 'type')) {
            $query->where('type', $type);
        }
        if (Schema::hasColumn($table, 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        return $query->count();
    }
}
