<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_import_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('entity_type', 32);
            $table->string('cast_crew_type', 16)->nullable();
            $table->string('source_filename', 255);
            $table->string('file_path', 512);
            $table->string('status', 24)->default('queued');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('manual_retry_count')->default(0);
            $table->unsignedInteger('total_rows')->nullable();
            $table->unsignedInteger('successful_rows')->nullable();
            $table->unsignedInteger('failed_rows')->nullable();
            $table->uuid('claim_token')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->timestamp('queued_at');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['requested_by', 'created_at']);
            $table->index(['status', 'queued_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_import_runs');
    }
};
