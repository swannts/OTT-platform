<?php

namespace App\Jobs\Concerns;

use App\Services\Content\CatalogImportOutcomeReporter;
use Illuminate\Support\Facades\Log;
use Throwable;

trait ReportsCatalogImportOutcomes
{
    protected ?string $catalogImportRunId = null;
    protected ?string $catalogImportClaimToken = null;

    protected function reportCatalogImportOutcomes(int $total, int $successful, int $failed): void
    {
        if ($this->catalogImportRunId === null || $this->catalogImportClaimToken === null) {
            return;
        }

        try {
            app(CatalogImportOutcomeReporter::class)->record(
                $this->catalogImportRunId,
                $this->catalogImportClaimToken,
                $total,
                $successful,
                $failed,
            );
        } catch (Throwable $exception) {
            Log::warning('Catalog import row totals could not be recorded.', [
                'run_id' => $this->catalogImportRunId,
                'exception' => $exception::class,
            ]);
        }
    }
}
