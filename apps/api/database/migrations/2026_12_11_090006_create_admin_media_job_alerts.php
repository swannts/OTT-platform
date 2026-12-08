<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_media_job_alerts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('media_processing_job_id')->unique()->constrained('media_processing_jobs')->cascadeOnDelete();
            $table->string('failure_code', 64);
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_media_job_alerts') && DB::table('admin_media_job_alerts')->exists()) {
            throw new RuntimeException('Media failure alert history exists; preserve it and roll back application code only.');
        }

        Schema::dropIfExists('admin_media_job_alerts');
    }
};
