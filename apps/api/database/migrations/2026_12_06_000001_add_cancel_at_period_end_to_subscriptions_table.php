<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            if (! Schema::hasColumn('subscriptions', 'cancel_at_period_end')) {
                $table->boolean('cancel_at_period_end')->default(false)->after('status');
            }
            if (! Schema::hasColumn('subscriptions', 'cancelled_at')) {
                $table->timestamp('cancelled_at')->nullable()->after('cancel_at_period_end');
            }
            if (! Schema::hasColumn('subscriptions', 'cancellation_reason')) {
                $table->string('cancellation_reason', 500)->nullable()->after('cancelled_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $columns = array_values(array_filter([
                Schema::hasColumn('subscriptions', 'cancel_at_period_end') ? 'cancel_at_period_end' : null,
                Schema::hasColumn('subscriptions', 'cancelled_at') ? 'cancelled_at' : null,
                Schema::hasColumn('subscriptions', 'cancellation_reason') ? 'cancellation_reason' : null,
            ]));
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
