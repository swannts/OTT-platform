<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Database\Seeders\Demo\DemoContext;
use Database\Seeders\Demo\DemoIntegrityValidator;
use Database\Seeders\Demo\EnterpriseDemoDataSeeder;
use Illuminate\Console\Command;

final class DemoSeedCommand extends Command
{
    protected $signature = 'demo:seed
        {--profile=small : Dataset profile (small|standard|large)}
        {--seed=2026 : Deterministic random seed}
        {--as-of= : Reference date in Asia/Dhaka (YYYY-MM-DD)}
        {--days= : Historical days to simulate}
        {--dataset=noor-enterprise-demo-v1 : Dataset ownership identifier}
        {--module= : Run only a specific demo module after reference/org}
        {--skip-media : Skip media asset fixture seeding}
        {--skip-analytics : Skip analytics rollup and alert evaluation}
        {--dry-run : Validate environment and show planned volumes without writing}';

    protected $description = 'Seed a deterministic, relationally consistent enterprise OTT demo dataset (local/testing only)';

    public function handle(EnterpriseDemoDataSeeder $seeder, DemoIntegrityValidator $validator): int
    {
        $profile = (string) $this->option('profile');
        if (! in_array($profile, ['small', 'standard', 'large'], true)) {
            $this->error("Unsupported profile '{$profile}'. Use small, standard, or large.");

            return self::FAILURE;
        }

        $seed = (int) $this->option('seed');
        $asOf = $this->option('as-of') ? (string) $this->option('as-of') : null;
        $days = $this->option('days') ? (int) $this->option('days') : null;
        $datasetId = (string) $this->option('dataset');

        $ctx = new DemoContext($datasetId, '1.0', $profile, $seed, $asOf, $days);

        if ($this->option('dry-run')) {
            $this->info('Dry-run validated environment and configuration.');
            $this->line(json_encode([
                'dataset_id' => $ctx->datasetId,
                'profile' => $ctx->profile,
                'seed' => $ctx->seed,
                'as_of_dhaka' => $ctx->asOfDhaka->toDateString(),
                'planned_volumes' => $ctx->profileConfig(),
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $result = $seeder->run(
            profile: $profile,
            seed: $seed,
            asOf: $asOf,
            days: $days,
            datasetId: $datasetId,
            onlyModule: $this->option('module') ? (string) $this->option('module') : null,
            skipMedia: (bool) $this->option('skip-media'),
            skipAnalytics: (bool) $this->option('skip-analytics'),
        );

        $validation = $validator->validate($datasetId);
        $this->info(json_encode(['seed' => $result, 'validation' => $validation], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return $validation['passed'] ? self::SUCCESS : self::FAILURE;
    }
}
