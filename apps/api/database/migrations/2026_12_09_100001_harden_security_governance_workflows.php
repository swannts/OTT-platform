<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('admin_mfa_enrollments')) {
            Schema::table('admin_mfa_enrollments', function (Blueprint $table): void {
                if (! Schema::hasColumn('admin_mfa_enrollments', 'pending_rotation_token_id')) {
                    $table->unsignedBigInteger('pending_rotation_token_id')->nullable()->after('pending_recovery_codes_json');
                }
                if (! Schema::hasColumn('admin_mfa_enrollments', 'pending_rotation_session_id')) {
                    $table->string('pending_rotation_session_id', 128)->nullable()->after('pending_rotation_token_id');
                }
                if (! Schema::hasColumn('admin_mfa_enrollments', 'pending_rotation_expires_at')) {
                    $table->timestamp('pending_rotation_expires_at')->nullable()->after('pending_rotation_session_id');
                }
            });
        }

        if (Schema::hasTable('admin_access_reviews')) {
            Schema::table('admin_access_reviews', function (Blueprint $table): void {
                if (! Schema::hasColumn('admin_access_reviews', 'remediation_status')) {
                    $table->string('remediation_status', 32)->default('none')->after('decision');
                }
                if (! Schema::hasColumn('admin_access_reviews', 'remediation_notes')) {
                    $table->text('remediation_notes')->nullable()->after('remediation_status');
                }
                if (! Schema::hasColumn('admin_access_reviews', 'remediated_by')) {
                    $table->unsignedBigInteger('remediated_by')->nullable()->after('remediation_notes');
                }
                if (! Schema::hasColumn('admin_access_reviews', 'remediated_at')) {
                    $table->timestamp('remediated_at')->nullable()->after('remediated_by');
                }
                if (! Schema::hasColumn('admin_access_reviews', 'post_remediation_snapshot')) {
                    $table->json('post_remediation_snapshot')->nullable()->after('remediated_at');
                }
                if (! Schema::hasColumn('admin_access_reviews', 'post_remediation_snapshot_hash')) {
                    $table->char('post_remediation_snapshot_hash', 64)->nullable()->after('post_remediation_snapshot');
                }
            });
        }

        if (Schema::hasTable('admin_access_review_campaign_items')) {
            Schema::table('admin_access_review_campaign_items', function (Blueprint $table): void {
                if (! Schema::hasColumn('admin_access_review_campaign_items', 'waiver_requested_by')) {
                    $table->unsignedBigInteger('waiver_requested_by')->nullable()->after('completed_at');
                }
                if (! Schema::hasColumn('admin_access_review_campaign_items', 'waiver_requested_at')) {
                    $table->timestamp('waiver_requested_at')->nullable()->after('waiver_requested_by');
                }
                if (! Schema::hasColumn('admin_access_review_campaign_items', 'waiver_reason')) {
                    $table->text('waiver_reason')->nullable()->after('waiver_requested_at');
                }
                if (! Schema::hasColumn('admin_access_review_campaign_items', 'waiver_approved_by')) {
                    $table->unsignedBigInteger('waiver_approved_by')->nullable()->after('waiver_reason');
                }
                if (! Schema::hasColumn('admin_access_review_campaign_items', 'waiver_approved_at')) {
                    $table->timestamp('waiver_approved_at')->nullable()->after('waiver_approved_by');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_access_review_campaign_items')) {
            Schema::table('admin_access_review_campaign_items', function (Blueprint $table): void {
                foreach (['waiver_approved_at', 'waiver_approved_by', 'waiver_reason', 'waiver_requested_at', 'waiver_requested_by'] as $column) {
                    if (Schema::hasColumn('admin_access_review_campaign_items', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (Schema::hasTable('admin_access_reviews')) {
            Schema::table('admin_access_reviews', function (Blueprint $table): void {
                foreach (['post_remediation_snapshot_hash', 'post_remediation_snapshot', 'remediated_at', 'remediated_by', 'remediation_notes', 'remediation_status'] as $column) {
                    if (Schema::hasColumn('admin_access_reviews', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (Schema::hasTable('admin_mfa_enrollments')) {
            Schema::table('admin_mfa_enrollments', function (Blueprint $table): void {
                foreach (['pending_rotation_expires_at', 'pending_rotation_session_id', 'pending_rotation_token_id'] as $column) {
                    if (Schema::hasColumn('admin_mfa_enrollments', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
