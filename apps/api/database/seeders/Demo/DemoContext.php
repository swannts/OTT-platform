<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Faker\Factory as FakerFactory;
use Faker\Generator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

final class DemoContext
{
    public readonly Generator $faker;
    public readonly Carbon $asOfDhaka;
    public readonly Carbon $asOfUtc;
    public readonly string $password;

    /** @var array<string, mixed> */
    public array $entities = [];

    /** @var list<array{dataset_id: string, table_name: string, record_id: string, scenario_key: ?string, created_at: string}> */
    private array $ownershipBuffer = [];

    /** @var array<string, int> */
    public array $counters = [];

    public function __construct(
        public readonly string $datasetId = 'noor-enterprise-demo-v1',
        public readonly string $datasetVersion = '1.0',
        public readonly string $profile = 'small',
        public readonly int $seed = 2026,
        ?string $asOfDate = null,
        ?int $days = null,
    ) {
        $this->assertSafeEnvironment();

        $this->password = (string) config('app.demo_seed_password');
        $this->asOfDhaka = $asOfDate
            ? Carbon::parse($asOfDate, 'Asia/Dhaka')->endOfDay()
            : Carbon::now('Asia/Dhaka')->startOfDay()->addHours(18);
        $this->asOfUtc = $this->asOfDhaka->copy()->utc();

        $this->faker = FakerFactory::create('en_US');
        $this->faker->seed($this->seed);
        mt_srand($this->seed);

        $this->entities['days'] = $days ?? $this->profileConfig()['days'];
    }

    public function assertSafeEnvironment(bool $requirePassword = true): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new LogicException('EnterpriseDemoDataSeeder may only run in local or testing environments.');
        }

        $dbName = strtolower((string) config('database.connections.'.config('database.default').'.database'));
        if ($dbName === '' || str_contains($dbName, 'prod') || str_contains($dbName, 'live')) {
            throw new LogicException("Refusing to run demo seeder against protected database '{$dbName}'.");
        }

        if ($requirePassword) {
            $password = (string) config('app.demo_seed_password');
            if ($password === '') {
                throw new RuntimeException('Set DEMO_SEED_PASSWORD before running enterprise demo seeders.');
            }
        }
    }

    /** @return array<string, int> */
    public function profileConfig(): array
    {
        return match ($this->profile) {
            'large' => [
                'customers' => 25000,
                'staff' => 100,
                'movies' => 500,
                'series' => 100,
                'seasons' => 300,
                'episodes_per_season' => 10,
                'videos' => 500,
                'channels' => 40,
                'payments' => 150000,
                'ppv' => 25000,
                'sessions' => 750000,
                'tickets' => 6000,
                'days' => 730,
            ],
            'standard' => [
                'customers' => 2500,
                'staff' => 45,
                'movies' => 150,
                'series' => 30,
                'seasons' => 75,
                'episodes_per_season' => 8,
                'videos' => 100,
                'channels' => 15,
                'payments' => 12000,
                'ppv' => 2000,
                'sessions' => 60000,
                'tickets' => 600,
                'days' => 365,
            ],
            default => [
                'customers' => 100,
                'staff' => 15,
                'movies' => 20,
                'series' => 5,
                'seasons' => 10,
                'episodes_per_season' => 6,
                'videos' => 20,
                'channels' => 3,
                'payments' => 200,
                'ppv' => 50,
                'sessions' => 1000,
                'tickets' => 30,
                'days' => 30,
            ],
        };
    }

    /**
     * Generate a deterministic UUIDv4-formatted string from dataset + seed + key.
     */
    public function deterministicUuid(string $key): string
    {
        $hash = md5("{$this->datasetId}:{$this->seed}:{$key}");
        $b = str_split($hash, 2);
        $b[6] = sprintf('%02x', (hexdec($b[6]) & 0x0f) | 0x40);
        $b[8] = sprintf('%02x', (hexdec($b[8]) & 0x3f) | 0x80);
        $hex = implode('', $b);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        );
    }

    public function track(string $table, string|int $recordId, ?string $scenario = null): void
    {
        $this->ownershipBuffer[] = [
            'dataset_id' => $this->datasetId,
            'table_name' => $table,
            'record_id' => (string) $recordId,
            'scenario_key' => $scenario,
            'created_at' => $this->asOfUtc->toDateTimeString(),
        ];

        $this->counters[$table] = ($this->counters[$table] ?? 0) + 1;

        if (count($this->ownershipBuffer) >= 500) {
            $this->flushOwnership();
        }
    }

    /**
     * Return all tracked record IDs for a table within this dataset.
     *
     * @return list<string>
     */
    public function ownedIds(string $table): array
    {
        $buffered = [];
        foreach ($this->ownershipBuffer as $row) {
            if ($row['table_name'] === $table) {
                $buffered[] = (string) $row['record_id'];
            }
        }

        $persisted = DB::table('demo_seed_ownership')
            ->where('dataset_id', $this->datasetId)
            ->where('table_name', $table)
            ->pluck('record_id')
            ->map(static fn ($id): string => (string) $id)
            ->all();

        return array_values(array_unique(array_merge($persisted, $buffered)));
    }

    public function flushOwnership(): void
    {
        if ($this->ownershipBuffer === []) {
            return;
        }

        foreach (array_chunk($this->ownershipBuffer, 500) as $chunk) {
            DB::table('demo_seed_ownership')->insertOrIgnore($chunk);
        }
        $this->ownershipBuffer = [];
    }
}
