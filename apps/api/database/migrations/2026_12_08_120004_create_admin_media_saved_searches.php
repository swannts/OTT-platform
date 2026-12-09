<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_media_saved_searches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 80);
            $table->json('filters');
            $table->timestamps();
            $table->unique(['user_id', 'name'], 'admin_media_saved_search_owner_name_uq');
            $table->index(['user_id', 'created_at'], 'admin_media_saved_search_owner_created_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_media_saved_searches') && DB::table('admin_media_saved_searches')->exists()) {
            throw new RuntimeException('Cannot remove saved media searches while staff records exist.');
        }

        Schema::dropIfExists('admin_media_saved_searches');
    }
};
