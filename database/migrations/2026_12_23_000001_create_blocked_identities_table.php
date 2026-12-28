<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Correos de cuentas eliminadas con un veto o una sanción vigente. Solo se guarda su HMAC-SHA256, nunca el correo.
        Schema::create('blocked_identities', function (Blueprint $table) {
            $table->id();
            $table->char('email_hash', 64)->index();
            $table->foreignId('league_id')->nullable()->constrained('leagues');
            // ban: veto de liga sin levantar; sanction: sanción sin cumplir en un torneo.
            $table->string('reason', 20);
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blocked_identities');
    }
};
