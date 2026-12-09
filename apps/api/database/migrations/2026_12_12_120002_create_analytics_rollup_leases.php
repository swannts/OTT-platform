<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('analytics_rollup_leases')) {
            Schema::create('analytics_rollup_leases', function (Blueprint $table): void {
                $table->string('lock_key', 80)->primary();
                $table->char('owner_token', 36)->nullable();
                $table->unsignedBigInteger('generation')->default(0);
                $table->timestamp('expires_at')->index();
                $table->timestamps();
            });
        }

    }

    public function down(): void
    {
        Schema::dropIfExists('analytics_rollup_leases');
    }
};
