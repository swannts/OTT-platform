<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('admin_privacy_requests')) {
            return;
        }

        Schema::table('admin_privacy_requests', function (Blueprint $table): void {
            foreach ([
                'export_path' => static fn (Blueprint $table) => $table->string('export_path', 255)->nullable(),
                'executed_at' => static fn (Blueprint $table) => $table->timestamp('executed_at')->nullable(),
                'execution_status' => static fn (Blueprint $table) => $table->string('execution_status', 24)->default('pending'),
                'execution_error' => static fn (Blueprint $table) => $table->text('execution_error')->nullable(),
                'export_expires_at' => static fn (Blueprint $table) => $table->timestamp('export_expires_at')->nullable(),
            ] as $column => $definition) {
                if (! Schema::hasColumn('admin_privacy_requests', $column)) {
                    $definition($table);
                }
            }
        });
    }

    public function down(): void
    {
        // Keep privacy execution state and export-retention metadata intact.
    }
};
