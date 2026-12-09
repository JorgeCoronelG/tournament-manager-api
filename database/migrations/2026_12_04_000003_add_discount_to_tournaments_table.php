<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            // Copia del descuento que recibió el torneo al activarse; null si no recibió.
            // discount_id solo sirve para contar e historial; lo pactado se lee de la copia. Sin backfill: los torneos
            // que recibieron descuento antes de esta columna (solo en ambientes de prueba) no cuentan.
            $table->foreignId('discount_id')->nullable()->after('monthly_price')->index()->constrained('discounts')->restrictOnDelete();
            $table->string('discount_name', 100)->nullable()->after('discount_id');
            $table->decimal('discount_percentage', 5, 2)->nullable()->after('discount_name');
            $table->string('discount_duration_type', 30)->nullable()->after('discount_percentage');
            $table->unsignedSmallInteger('discount_duration_months')->nullable()->after('discount_duration_type');
        });
    }

    public function down(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('discount_id');
            $table->dropColumn(['discount_name', 'discount_percentage', 'discount_duration_type', 'discount_duration_months']);
        });
    }
};
