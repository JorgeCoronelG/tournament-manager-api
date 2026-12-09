<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            // Solo para conteos e historial; lo pactado se lee de la copia del torneo. Sin backfill: los torneos
            // activados antes de esta columna (solo en ambientes de prueba) no cuentan.
            $table->foreignId('plan_id')->nullable()->after('league_plan_id')->index()->constrained('plans')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plan_id');
        });
    }
};
