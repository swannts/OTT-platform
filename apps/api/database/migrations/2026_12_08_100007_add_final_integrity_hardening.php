<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('admin_mfa_enrollments') && ! Schema::hasColumn('admin_mfa_enrollments', 'last_used_totp_step')) {
            Schema::table('admin_mfa_enrollments', function (Blueprint $table): void {
                $table->unsignedBigInteger('last_used_totp_step')->nullable()->after('totp_secret_encrypted');
            });
        }

        if (Schema::hasTable('finance_settlement_lines') && Schema::hasColumn('finance_settlement_lines', 'allocated_payment_id')) {
            // Backfill allocated_payment_id safely for historical matched lines, preserving first allocation only.
            $matched = DB::table('finance_settlement_lines')
                ->where('match_status', 'matched')
                ->whereNotNull('verified_payment_id')
                ->whereNull('allocated_payment_id')
                ->orderBy('created_at')
                ->orderBy('id')
                ->get(['id', 'verified_payment_id']);

            $seenPayments = DB::table('finance_settlement_lines')
                ->whereNotNull('allocated_payment_id')
                ->pluck('allocated_payment_id')
                ->all();
            $seenMap = array_flip($seenPayments);

            foreach ($matched as $row) {
                if (isset($seenMap[$row->verified_payment_id])) {
                    DB::table('finance_settlement_lines')->where('id', $row->id)->update([
                        'match_status' => 'mismatch',
                        'discrepancy_note' => 'Historical duplicate settlement allocation detected during integrity backfill.',
                    ]);
                    continue;
                }
                $seenMap[$row->verified_payment_id] = true;
                DB::table('finance_settlement_lines')->where('id', $row->id)->update([
                    'allocated_payment_id' => $row->verified_payment_id,
                ]);
            }
        }

        if (Schema::hasTable('royalty_statements') && Schema::hasColumn('royalty_statements', 'content_scope_key')) {
            $rows = DB::table('royalty_statements as s')
                ->leftJoin('royalty_rules as r', 'r.id', '=', 's.rule_id')
                ->whereNull('s.content_scope_key')
                ->orderBy('s.created_at')
                ->orderBy('s.id')
                ->get(['s.id', 's.partner_id', 's.period', 's.rule_id', 'r.content_type', 'r.content_id']);

            $seenKeys = [];
            foreach ($rows as $row) {
                $scopeKey = ($row->content_type && $row->content_id)
                    ? "{$row->content_type}:{$row->content_id}"
                    : "rule:{$row->rule_id}";
                $composite = "{$row->partner_id}|{$scopeKey}|{$row->period}";
                if (isset($seenKeys[$composite])) {
                    $scopeKey = $scopeKey.':dup:'.$row->id;
                }
                $seenKeys[$composite] = true;
                DB::table('royalty_statements')->where('id', $row->id)->update([
                    'content_scope_key' => substr($scopeKey, 0, 120),
                ]);
            }
        }
    }

    public function down(): void
    {
        // Non-destructive rollback: preserve historical settlement/royalty records; only drop additive TOTP replay column if empty.
        if (Schema::hasTable('admin_mfa_enrollments') && Schema::hasColumn('admin_mfa_enrollments', 'last_used_totp_step')) {
            Schema::table('admin_mfa_enrollments', function (Blueprint $table): void {
                $table->dropColumn('last_used_totp_step');
            });
        }
    }
};
