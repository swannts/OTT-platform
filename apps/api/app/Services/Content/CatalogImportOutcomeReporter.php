<?php

namespace App\Services\Content;

use Illuminate\Support\Facades\DB;

final class CatalogImportOutcomeReporter
{
    public function record(string $runId, string $claimToken, int $total, int $successful, int $failed): void
    {
        DB::table('catalog_import_runs')
            ->where('id', $runId)
            ->where('status', 'processing')
            ->where('claim_token', $claimToken)
            ->update([
                'total_rows' => max(0, $total),
                'successful_rows' => max(0, $successful),
                'failed_rows' => max(0, $failed),
                'updated_at' => now(),
            ]);
    }
}
