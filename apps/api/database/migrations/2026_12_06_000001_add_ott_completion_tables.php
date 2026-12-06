<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('media_quality_reviews')) {
            Schema::create('media_quality_reviews', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('media_asset_id')->index();
                $table->unsignedBigInteger('reviewed_by')->nullable()->index();
                $table->string('decision', 32);
                $table->text('notes')->nullable();
                $table->json('technical_snapshot')->nullable();
                $table->timestamp('created_at')->useCurrent()->index();
            });
        }

        if (! Schema::hasTable('media_replacement_requests')) {
            Schema::create('media_replacement_requests', function (Blueprint $table): void {
                $table->id();
                $table->string('content_type', 32);
                $table->string('content_id', 64);
                $table->unsignedBigInteger('current_media_asset_id')->nullable()->index();
                $table->unsignedBigInteger('proposed_media_asset_id')->index();
                $table->string('status', 32)->default('pending')->index();
                $table->unsignedBigInteger('requested_by')->index();
                $table->unsignedBigInteger('reviewed_by')->nullable()->index();
                $table->text('review_notes')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamp('applied_at')->nullable();
                $table->timestamps();

                $table->index(['content_type', 'content_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('media_replacement_requests');
        Schema::dropIfExists('media_quality_reviews');
    }
};
