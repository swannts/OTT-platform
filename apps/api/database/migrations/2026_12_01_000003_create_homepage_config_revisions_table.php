<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('web_homepage_config_revisions', function (Blueprint $table): void {
            $table->id();
            $table->json('config');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('change_type', 24)->default('published');
            $table->timestamps();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('web_homepage_config_revisions') && DB::table('web_homepage_config_revisions')->exists()) {
            throw new RuntimeException('Homepage revision history exists; preserve published layout history and roll back application code only.');
        }
        Schema::dropIfExists('web_homepage_config_revisions');
    }
};
