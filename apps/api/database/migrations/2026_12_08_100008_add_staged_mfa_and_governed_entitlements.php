<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('admin_mfa_enrollments') && ! Schema::hasColumn('admin_mfa_enrollments', 'pending_totp_secret_encrypted')) {
            Schema::table('admin_mfa_enrollments', function (Blueprint $table): void {
                $table->text('pending_totp_secret_encrypted')->nullable()->after('totp_secret_encrypted');
                $table->text('pending_recovery_codes_json')->nullable()->after('recovery_codes_json');
            });
        }

        if (! Schema::hasTable('governed_entitlement_periods')) {
            Schema::create('governed_entitlement_periods', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('adjustment_id')->unique();
                $table->unsignedBigInteger('user_id')->index();
                $table->integer('subscription_id')->nullable()->index();
                $table->string('grant_type', 32);
                $table->unsignedBigInteger('duration_seconds');
                $table->dateTime('period_start_at');
                $table->dateTime('period_end_at');
                $table->timestamp('revoked_at')->nullable();
                $table->timestamps();
                $table->index(['user_id', 'period_end_at']);
            });
        }

        if (Schema::hasTable('finance_settlement_batches') && Schema::hasTable('finance_settlement_lines')) {
            $batchIds = DB::table('finance_settlement_batches')->pluck('id');
            foreach ($batchIds as $batchId) {
                $matchedCount = (int) DB::table('finance_settlement_lines')
                    ->where('batch_id', $batchId)
                    ->where('match_status', 'matched')
                    ->count();
                $mismatchCount = (int) DB::table('finance_settlement_lines')
                    ->where('batch_id', $batchId)
                    ->where('match_status', '<>', 'matched')
                    ->count();

                $batch = DB::table('finance_settlement_batches')->where('id', $batchId)->first();
                if (! $batch) {
                    continue;
                }

                $updates = [
                    'matched_count' => $matchedCount,
                    'mismatch_count' => $mismatchCount,
                    'updated_at' => now('UTC'),
                ];
                if ($batch->status !== 'posted') {
                    $updates['status'] = $mismatchCount === 0 ? 'reconciled' : 'imported';
                }
                DB::table('finance_settlement_batches')->where('id', $batchId)->update($updates);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('governed_entitlement_periods');
        if (Schema::hasTable('admin_mfa_enrollments') && Schema::hasColumn('admin_mfa_enrollments', 'pending_totp_secret_encrypted')) {
            Schema::table('admin_mfa_enrollments', function (Blueprint $table): void {
                $table->dropColumn(['pending_totp_secret_encrypted', 'pending_recovery_codes_json']);
            });
        }
    }
};
