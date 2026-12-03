<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('league_plans', function (Blueprint $table) {
            $table->id();
            // Las ligas solo tienen baja lógica: sin cascada, como el resto de sus tablas hijas.
            $table->foreignId('league_id')->index()->constrained('leagues');
            $table->foreignId('plan_id')->constrained('plans')->restrictOnDelete();
            $table->unsignedSmallInteger('quantity');
            // Copia de las condiciones del plan al asignarlo.
            $table->string('plan_name', 100);
            $table->unsignedSmallInteger('max_teams');
            $table->decimal('monthly_price', 10, 2);
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('league_plans');
    }
};
