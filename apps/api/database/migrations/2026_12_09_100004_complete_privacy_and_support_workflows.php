<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('admin_privacy_requests')) {
            Schema::table('admin_privacy_requests', function (Blueprint $table): void {
                if (! Schema::hasColumn('admin_privacy_requests', 'export_path')) {
                    $table->string('export_path', 255)->nullable()->after('evidence_reference');
                }
                if (! Schema::hasColumn('admin_privacy_requests', 'executed_at')) {
                    $table->timestamp('executed_at')->nullable()->after('export_path');
                }
            });
        }

        if (! Schema::hasTable('support_ticket_attachments')) {
            Schema::create('support_ticket_attachments', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->unsignedBigInteger('ticket_id')->index();
                $table->unsignedBigInteger('note_id')->nullable()->index();
                $table->unsignedBigInteger('uploaded_by');
                $table->string('uploader_kind', 16)->default('staff');
                $table->string('original_name', 255);
                $table->string('mime_type', 128);
                $table->unsignedBigInteger('size_bytes');
                $table->string('storage_disk', 32)->default('local');
                $table->string('storage_path', 255);
                $table->char('sha256_hash', 64);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('support_ticket_attachments');

        if (Schema::hasTable('admin_privacy_requests')) {
            Schema::table('admin_privacy_requests', function (Blueprint $table): void {
                foreach (['executed_at', 'export_path'] as $column) {
                    if (Schema::hasColumn('admin_privacy_requests', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
