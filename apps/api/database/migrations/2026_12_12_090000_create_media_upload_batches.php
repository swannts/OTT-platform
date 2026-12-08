<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_upload_batches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 24)->default('queued')->index();
            $table->unsignedSmallInteger('item_count');
            $table->unsignedBigInteger('total_size_bytes');
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('media_upload_batch_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('batch_id')->constrained('media_upload_batches')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('original_name', 255);
            $table->string('display_name', 255);
            $table->string('category', 32);
            $table->unsignedBigInteger('size_bytes');
            $table->unsignedBigInteger('replaces_asset_id')->nullable()->index();
            $table->uuid('upload_session_id')->nullable()->unique();
            $table->foreignId('media_asset_id')->nullable()->constrained('media_assets')->nullOnDelete();
            $table->string('status', 24)->default('queued')->index();
            $table->string('failure_code', 64)->nullable();
            $table->timestamps();
            $table->index(['batch_id', 'status']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('media_upload_batches') && DB::table('media_upload_batches')->exists()) {
            throw new RuntimeException('Media upload batch manifests exist; refusing to delete operational upload history.');
        }
        Schema::dropIfExists('media_upload_batch_items');
        Schema::dropIfExists('media_upload_batches');
    }
};
