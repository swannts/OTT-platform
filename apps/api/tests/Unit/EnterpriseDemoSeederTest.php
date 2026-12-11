<?php

declare(strict_types=1);

namespace Tests\Unit;

use Database\Seeders\Demo\DemoContext;
use Database\Seeders\Demo\DemoIntegrityValidator;
use Database\Seeders\Demo\EnterpriseDemoDataSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

final class EnterpriseDemoSeederTest extends TestCase
{
    use DatabaseTransactions;

    public function test_demo_context_refuses_production_database_name(): void
    {
        $default = config('database.default');
        $original = config("database.connections.{$default}.database");
        config(["database.connections.{$default}.database" => 'noor_production']);

        try {
            $this->expectException(LogicException::class);
            new DemoContext(datasetId: 'test-prod-guard');
        } finally {
            config(["database.connections.{$default}.database" => $original]);
        }
    }

    public function test_small_profile_seed_is_idempotent_and_passes_integrity_validator(): void
    {
        config(['app.demo_seed_password' => 'demopass']);

        /** @var EnterpriseDemoDataSeeder $seeder */
        $seeder = app(EnterpriseDemoDataSeeder::class);
        $first = $seeder->run(
            profile: 'small',
            seed: 2026,
            asOf: '2026-12-09',
            datasetId: 'test-demo-unit',
            skipMedia: true,
            skipAnalytics: true,
        );

        $this->assertCount(14, $first['completed_modules']);
        $usersAfterFirst = DB::table('demo_seed_ownership')->where('dataset_id', 'test-demo-unit')->where('table_name', 'users')->count();
        $glCreatedBefore = DB::table('finance_gl_accounts')->where('code', '1000')->value('created_at');

        // Repeat run must not duplicate ownership or business records and must preserve reference timestamps
        $seeder->run(
            profile: 'small',
            seed: 2026,
            asOf: '2026-12-10',
            datasetId: 'test-demo-unit',
            skipMedia: true,
            skipAnalytics: true,
        );

        $usersAfterSecond = DB::table('demo_seed_ownership')->where('dataset_id', 'test-demo-unit')->where('table_name', 'users')->count();
        $this->assertSame($usersAfterFirst, $usersAfterSecond);
        $this->assertSame($glCreatedBefore, DB::table('finance_gl_accounts')->where('code', '1000')->value('created_at'));

        $validation = app(DemoIntegrityValidator::class)->validate('test-demo-unit');
        $this->assertTrue($validation['passed'], json_encode($validation['violations']));
    }
}
