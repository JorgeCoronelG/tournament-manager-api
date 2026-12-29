<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const SETTINGS = ['billing_reminder_days', 'billing_notification_types'];

    public function up(): void
    {
        // Avisos de cobro ya enviados. Sin `billing_period_id`: el aviso previo sale antes de que el periodo exista.
        Schema::create('billing_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tournament_id')->constrained('tournaments')->restrictOnDelete();
            $table->foreignId('league_id')->index()->constrained('leagues')->restrictOnDelete();
            $table->unsignedSmallInteger('period_number');
            $table->string('type', 20);
            // null: apartado, pero el proceso se interrumpió antes de confirmar el envío.
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['tournament_id', 'period_number', 'type'], 'billing_notifications_unique');
        });

        // Aquí y no en un seeder: en producción no se ejecutan.
        $now = now();
        DB::table('settings')->insertOrIgnore([
            ['key' => 'billing_reminder_days', 'value' => json_encode(3), 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'billing_notification_types', 'value' => json_encode(['upcoming', 'grace_started', 'blocked']), 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', self::SETTINGS)->delete();
        Schema::dropIfExists('billing_notifications');
    }
};
