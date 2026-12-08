<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_acquisition_licensors', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('legal_name', 180);
            $table->string('display_name', 180)->nullable();
            $table->string('country_code', 2)->nullable();
            $table->string('primary_contact_name', 160)->nullable();
            $table->string('primary_contact_email', 254)->nullable();
            $table->string('primary_contact_phone', 40)->nullable();
            $table->string('website_url', 2048)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 16)->default('active');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'legal_name'], 'content_acq_licensors_status_name_idx');
        });

        Schema::create('content_acquisition_opportunities', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('licensor_id')->constrained('content_acquisition_licensors')->restrictOnDelete();
            $table->string('content_type', 24);
            $table->string('content_title', 255);
            $table->string('content_title_bn', 255)->nullable();
            $table->text('synopsis')->nullable();
            $table->text('proposal_rationale');
            $table->string('original_language', 12)->nullable();
            $table->json('territory_codes')->nullable();
            $table->date('proposed_rights_start_date')->nullable();
            $table->date('proposed_rights_end_date')->nullable();
            $table->string('stage', 32)->default('draft');
            $table->text('decision_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['stage', 'updated_at'], 'content_acq_stage_updated_idx');
            $table->index(['licensor_id', 'stage'], 'content_acq_licensor_stage_idx');
        });
    }

    public function down(): void
    {
        if ((Schema::hasTable('content_acquisition_opportunities') && DB::table('content_acquisition_opportunities')->exists())
            || (Schema::hasTable('content_acquisition_licensors') && DB::table('content_acquisition_licensors')->exists())) {
            throw new RuntimeException('Content acquisition records exist; preserve supplier and opportunity history and roll back application code only.');
        }

        Schema::dropIfExists('content_acquisition_opportunities');
        Schema::dropIfExists('content_acquisition_licensors');
    }
};
