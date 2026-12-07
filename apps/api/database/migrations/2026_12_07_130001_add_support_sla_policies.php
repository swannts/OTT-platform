<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_sla_policies', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('category', 40);
            $table->string('priority', 16);
            $table->unsignedInteger('first_response_minutes');
            $table->unsignedInteger('resolution_minutes');
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('updated_by')->nullable()->index();
            $table->timestamps();
            $table->unique(['category', 'priority']);
        });

        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->string('first_response_source', 24)->nullable()->after('first_response_at');
            $table->uuid('sla_policy_id')->nullable()->after('escalation_target');
            $table->unsignedInteger('sla_first_response_minutes')->nullable()->after('sla_policy_id');
            $table->unsignedInteger('sla_resolution_minutes')->nullable()->after('sla_first_response_minutes');
            $table->timestamp('first_response_due_at')->nullable()->after('sla_resolution_minutes')->index();
            $table->timestamp('resolution_due_at')->nullable()->after('first_response_due_at')->index();
            $table->foreign('sla_policy_id')->references('id')->on('support_sla_policies')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('support_sla_policies') && DB::table('support_sla_policies')->exists()) {
            throw new RuntimeException('Support SLA policies exist; retain configured operational policy history.');
        }
        if (Schema::hasTable('support_tickets') && DB::table('support_tickets')->where(function ($query): void {
            $query->whereNotNull('first_response_source')->orWhereNotNull('sla_policy_id')
                ->orWhereNotNull('sla_first_response_minutes')->orWhereNotNull('sla_resolution_minutes')
                ->orWhereNotNull('first_response_due_at')->orWhereNotNull('resolution_due_at');
        })->exists()) {
            throw new RuntimeException('Support tickets contain response provenance or SLA deadlines; retain ticket workflow history.');
        }

        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->dropForeign(['sla_policy_id']);
            $table->dropColumn(['first_response_source', 'sla_policy_id', 'sla_first_response_minutes', 'sla_resolution_minutes', 'first_response_due_at', 'resolution_due_at']);
        });
        Schema::dropIfExists('support_sla_policies');
    }
};
