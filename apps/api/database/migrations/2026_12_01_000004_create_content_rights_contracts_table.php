<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_rights_contracts', function (Blueprint $table): void {
            $table->id();
            $table->string('content_type', 24);
            $table->string('content_id', 64);
            $table->string('licensor', 180);
            $table->string('contract_reference', 120);
            $table->date('rights_start_date')->nullable();
            $table->date('rights_end_date')->nullable();
            $table->json('territory_codes');
            $table->string('document_path', 500)->nullable();
            $table->string('status', 20)->default('active');
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->index(['content_type', 'content_id', 'status'], 'content_rights_item_status_idx');
            $table->index(['status', 'rights_end_date'], 'content_rights_expiry_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('content_rights_contracts') && DB::table('content_rights_contracts')->exists()) {
            throw new RuntimeException('Content rights contracts exist; preserve rights and contract records and roll back application code only.');
        }
        Schema::dropIfExists('content_rights_contracts');
    }
};
