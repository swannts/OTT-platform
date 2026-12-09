<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_consent_events', function (Blueprint $table): void {
            $table->string('id', 36)->primary();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('channel', 16);
            $table->boolean('consented');
            $table->string('source', 32);
            $table->string('actor_type', 24);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->timestamp('changed_at');
            $table->index(['user_id', 'channel', 'changed_at'], 'marketing_consent_events_customer_timeline_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('marketing_consent_events') && DB::table('marketing_consent_events')->exists()) {
            throw new RuntimeException('Marketing consent history exists; preserve it and roll back application code only.');
        }

        Schema::dropIfExists('marketing_consent_events');
    }
};
