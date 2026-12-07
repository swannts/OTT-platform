<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ExpireContentRights extends Command
{
    protected $signature = 'content:expire-rights';

    protected $description = 'Mark active content rights contracts whose end date has passed as expired.';

    public function handle(): int
    {
        if (! Schema::hasTable('content_rights_contracts')) {
            return self::SUCCESS;
        }

        $expired = DB::table('content_rights_contracts')
            ->where('status', 'active')
            ->whereNotNull('rights_end_date')
            ->where('rights_end_date', '<', today()->toDateString())
            ->update([
                'status' => 'expired',
                'updated_at' => now(),
            ]);

        Log::info('Expired content rights contracts processed.', ['expired_count' => $expired]);
        $this->info("Marked {$expired} content rights contract(s) as expired.");

        return self::SUCCESS;
    }
}
