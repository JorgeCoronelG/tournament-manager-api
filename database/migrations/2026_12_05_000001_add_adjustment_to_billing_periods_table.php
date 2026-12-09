<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ajuste manual del descuento de un periodo. Todo nullable: los periodos existentes quedan sin ajuste.
        Schema::table('billing_periods', function (Blueprint $table) {
            $table->timestamp('adjusted_at')->nullable()->after('paid_by');
            $table->foreignId('adjusted_by')->nullable()->after('adjusted_at')->constrained('users')->nullOnDelete();
            $table->text('adjustment_reason')->nullable()->after('adjusted_by');
            // Copia de lo que tenía el periodo antes del primer ajuste; mismos tipos que las columnas originales.
            $table->string('original_discount_name', 100)->nullable()->after('adjustment_reason');
            $table->decimal('original_discount_percentage', 5, 2)->nullable()->after('original_discount_name');
            $table->decimal('original_discount_amount', 10, 2)->nullable()->after('original_discount_percentage');
            $table->decimal('original_amount', 10, 2)->nullable()->after('original_discount_amount');
        });
    }

    public function down(): void
    {
        Schema::table('billing_periods', function (Blueprint $table) {
            $table->dropConstrainedForeignId('adjusted_by');
            $table->dropColumn([
                'adjusted_at', 'adjustment_reason', 'original_discount_name',
                'original_discount_percentage', 'original_discount_amount', 'original_amount',
            ]);
        });
    }
};
