<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_acquisition_negotiation_logs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('opportunity_id')->constrained('content_acquisition_opportunities')->restrictOnDelete();
            $table->string('contact_method', 16);
            $table->text('summary');
            $table->text('follow_up')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['opportunity_id', 'created_at'], 'content_acq_negotiation_opportunity_created_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('content_acquisition_negotiation_logs') && DB::table('content_acquisition_negotiation_logs')->exists()) {
            throw new RuntimeException('Negotiation history exists; preserve acquisition records and roll back application code only.');
        }

        Schema::dropIfExists('content_acquisition_negotiation_logs');
    }
};
