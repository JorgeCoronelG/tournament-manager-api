<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_periods', function (Blueprint $table) {
            // Fecha de pago declarada; `paid_at` sigue siendo el momento en que se registró.
            $table->date('paid_on')->nullable()->after('payment_status');
            $table->string('payment_method', 20)->nullable()->after('paid_on');
            $table->text('payment_note')->nullable()->after('payment_method');
        });

        // Pagos registrados antes de estas columnas: la fecha sale de `paid_at`; el método se desconoce.
        DB::table('billing_periods')
            ->where('payment_status', 'paid')
            ->whereNotNull('paid_at')
            ->update(['paid_on' => DB::raw('DATE(paid_at)')]);
    }

    public function down(): void
    {
        Schema::table('billing_periods', function (Blueprint $table) {
            $table->dropColumn(['paid_on', 'payment_method', 'payment_note']);
        });
    }
};
