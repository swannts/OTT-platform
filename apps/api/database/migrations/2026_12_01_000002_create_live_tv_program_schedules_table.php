<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('live_tv_program_schedules', function (Blueprint $table): void {
            $table->id();
            $table->string('channel_id', 64);
            $table->string('title', 180);
            $table->string('title_bn', 180)->nullable();
            $table->text('description')->nullable();
            $table->text('description_bn')->nullable();
            $table->string('program_type', 32)->default('program');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->string('status', 20)->default('scheduled');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->index(['channel_id', 'starts_at', 'ends_at'], 'live_tv_schedule_channel_window_idx');
            $table->index(['status', 'starts_at'], 'live_tv_schedule_status_start_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('live_tv_program_schedules') && DB::table('live_tv_program_schedules')->exists()) {
            throw new RuntimeException('Live TV schedule data exists; preserve the EPG history and roll back application code only.');
        }
        Schema::dropIfExists('live_tv_program_schedules');
    }
};
