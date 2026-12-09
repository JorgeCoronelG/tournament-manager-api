<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();
            $table->json('value')->nullable();
            $table->timestamps();
        });

        // Aquí y no en un seeder: en producción no se ejecutan.
        $now = now();
        DB::table('settings')->insert([
            ['key' => 'billing_grace_days', 'value' => json_encode(14), 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'billing_contact', 'value' => null, 'created_at' => $now, 'updated_at' => $now],
        ]);

        // Para hallar el pendiente más antiguo de muchos torneos o de una liga.
        Schema::table('billing_periods', function (Blueprint $table) {
            $table->index(['tournament_id', 'payment_status', 'starts_on']);
            $table->index(['league_id', 'payment_status', 'starts_on']);
        });
    }

    public function down(): void
    {
        Schema::table('billing_periods', function (Blueprint $table) {
            $table->dropIndex(['tournament_id', 'payment_status', 'starts_on']);
            $table->dropIndex(['league_id', 'payment_status', 'starts_on']);
        });

        Schema::dropIfExists('settings');
    }
};
