<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class PublishScheduledHomepage extends Command
{
    protected $signature = 'marketing:publish-homepage';

    protected $description = 'Publish scheduled homepage configuration when its scheduled_at timestamp has arrived.';

    public function handle(): int
    {
        if (! Schema::hasTable('web_homepage_configs') || ! Schema::hasColumn('web_homepage_configs', 'scheduled_config')) {
            return self::SUCCESS;
        }

        $published = DB::transaction(function (): bool {
            $row = DB::table('web_homepage_configs')
                ->where('id', 1)
                ->whereNotNull('scheduled_config')
                ->whereNotNull('scheduled_at')
                ->where('scheduled_at', '<=', now('UTC'))
                ->lockForUpdate()
                ->first();

            if (! $row) {
                return false;
            }

            if (Schema::hasTable('web_homepage_config_revisions') && is_string($row->config) && $row->config !== '') {
                DB::table('web_homepage_config_revisions')->insert([
                    'config' => $row->config,
                    'created_by' => $row->updated_by,
                    'change_type' => 'scheduled_publish',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('web_homepage_configs')->where('id', 1)->update([
                'config' => $row->scheduled_config,
                'scheduled_config' => null,
                'scheduled_at' => null,
                'updated_at' => now(),
            ]);

            return true;
        });

        if ($published) {
            Log::info('Scheduled homepage configuration published.');
            $this->info('Published scheduled homepage configuration.');
        } else {
            $this->info('No scheduled homepage configuration due for publication.');
        }

        return self::SUCCESS;
    }
}
