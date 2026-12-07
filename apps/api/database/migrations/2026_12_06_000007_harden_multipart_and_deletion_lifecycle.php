<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('media_assets')) {
            Schema::table('media_assets', function (Blueprint $table): void {
                if (! Schema::hasColumn('media_assets', 'deletion_state')) {
                    $table->string('deletion_state', 32)->nullable()->index();
                }
                if (! Schema::hasColumn('media_assets', 'purge_lease_owner')) {
                    $table->string('purge_lease_owner', 64)->nullable();
                }
                if (! Schema::hasColumn('media_assets', 'purge_lease_expires_at')) {
                    $table->timestamp('purge_lease_expires_at')->nullable()->index();
                }
                if (! Schema::hasColumn('media_assets', 'purge_attempts')) {
                    $table->unsignedSmallInteger('purge_attempts')->default(0);
                }
                if (! Schema::hasColumn('media_assets', 'next_purge_at')) {
                    $table->timestamp('next_purge_at')->nullable()->index();
                }
                if (! Schema::hasColumn('media_assets', 'last_purge_error')) {
                    $table->text('last_purge_error')->nullable();
                }
            });

            if (DB::getDriverName() === 'mysql') {
                DB::statement('ALTER TABLE media_assets MODIFY provider_video_id VARCHAR(512) NULL');
            }
        }

        if (Schema::hasTable('media_upload_sessions') && DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE media_upload_sessions MODIFY provider_video_id VARCHAR(512) NULL');
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('media_assets')) {
            Schema::table('media_assets', function (Blueprint $table): void {
                $columns = array_values(array_filter([
                    Schema::hasColumn('media_assets', 'deletion_state') ? 'deletion_state' : null,
                    Schema::hasColumn('media_assets', 'purge_lease_owner') ? 'purge_lease_owner' : null,
                    Schema::hasColumn('media_assets', 'purge_lease_expires_at') ? 'purge_lease_expires_at' : null,
                    Schema::hasColumn('media_assets', 'purge_attempts') ? 'purge_attempts' : null,
                    Schema::hasColumn('media_assets', 'next_purge_at') ? 'next_purge_at' : null,
                    Schema::hasColumn('media_assets', 'last_purge_error') ? 'last_purge_error' : null,
                ]));
                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }
    }
};
