<?php

namespace App\Console\Commands;

use App\Services\Media\MultipartUploadRecoveryService;
use Illuminate\Console\Command;

class RecoverInterruptedMultipartUploads extends Command
{
    protected $signature = 'media:recover-multipart-uploads {--limit=100 : Maximum number of interrupted sessions to reconcile}';

    protected $description = 'Recover interrupted S3/R2 multipart upload completions with expired leases.';

    public function handle(MultipartUploadRecoveryService $recovery): int
    {
        $summary = $recovery->recoverInterrupted((int) $this->option('limit'));

        $this->info(sprintf(
            'Multipart upload recovery complete: %d completed, %d released, %d failed, %d expired, %d skipped.',
            $summary['completed'],
            $summary['released'],
            $summary['failed'],
            $summary['expired'],
            $summary['skipped'],
        ));

        return self::SUCCESS;
    }
}
