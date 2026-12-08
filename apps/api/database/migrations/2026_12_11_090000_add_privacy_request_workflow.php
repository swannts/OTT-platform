<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_privacy_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('user_id');
            $table->string('request_type', 32);
            $table->string('status', 24)->default('received');
            $table->text('customer_note')->nullable();
            $table->timestamp('identity_verified_at');
            $table->unsignedBigInteger('review_owner_id')->nullable();
            $table->timestamp('review_started_at')->nullable();
            $table->unsignedBigInteger('decision_by')->nullable();
            $table->timestamp('decision_at')->nullable();
            $table->text('review_note')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->text('resolution_summary')->nullable();
            $table->string('evidence_reference', 255)->nullable();
            $table->char('active_key', 64)->nullable()->unique();
            $table->timestamps();
            $table->index(['status', 'request_type', 'created_at'], 'privacy_request_queue_idx');
            $table->index(['user_id', 'created_at'], 'privacy_request_customer_idx');
            $table->foreign('user_id', 'privacy_request_user_fk')->references('id')->on('users')->restrictOnDelete();
        });

        Schema::create('admin_privacy_request_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('request_id');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_kind', 16);
            $table->string('action', 32);
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24)->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
            $table->index(['request_id', 'created_at'], 'privacy_request_event_history_idx');
            $table->foreign('request_id', 'privacy_request_event_request_fk')->references('id')->on('admin_privacy_requests')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('admin_privacy_requests')->exists()) {
            throw new RuntimeException('Privacy request records exist; preserve customer request and resolution history.');
        }

        Schema::dropIfExists('admin_privacy_request_events');
        Schema::dropIfExists('admin_privacy_requests');
    }
};
