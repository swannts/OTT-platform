<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('web_homepage_configs', function (Blueprint $table): void {
            if (! Schema::hasColumn('web_homepage_configs', 'draft_config')) {
                $table->json('draft_config')->nullable()->after('config');
            }
            if (! Schema::hasColumn('web_homepage_configs', 'preview_token')) {
                $table->string('preview_token', 80)->nullable()->after('draft_config');
            }
            if (! Schema::hasColumn('web_homepage_configs', 'scheduled_config')) {
                $table->json('scheduled_config')->nullable()->after('preview_token');
            }
            if (! Schema::hasColumn('web_homepage_configs', 'scheduled_at')) {
                $table->timestamp('scheduled_at')->nullable()->after('scheduled_config');
            }
        });
    }

    public function down(): void
    {
        Schema::table('web_homepage_configs', function (Blueprint $table): void {
            $columns = array_values(array_filter([
                Schema::hasColumn('web_homepage_configs', 'draft_config') ? 'draft_config' : null,
                Schema::hasColumn('web_homepage_configs', 'preview_token') ? 'preview_token' : null,
                Schema::hasColumn('web_homepage_configs', 'scheduled_config') ? 'scheduled_config' : null,
                Schema::hasColumn('web_homepage_configs', 'scheduled_at') ? 'scheduled_at' : null,
            ]));
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
