<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('support_ticket_attachments')) {
            Schema::table('support_ticket_attachments', function (Blueprint $table): void {
                if (! Schema::hasColumn('support_ticket_attachments', 'scan_status')) {
                    $table->string('scan_status', 24)->default('clean')->after('sha256_hash');
                }
                if (! Schema::hasColumn('support_ticket_attachments', 'scan_reason')) {
                    $table->string('scan_reason', 255)->nullable()->after('scan_status');
                }
                if (! Schema::hasColumn('support_ticket_attachments', 'scanned_at')) {
                    $table->timestamp('scanned_at')->nullable()->after('scan_reason');
                }
                if (! Schema::hasColumn('support_ticket_attachments', 'quarantined_by')) {
                    $table->unsignedBigInteger('quarantined_by')->nullable()->after('scanned_at');
                }
                if (! Schema::hasColumn('support_ticket_attachments', 'quarantined_at')) {
                    $table->timestamp('quarantined_at')->nullable()->after('quarantined_by');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('support_ticket_attachments')) {
            Schema::table('support_ticket_attachments', function (Blueprint $table): void {
                foreach (['quarantined_at', 'quarantined_by', 'scanned_at', 'scan_reason', 'scan_status'] as $column) {
                    if (Schema::hasColumn('support_ticket_attachments', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
