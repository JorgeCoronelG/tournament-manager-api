<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Partido en vivo: cuándo lo inició el árbitro en su celular y en qué momento va. El estado sigue siendo
     * `scheduled` hasta que se guarda el marcador final.
     */
    public function up(): void
    {
        Schema::table('matches', function (Blueprint $table) {
            $table->dateTime('started_at')->nullable()->after('status');
            $table->string('live_period', 20)->nullable()->after('started_at');
        });
    }

    public function down(): void
    {
        Schema::table('matches', function (Blueprint $table) {
            $table->dropColumn(['started_at', 'live_period']);
        });
    }
};
