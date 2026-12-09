<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_departments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 120);
            $table->string('slug', 140)->unique();
            $table->text('description')->nullable();
            $table->foreignUuid('parent_id')->nullable()->constrained('admin_departments')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['parent_id', 'is_active'], 'admin_departments_parent_active_idx');
        });

        Schema::create('admin_department_staff', function (Blueprint $table): void {
            $table->foreignUuid('department_id')->constrained('admin_departments')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->primary(['department_id', 'user_id']);
            $table->timestamp('created_at')->useCurrent();
            $table->index('user_id', 'admin_department_staff_user_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_departments') && DB::table('admin_departments')->exists()) {
            throw new RuntimeException('Administrative department history exists; deactivate departments instead of dropping their records.');
        }

        Schema::dropIfExists('admin_department_staff');
        Schema::dropIfExists('admin_departments');
    }
};
