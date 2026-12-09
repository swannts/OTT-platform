<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_content_archive_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('content_type', 20);
            $table->string('content_id', 64);
            $table->boolean('previous_status');
            $table->text('archive_reason');
            $table->foreignId('archived_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('archived_at');
            $table->foreignId('restored_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('restore_reason')->nullable();
            $table->timestamp('restored_at')->nullable()->index();
            $table->timestamps();

            $table->index(['content_type', 'content_id', 'restored_at'], 'admin_content_archive_item_state_idx');
            $table->index(['restored_at', 'archived_at'], 'admin_content_archive_listing_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_content_archive_events') && DB::table('admin_content_archive_events')->exists()) {
            throw new RuntimeException('Cannot remove catalog archive history while records exist.');
        }

        Schema::dropIfExists('admin_content_archive_events');
    }
};
