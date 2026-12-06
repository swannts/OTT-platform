<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_upload_sessions', function (Blueprint $table): void {
            $table->uuid('completion_token')->nullable();
            $table->timestamp('completion_lease_expires_at')->nullable()->index();
            $table->unsignedBigInteger('completion_job_id')->nullable()->unique();
        });
        Schema::table('media_processing_jobs', function (Blueprint $table): void {
            $table->uuid('multipart_session_id')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('media_processing_jobs', fn (Blueprint $table) => $table->dropColumn('multipart_session_id'));
        Schema::table('media_upload_sessions', function (Blueprint $table): void {
            $table->dropColumn(['completion_token', 'completion_lease_expires_at', 'completion_job_id']);
        });
    }
};
