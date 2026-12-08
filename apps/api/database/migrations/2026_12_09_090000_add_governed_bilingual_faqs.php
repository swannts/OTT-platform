<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('faqs', function (Blueprint $table): void {
            if (! Schema::hasColumn('faqs', 'public_id')) $table->uuid('public_id')->nullable()->unique();
            if (! Schema::hasColumn('faqs', 'question_bn')) $table->string('question_bn')->nullable();
            if (! Schema::hasColumn('faqs', 'answer_bn')) $table->longText('answer_bn')->nullable();
        });

        DB::table('faqs')->whereNull('public_id')->orderBy('id')->chunkById(500, function ($faqs): void {
            foreach ($faqs as $faq) {
                DB::table('faqs')->where('id', $faq->id)->whereNull('public_id')->update(['public_id' => (string) Str::uuid7()]);
            }
        });

        Schema::create('admin_cms_faq_revisions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('faq_id')->nullable()->index();
            $table->string('operation', 16);
            $table->string('question', 255);
            $table->string('question_bn', 255)->nullable();
            $table->longText('answer');
            $table->longText('answer_bn')->nullable();
            $table->boolean('publish_status')->default(true);
            $table->char('source_hash', 64)->nullable();
            $table->string('status', 24)->default('draft')->index();
            $table->unsignedBigInteger('submitted_by')->nullable()->index();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable()->index();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('change_reason');
            $table->text('review_note')->nullable();
            $table->timestamps();
            $table->index(['faq_id', 'status', 'updated_at'], 'cms_faq_revision_faq_status_updated_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_cms_faq_revisions') && DB::table('admin_cms_faq_revisions')->exists()) {
            throw new RuntimeException('FAQ editorial revisions exist; preserve their publication and review history.');
        }

        Schema::dropIfExists('admin_cms_faq_revisions');
        // Keep public IDs and translations even when reverting the workflow code.
    }
};
