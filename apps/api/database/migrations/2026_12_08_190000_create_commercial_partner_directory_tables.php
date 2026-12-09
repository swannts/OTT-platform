<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_partners', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('legal_name', 180);
            $table->string('display_name', 180)->nullable();
            $table->string('partner_type', 32);
            $table->string('country_code', 2)->nullable();
            $table->string('website_url', 2048)->nullable();
            $table->text('overview')->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 24)->default('draft');
            $table->text('submission_reason')->nullable();
            $table->text('decision_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'partner_type', 'updated_at'], 'commercial_partners_status_type_updated_idx');
            $table->index('legal_name', 'commercial_partners_legal_name_idx');
        });

        Schema::create('commercial_partner_contacts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('partner_id')->constrained('commercial_partners')->cascadeOnDelete();
            $table->string('name', 160);
            $table->string('role_title', 120)->nullable();
            $table->string('email', 254)->nullable();
            $table->string('phone', 40)->nullable();
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
            $table->index(['partner_id', 'is_primary'], 'commercial_partner_contacts_primary_idx');
        });
    }

    public function down(): void
    {
        if ((Schema::hasTable('commercial_partner_contacts') && DB::table('commercial_partner_contacts')->exists())
            || (Schema::hasTable('commercial_partners') && DB::table('commercial_partners')->exists())) {
            throw new RuntimeException('Commercial partner records exist; preserve partner onboarding history and roll back application code only.');
        }

        Schema::dropIfExists('commercial_partner_contacts');
        Schema::dropIfExists('commercial_partners');
    }
};
