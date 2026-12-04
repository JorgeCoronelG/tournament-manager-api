<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('league_plans', function (Blueprint $table) {
            // Copia de las condiciones del descuento al asignarlo; los planes existentes quedan sin descuento.
            $table->foreignId('discount_id')->nullable()->after('monthly_price')->index()->constrained('discounts')->restrictOnDelete();
            $table->string('discount_name', 100)->nullable()->after('discount_id');
            $table->decimal('discount_percentage', 5, 2)->nullable()->after('discount_name');
            $table->string('discount_duration_type', 30)->nullable()->after('discount_percentage');
            $table->unsignedSmallInteger('discount_duration_months')->nullable()->after('discount_duration_type');
            // Lugares del plan que ya consumieron el descuento.
            $table->unsignedSmallInteger('discount_uses')->default(0)->after('discount_duration_months');
        });
    }

    public function down(): void
    {
        Schema::table('league_plans', function (Blueprint $table) {
            $table->dropConstrainedForeignId('discount_id');
            $table->dropColumn(['discount_name', 'discount_percentage', 'discount_duration_type', 'discount_duration_months', 'discount_uses']);
        });
    }
};
