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
        Schema::table('content_acquisition_negotiation_logs', function (Blueprint $table): void {
            $table->uuid('idempotency_key')->nullable();
            $table->char('request_hash', 64)->nullable();
            $table->foreignUuid('follow_up_task_id')->nullable()->constrained('admin_tasks')->restrictOnDelete();
        });

        DB::table('content_acquisition_negotiation_logs')->whereNull('idempotency_key')
            ->select('id')->orderBy('id')->chunkById(500, function ($logs): void {
                foreach ($logs as $log) {
                    DB::table('content_acquisition_negotiation_logs')->where('id', $log->id)
                        ->update(['idempotency_key' => (string) Str::uuid7()]);
                }
            });

        Schema::table('content_acquisition_negotiation_logs', function (Blueprint $table): void {
            $table->unique(['opportunity_id', 'idempotency_key'], 'content_acq_negotiation_idempotency_unique');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('content_acquisition_negotiation_logs') && DB::table('content_acquisition_negotiation_logs')->exists()) {
            throw new RuntimeException('Acquisition task links or idempotency history exist; preserve negotiation records and roll back application code only.');
        }

        Schema::table('content_acquisition_negotiation_logs', function (Blueprint $table): void {
            $table->dropUnique('content_acq_negotiation_idempotency_unique');
            $table->dropForeign(['follow_up_task_id']);
            $table->dropColumn(['idempotency_key', 'request_hash', 'follow_up_task_id']);
        });
    }
};
