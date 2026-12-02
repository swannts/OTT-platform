<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('plan', 'public_id')) {
            Schema::table('plan', function (Blueprint $table): void {
                $table->uuid('public_id')->nullable()->unique();
            });
        }

        DB::table('plan')->whereNull('public_id')->orderBy('id')->chunkById(500, function ($plans): void {
            foreach ($plans as $plan) {
                DB::table('plan')->where('id', $plan->id)->whereNull('public_id')->update([
                    'public_id' => (string) Str::uuid7(),
                ]);
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('plan', 'public_id')) {
            Schema::table('plan', function (Blueprint $table): void {
                $table->dropUnique(['public_id']);
                $table->dropColumn('public_id');
            });
        }
    }
};
