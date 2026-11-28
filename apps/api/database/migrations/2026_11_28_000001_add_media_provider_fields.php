<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('media_assets')) {
            Schema::table('media_assets', function (Blueprint $table): void {
                if (! Schema::hasColumn('media_assets', 'processing_provider')) $table->string('processing_provider', 32)->default('local')->index();
                if (! Schema::hasColumn('media_assets', 'delivery_provider')) $table->string('delivery_provider', 32)->default('local')->index();
                if (! Schema::hasColumn('media_assets', 'provider_library_id')) $table->string('provider_library_id', 64)->nullable();
                if (! Schema::hasColumn('media_assets', 'provider_video_id')) $table->string('provider_video_id', 64)->nullable()->unique();
                if (! Schema::hasColumn('media_assets', 'provider_status')) $table->string('provider_status', 64)->nullable();
                if (! Schema::hasColumn('media_assets', 'provider_metadata')) $table->json('provider_metadata')->nullable();
                if (! Schema::hasColumn('media_assets', 'provider_synced_at')) $table->timestamp('provider_synced_at')->nullable();
                if (! Schema::hasColumn('media_assets', 'provider_sync_attempted_at')) $table->timestamp('provider_sync_attempted_at')->nullable()->index();
                if (! Schema::hasColumn('media_assets', 'provider_error_code')) $table->string('provider_error_code', 128)->nullable();
                if (! Schema::hasColumn('media_assets', 'upload_status')) $table->string('upload_status', 24)->default('uploaded')->index();
                if (! Schema::hasColumn('media_assets', 'provider_deleted_at')) $table->timestamp('provider_deleted_at')->nullable();
            });
            if (Schema::hasColumn('media_assets', 'sha256')) {
                Schema::table('media_assets', fn (Blueprint $table) => $table->char('sha256', 64)->nullable()->change());
            }
        }

        if (Schema::hasTable('media_upload_sessions')) {
            Schema::table('media_upload_sessions', function (Blueprint $table): void {
                if (! Schema::hasColumn('media_upload_sessions', 'provider')) $table->string('provider', 32)->default('local');
                if (! Schema::hasColumn('media_upload_sessions', 'media_asset_id')) $table->foreignId('media_asset_id')->nullable()->constrained('media_assets')->nullOnDelete();
                if (! Schema::hasColumn('media_upload_sessions', 'provider_video_id')) $table->string('provider_video_id', 64)->nullable();
            });
        }

        if (! Schema::hasTable('media_provider_webhook_events')) {
            Schema::create('media_provider_webhook_events', function (Blueprint $table): void {
                $table->id();
                $table->string('provider', 32);
                $table->string('event_id', 128);
                $table->string('provider_video_id', 64)->nullable()->index();
                $table->timestamp('provider_timestamp')->nullable();
                $table->string('outcome', 24)->default('received');
                $table->timestamps();
                $table->unique(['provider', 'event_id']);
            });
        }
    }

    public function down(): void
    {
        // Provider identifiers and webhook records are operational history; rollback is forward-only.
    }
};
