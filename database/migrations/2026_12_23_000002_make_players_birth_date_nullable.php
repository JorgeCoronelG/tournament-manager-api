<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Nula solo en cuentas eliminadas: el registro la sigue exigiendo.
        Schema::table('players', function (Blueprint $table) {
            $table->date('birth_date')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('players')->whereNull('birth_date')->update(['birth_date' => '1900-01-01']);

        Schema::table('players', function (Blueprint $table) {
            $table->date('birth_date')->nullable(false)->change();
        });
    }
};
