<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Partidos que contaron como cumplidos en cada sanción: los cumplidos son el número de filas. Al anular un resultado
     * se quitan sus filas.
     */
    public function up(): void
    {
        Schema::create('sanction_matches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sanction_id')->constrained('sanctions')->cascadeOnDelete();
            $table->foreignId('match_id')->constrained('matches');
            $table->timestamps();

            $table->unique(['sanction_id', 'match_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sanction_matches');
    }
};
