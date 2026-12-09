<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('demo_seed_runs')) {
            Schema::create('demo_seed_runs', function (Blueprint $table): void {
                $table->char('id', 36)->primary();
                $table->string('dataset_id', 64)->index();
                $table->string('dataset_version', 32)->default('1.0');
                $table->string('profile', 24);
                $table->unsignedBigInteger('random_seed');
                $table->date('as_of_date');
                $table->string('status', 24)->default('running');
                $table->json('completed_modules')->nullable();
                $table->json('blocked_modules')->nullable();
                $table->json('summary')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('demo_seed_ownership')) {
            Schema::create('demo_seed_ownership', function (Blueprint $table): void {
                $table->id();
                $table->string('dataset_id', 64);
                $table->string('table_name', 80);
                $table->string('record_id', 128);
                $table->string('scenario_key', 80)->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->unique(['dataset_id', 'table_name', 'record_id'], 'uniq_dso_dataset_table_record');
                $table->index(['dataset_id', 'table_name'], 'idx_dso_dataset_table');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('demo_seed_ownership');
        Schema::dropIfExists('demo_seed_runs');
    }
};
