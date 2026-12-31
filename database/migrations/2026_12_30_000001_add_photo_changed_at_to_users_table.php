<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Último cambio de foto del usuario, para permitir uno cada 30 días. Queda nulo mientras solo haya subido su
     * primera foto; las cuentas que ya existen pueden cambiarla una vez.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('photo_changed_at')->nullable()->after('photo_url');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('photo_changed_at');
        });
    }
};
