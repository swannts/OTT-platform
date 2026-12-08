<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('admin_mfa_enrollments')) {
            Schema::create('admin_mfa_enrollments', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->unsignedBigInteger('user_id')->unique();
                $table->text('totp_secret_encrypted');
                $table->text('recovery_codes_json')->nullable();
                $table->timestamp('enrolled_at')->nullable();
                $table->timestamp('last_verified_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('admin_session_mfa_verifications')) {
            Schema::create('admin_session_mfa_verifications', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->unsignedBigInteger('user_id')->index();
                $table->unsignedBigInteger('token_id')->nullable()->unique();
                $table->string('session_id', 191)->nullable()->unique();
                $table->string('method', 32);
                $table->timestamp('verified_at');
                $table->timestamp('expires_at')->index();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('finance_settlement_lines') && ! Schema::hasColumn('finance_settlement_lines', 'allocated_payment_id')) {
            Schema::table('finance_settlement_lines', function (Blueprint $table): void {
                $table->unsignedBigInteger('allocated_payment_id')->nullable()->unique()->after('verified_payment_id');
                $table->unique(['batch_id', 'tran_id']);
            });
        }

        if (Schema::hasTable('royalty_statements') && ! Schema::hasColumn('royalty_statements', 'content_scope_key')) {
            Schema::table('royalty_statements', function (Blueprint $table): void {
                $table->string('content_scope_key', 120)->nullable()->after('rule_version');
                $table->unique(['partner_id', 'content_scope_key', 'period'], 'royalty_partner_scope_period_unique');
            });
        }

        if (! Schema::hasTable('ad_delivery_tokens')) {
            Schema::create('ad_delivery_tokens', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('campaign_id')->index();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('ip_hash', 64)->nullable();
                $table->timestamp('issued_at');
                $table->timestamp('expires_at')->index();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('ad_delivery_events') && ! Schema::hasColumn('ad_delivery_events', 'delivery_id')) {
            Schema::table('ad_delivery_events', function (Blueprint $table): void {
                $table->uuid('delivery_id')->nullable()->after('campaign_id');
                $table->unique(['delivery_id', 'event_type'], 'ad_delivery_event_dedupe_unique');
            });
        }

        if (Schema::hasTable('admin_recurring_tasks') && ! Schema::hasColumn('admin_recurring_tasks', 'last_spawned_for')) {
            Schema::table('admin_recurring_tasks', function (Blueprint $table): void {
                $table->timestamp('last_spawned_for')->nullable()->after('next_run_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_delivery_tokens');
        Schema::dropIfExists('admin_session_mfa_verifications');
        Schema::dropIfExists('admin_mfa_enrollments');
    }
};
