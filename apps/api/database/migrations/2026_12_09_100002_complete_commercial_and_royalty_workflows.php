<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('royalty_rules')) {
            Schema::table('royalty_rules', function (Blueprint $table): void {
                if (! Schema::hasColumn('royalty_rules', 'revenue_source')) {
                    $table->string('revenue_source', 24)->default('ppv')->after('allocation_rule');
                }
                if (! Schema::hasColumn('royalty_rules', 'allocation_weight_bps')) {
                    $table->unsignedInteger('allocation_weight_bps')->nullable()->after('revenue_source');
                }
            });
        }

        if (! Schema::hasTable('content_acquisition_contract_versions')) {
            Schema::create('content_acquisition_contract_versions', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('commercial_id')->index();
                $table->uuid('opportunity_id')->index();
                $table->unsignedInteger('contract_version');
                $table->unsignedBigInteger('signed_contract_id')->nullable();
                $table->string('licensor_document_ref', 255)->nullable();
                $table->unsignedBigInteger('budget_minor')->default(0);
                $table->unsignedBigInteger('approved_cost_minor')->default(0);
                $table->string('currency', 8)->default('BDT');
                $table->json('obligations')->nullable();
                $table->string('approval_status', 24)->default('pending_approval');
                $table->unsignedBigInteger('submitted_by');
                $table->unsignedBigInteger('approved_by')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->unique(['commercial_id', 'contract_version'], 'cacv_commercial_version_unique');
            });
        }

        if (! Schema::hasTable('content_acquisition_obligations')) {
            Schema::create('content_acquisition_obligations', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('commercial_id')->index();
                $table->uuid('opportunity_id')->index();
                $table->string('title', 255);
                $table->date('due_date')->nullable();
                $table->string('status', 24)->default('pending');
                $table->unsignedBigInteger('fulfilled_by')->nullable();
                $table->timestamp('fulfilled_at')->nullable();
                $table->string('evidence_ref', 255)->nullable();
                $table->unsignedBigInteger('created_by');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('commercial_partner_commissions')) {
            Schema::create('commercial_partner_commissions', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('partner_id')->index();
                $table->string('commission_type', 24);
                $table->unsignedInteger('rate_bps')->nullable();
                $table->unsignedBigInteger('fixed_minor')->default(0);
                $table->string('currency', 8)->default('BDT');
                $table->date('effective_from');
                $table->date('effective_to')->nullable();
                $table->string('status', 24)->default('draft');
                $table->string('notes', 500)->nullable();
                $table->unsignedBigInteger('created_by');
                $table->unsignedBigInteger('approved_by')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->timestamps();
                $table->index(['partner_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_partner_commissions');
        Schema::dropIfExists('content_acquisition_obligations');
        Schema::dropIfExists('content_acquisition_contract_versions');

        if (Schema::hasTable('royalty_rules')) {
            Schema::table('royalty_rules', function (Blueprint $table): void {
                foreach (['allocation_weight_bps', 'revenue_source'] as $column) {
                    if (Schema::hasColumn('royalty_rules', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
