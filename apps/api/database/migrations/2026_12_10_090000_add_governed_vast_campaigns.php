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
        if (! Schema::hasColumn('vast_ads_setting', 'public_id')) {
            Schema::table('vast_ads_setting', function (Blueprint $table): void {
                $table->uuid('public_id')->nullable()->unique();
            });
        }

        DB::table('vast_ads_setting')->whereNull('public_id')->orderBy('id')->chunkById(500, function ($campaigns): void {
            foreach ($campaigns as $campaign) {
                DB::table('vast_ads_setting')->where('id', $campaign->id)->whereNull('public_id')
                    ->update(['public_id' => (string) Str::uuid7()]);
            }
        });

        Schema::create('admin_vast_campaign_revisions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('campaign_id')->nullable()->index();
            $table->string('operation', 16);
            $table->json('snapshot');
            $table->char('source_hash', 64)->nullable();
            $table->string('status', 24)->default('draft')->index();
            $table->unsignedBigInteger('submitted_by')->nullable()->index();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable()->index();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('change_reason');
            $table->text('review_note')->nullable();
            $table->timestamps();
            $table->index(['campaign_id', 'status', 'updated_at'], 'admin_vast_revision_campaign_status_idx');
            $table->foreign('campaign_id', 'admin_vast_revision_campaign_fk')
                ->references('id')->on('vast_ads_setting')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_vast_campaign_revisions') && DB::table('admin_vast_campaign_revisions')->exists()) {
            throw new RuntimeException('VAST campaign review history exists; preserve it when reverting workflow code.');
        }

        Schema::dropIfExists('admin_vast_campaign_revisions');
        // Retain public IDs after the workflow is rolled back.
    }
};
