<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('admin_access_review_campaign_events')) {
            Schema::create('admin_access_review_campaign_events', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('campaign_id')->index();
                $table->uuid('item_id')->index();
                $table->string('event_type', 24);
                $table->unsignedBigInteger('actor_id')->index();
                $table->unsignedBigInteger('from_reviewer_id')->nullable();
                $table->unsignedBigInteger('to_reviewer_id')->nullable();
                $table->string('reason', 500);
                $table->timestamp('created_at')->useCurrent();
                $table->index(['campaign_id', 'created_at'], 'access_review_event_campaign_created_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_access_review_campaign_events')
            && DB::table('admin_access_review_campaign_events')->exists()) {
            throw new RuntimeException('Access review campaign assignment history exists; preserve the governance evidence.');
        }

        Schema::dropIfExists('admin_access_review_campaign_events');
    }
};
