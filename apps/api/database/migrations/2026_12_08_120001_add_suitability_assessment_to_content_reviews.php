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
            $table->json('suitability_assessment')->nullable()->after('proposed_changes_hash');
        });
    }

    public function down(): void
    {
        if (DB::table('admin_content_review_submissions')->whereNotNull('suitability_assessment')->exists()) {
            throw new RuntimeException('Suitability assessments are review records; preserve them and roll back application code only.');
        }

        Schema::table('admin_content_review_submissions', function (Blueprint $table): void {
            $table->dropColumn('suitability_assessment');
        });
    }
};
