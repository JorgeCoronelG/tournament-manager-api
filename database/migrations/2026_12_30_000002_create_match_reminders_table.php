<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Recordatorios de partidos ya enviados: uno por persona, rol, día de juego y anticipación. Si el comando corre
     * dos veces el mismo día, no se repiten.
     */
    public function up(): void
    {
        Schema::create('match_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role', 10);
            $table->date('match_date');
            $table->unsignedTinyInteger('days_before');
            $table->timestamp('sent_at');

            $table->unique(['user_id', 'role', 'match_date', 'days_before'], 'match_reminders_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_reminders');
    }
};
