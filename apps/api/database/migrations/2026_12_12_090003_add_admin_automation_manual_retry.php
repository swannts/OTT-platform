<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_automation_executions', function (Blueprint $table): void {
            $table->unsignedTinyInteger('manual_retry_count')->default(0)->after('attempt_count');
            $table->foreignId('manual_retry_requested_by')->nullable()->after('manual_retry_count')->constrained('users')->restrictOnDelete();
            $table->timestamp('manual_retry_requested_at')->nullable()->after('manual_retry_requested_by');
            $table->text('manual_retry_reason')->nullable()->after('manual_retry_requested_at');
        });
    }

    public function down(): void
    {
        if (DB::table('admin_automation_executions')->where('manual_retry_count', '>', 0)->exists()) {
            throw new RuntimeException('Manual automation retry history exists; preserve its audit fields.');
        }

        Schema::table('admin_automation_executions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('manual_retry_requested_by');
            $table->dropColumn(['manual_retry_count', 'manual_retry_requested_at', 'manual_retry_reason']);
        });
    }
};
