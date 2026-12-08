<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_content_review_submissions', function (Blueprint $table): void {
            $table->string('revision_kind', 24)->default('initial')->after('revision');
            $table->json('proposed_changes')->nullable()->after('snapshot_hash');
            $table->char('proposed_changes_hash', 64)->nullable()->after('proposed_changes');
            $table->text('submission_reason')->nullable()->after('proposed_changes_hash');
            $table->index(['revision_kind', 'status'], 'acr_kind_status_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_content_review_submissions') && DB::table('admin_content_review_submissions')->where('revision_kind', 'published_update')->exists()) {
            throw new RuntimeException('Published content revision history exists; preserve the approved change records.');
        }

        Schema::table('admin_content_review_submissions', function (Blueprint $table): void {
            $table->dropIndex('acr_kind_status_idx');
            $table->dropColumn(['revision_kind', 'proposed_changes', 'proposed_changes_hash', 'submission_reason']);
        });
    }
};
