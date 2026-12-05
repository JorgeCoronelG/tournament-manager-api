<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            // Corte de la facturación. Sin backfill: los ya finalizados quedan en null y no se facturan.
            $table->timestamp('finished_at')->nullable()->after('discount_duration_months');
        });
    }

    public function down(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            $table->dropColumn('finished_at');
        });
    }
};
