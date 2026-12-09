<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_response_templates', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('title', 120);
            $table->string('title_bn', 120);
            $table->string('category', 40)->nullable();
            $table->text('body_en');
            $table->text('body_bn');
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->index(['is_active', 'category', 'title'], 'support_response_templates_active_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('support_response_templates') && DB::table('support_response_templates')->exists()) {
            throw new RuntimeException('Support response templates contain operational content; retain their audited history.');
        }

        Schema::dropIfExists('support_response_templates');
    }
};
