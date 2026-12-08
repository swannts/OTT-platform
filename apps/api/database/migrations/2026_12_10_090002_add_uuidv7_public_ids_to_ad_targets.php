<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const TABLES = ['entertainments', 'videos', 'episodes'];

    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            if (! Schema::hasColumn($tableName, 'public_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->uuid('public_id')->nullable()->unique();
                });
            }
            DB::table($tableName)->whereNull('public_id')->orderBy('id')->chunkById(500, function ($rows) use ($tableName): void {
                foreach ($rows as $row) {
                    DB::table($tableName)->where('id', $row->id)->whereNull('public_id')
                        ->update(['public_id' => (string) Str::uuid7()]);
                }
            });
        }
    }

    public function down(): void
    {
        // Public identifiers are retained so rollback does not invalidate URLs or references.
    }
};
