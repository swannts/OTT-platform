<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('admin_access_reviews', 'campaign_id')) {
            Schema::table('admin_access_reviews', function (Blueprint $table): void {
                $table->uuid('campaign_id')->nullable()->index('admin_access_reviews_campaign_idx');
            });
        }

        if (! Schema::hasTable('admin_access_review_campaigns')) {
            Schema::create('admin_access_review_campaigns', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('name', 160);
                $table->timestamp('due_at')->index();
                $table->string('status', 24)->default('active')->index();
                $table->unsignedBigInteger('created_by')->index();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('admin_access_review_campaign_items')) {
            Schema::create('admin_access_review_campaign_items', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('campaign_id');
                $table->unsignedBigInteger('subject_staff_id');
                $table->unsignedBigInteger('reviewer_staff_id');
                $table->string('status', 24)->default('pending');
                $table->uuid('review_id')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
                $table->unique(['campaign_id', 'subject_staff_id'], 'access_review_campaign_subject_uq');
                $table->index(['reviewer_staff_id', 'status', 'campaign_id'], 'access_review_campaign_reviewer_idx');
                $table->index(['campaign_id', 'status'], 'access_review_campaign_status_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_access_review_campaigns')
            && DB::table('admin_access_review_campaigns')->exists()) {
            throw new RuntimeException('Access review campaign records exist; preserve the review schedule and completion evidence.');
        }
        if (Schema::hasTable('admin_access_review_campaign_items')
            && DB::table('admin_access_review_campaign_items')->exists()) {
            throw new RuntimeException('Access review campaign assignments exist; preserve the review evidence.');
        }

        Schema::dropIfExists('admin_access_review_campaign_items');
        Schema::dropIfExists('admin_access_review_campaigns');
        if (Schema::hasColumn('admin_access_reviews', 'campaign_id')) {
            Schema::table('admin_access_reviews', function (Blueprint $table): void {
                $table->dropIndex('admin_access_reviews_campaign_idx');
                $table->dropColumn('campaign_id');
            });
        }
    }
};
