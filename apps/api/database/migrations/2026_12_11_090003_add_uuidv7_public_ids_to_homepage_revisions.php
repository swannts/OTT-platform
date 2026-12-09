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
        if (! Schema::hasTable('web_homepage_config_revisions')) {
            return;
        }

        if (! Schema::hasColumn('web_homepage_config_revisions', 'public_id')) {
            Schema::table('web_homepage_config_revisions', function (Blueprint $table): void {
                $table->uuid('public_id')->nullable()->unique();
            });
        }

        DB::table('web_homepage_config_revisions')->whereNull('public_id')->orderBy('id')->chunkById(500, function ($revisions): void {
            foreach ($revisions as $revision) {
                DB::table('web_homepage_config_revisions')->where('id', $revision->id)->whereNull('public_id')
                    ->update(['public_id' => (string) Str::uuid7()]);
            }
        });
    }

    public function down(): void
    {
        // Preserve public identifiers so rolling application code back cannot invalidate admin links.
    }
};
