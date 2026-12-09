<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Database\Seeders\Demo\DemoIntegrityValidator;
use Illuminate\Console\Command;

final class DemoVerifyCommand extends Command
{
    protected $signature = 'demo:verify {--dataset=noor-enterprise-demo-v1 : Dataset identifier}';

    protected $description = 'Verify relational, financial, chronological, and analytics integrity of demo data';

    public function handle(DemoIntegrityValidator $validator): int
    {
        $res = $validator->validate((string) $this->option('dataset'));
        $this->line(json_encode($res, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return $res['passed'] ? self::SUCCESS : self::FAILURE;
    }
}
