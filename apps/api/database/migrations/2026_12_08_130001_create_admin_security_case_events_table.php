<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('admin_security_case_events')) return;

        Schema::create('admin_security_case_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('case_id')->index();
            $table->string('event_type', 32);
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24);
            $table->text('note');
            $table->unsignedBigInteger('actor_id')->index();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['case_id', 'created_at']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_security_case_events')
            && DB::table('admin_security_case_events')->exists()) {
            throw new RuntimeException('Security case event history exists; preserve investigation evidence and roll back application code only.');
        }

        Schema::dropIfExists('admin_security_case_events');
    }
};
