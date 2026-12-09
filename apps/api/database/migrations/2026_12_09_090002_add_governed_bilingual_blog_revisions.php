<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('blogs') || Schema::hasTable('admin_cms_blog_revisions')) return;

        Schema::create('admin_cms_blog_revisions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('blog_id')->nullable()->index();
            $table->string('operation', 16);
            $table->string('title', 255);
            $table->string('title_bn', 255)->nullable();
            $table->string('slug', 255);
            $table->text('summary')->nullable();
            $table->text('summary_bn')->nullable();
            $table->longText('content');
            $table->longText('content_bn')->nullable();
            // Match the existing blogs table so an approved revision cannot
            // pass validation and then fail when copied to the live record.
            $table->string('image_url')->nullable();
            $table->string('category', 128)->default('General');
            $table->string('category_bn', 128)->nullable();
            $table->json('tags')->nullable();
            $table->json('tags_bn')->nullable();
            $table->string('author_name', 191);
            $table->string('author_avatar')->nullable();
            $table->unsignedSmallInteger('reading_time')->default(5);
            $table->boolean('is_featured')->default(false);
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
            $table->index(['blog_id', 'status', 'updated_at'], 'cms_blog_revision_blog_status_updated_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_cms_blog_revisions') && DB::table('admin_cms_blog_revisions')->exists()) {
            throw new RuntimeException('Blog editorial revisions exist; preserve their publication and review history.');
        }
        Schema::dropIfExists('admin_cms_blog_revisions');
    }
};
