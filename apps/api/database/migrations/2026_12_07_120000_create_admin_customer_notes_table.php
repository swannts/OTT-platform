<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_customer_notes', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('customer_id')->index();
            $table->unsignedBigInteger('author_id')->index();
            $table->text('note');
            $table->timestamps();
            $table->index(['customer_id', 'created_at']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_customer_notes') && DB::table('admin_customer_notes')->exists()) {
            throw new RuntimeException('Customer notes exist; preserve operational records and roll back application code only.');
        }

        Schema::dropIfExists('admin_customer_notes');
    }
};
