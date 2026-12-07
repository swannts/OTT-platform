<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pages', 'name_bn')) {
            Schema::table('pages', fn (Blueprint $table) => $table->string('name_bn')->nullable()->after('name'));
        }
        if (! Schema::hasColumn('pages', 'description_bn')) {
            Schema::table('pages', fn (Blueprint $table) => $table->longText('description_bn')->nullable()->after('description'));
        }

        Schema::create('admin_cms_page_revisions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('page_id')->nullable()->constrained('pages')->nullOnDelete();
            $table->string('operation', 16)->default('update');
            $table->string('slug', 191);
            $table->string('name', 255);
            $table->string('name_bn', 255)->nullable();
            $table->longText('description');
            $table->longText('description_bn')->nullable();
            $table->string('status', 24)->default('draft');
            $table->unsignedBigInteger('submitted_by')->nullable()->index();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable()->index();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->string('change_reason', 1000);
            $table->timestamps();
            $table->index('updated_at');
            $table->index(['status', 'updated_at']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_cms_page_revisions') && DB::table('admin_cms_page_revisions')->exists()) {
            throw new RuntimeException('Export or reconcile CMS page revisions before rolling back this migration.');
        }
        if (Schema::hasColumn('pages', 'name_bn') && DB::table('pages')->whereNotNull('name_bn')->exists()) {
            throw new RuntimeException('Export Bangla page titles before rolling back this migration.');
        }
        if (Schema::hasColumn('pages', 'description_bn') && DB::table('pages')->whereNotNull('description_bn')->exists()) {
            throw new RuntimeException('Export Bangla page content before rolling back this migration.');
        }
        Schema::dropIfExists('admin_cms_page_revisions');
        if (Schema::hasColumn('pages', 'description_bn')) {
            Schema::table('pages', fn (Blueprint $table) => $table->dropColumn('description_bn'));
        }
        if (Schema::hasColumn('pages', 'name_bn')) {
            Schema::table('pages', fn (Blueprint $table) => $table->dropColumn('name_bn'));
        }
    }
};
