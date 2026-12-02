<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visitor_analytics_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_id')->unique();
            // This is a random, tab-scoped identifier. No IP address, user agent,
            // account identifier, or query string is retained for visitor events.
            $table->uuid('visitor_id');
            $table->string('event_name', 40);
            $table->string('path', 255)->nullable();
            $table->string('content_type', 24)->nullable();
            $table->string('content_id', 64)->nullable();
            $table->uuid('playback_session_id')->nullable();
            $table->unsignedTinyInteger('progress_percent')->nullable();
            $table->timestamp('occurred_at')->useCurrent();
            $table->timestamps();
            $table->index(['occurred_at', 'event_name'], 'visitor_analytics_time_event_idx');
            $table->index(['visitor_id', 'occurred_at'], 'visitor_analytics_visitor_time_idx');
            $table->index(['content_type', 'content_id', 'event_name'], 'visitor_analytics_content_event_idx');
            $table->index(['playback_session_id', 'event_name'], 'visitor_analytics_playback_event_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('visitor_analytics_events') && DB::table('visitor_analytics_events')->exists()) {
            throw new RuntimeException('Visitor analytics events exist; preserve collected analytics and roll back application code only.');
        }

        Schema::dropIfExists('visitor_analytics_events');
    }
};
