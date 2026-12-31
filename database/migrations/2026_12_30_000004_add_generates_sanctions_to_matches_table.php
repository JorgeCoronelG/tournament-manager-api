<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Las sanciones automáticas no son retroactivas: los partidos ya jugados al desplegar no generan ninguna, aunque
     * después se corrija su marcador o lleguen tarde sus tarjetas. Si se anula el resultado, el partido vuelve a contar.
     */
    public function up(): void
    {
        Schema::table('matches', function (Blueprint $table) {
            $table->boolean('generates_sanctions')->default(true)->after('status');
        });

        DB::table('matches')->where('status', 'played')->update(['generates_sanctions' => false]);
    }

    public function down(): void
    {
        Schema::table('matches', function (Blueprint $table) {
            $table->dropColumn('generates_sanctions');
        });
    }
};
