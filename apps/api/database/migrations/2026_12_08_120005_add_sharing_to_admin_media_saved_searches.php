<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_media_saved_searches', function (Blueprint $table): void {
            $table->boolean('is_shared')->default(false)->after('filters');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('admin_media_saved_searches')) return;
        if (DB::table('admin_media_saved_searches')->where('is_shared', true)->exists()) {
            throw new RuntimeException('Cannot remove saved-search sharing while shared media searches exist. Make them private first.');
        }

        Schema::table('admin_media_saved_searches', function (Blueprint $table): void {
            $table->dropColumn('is_shared');
        });
    }
};
