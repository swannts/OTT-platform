<?php

namespace App\Jobs;

use App\Services\Content\CatalogImportRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

final class RunCatalogImportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [30, 120];

    public function __construct(public readonly string $runId) {}

    public function handle(CatalogImportRunner $runner): void
    {
        $runner->run($this->runId, $this->attempts());
    }

    public function failed(Throwable $exception): void
    {
        app(CatalogImportRunner::class)->fail($this->runId, $this->attempts());
    }
}
