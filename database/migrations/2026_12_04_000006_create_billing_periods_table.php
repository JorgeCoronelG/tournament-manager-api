<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Periodos ya iniciados, congelados al generarse. Sin baja lógica.
        Schema::create('billing_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tournament_id')->index()->constrained('tournaments')->restrictOnDelete();
            // Copia para filtrar y para permisos.
            $table->foreignId('league_id')->index()->constrained('leagues')->restrictOnDelete();
            $table->unsignedSmallInteger('number');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->decimal('list_price', 10, 2);
            $table->string('discount_name', 100)->nullable();
            $table->decimal('discount_percentage', 5, 2)->nullable();
            $table->decimal('discount_amount', 10, 2);
            $table->decimal('amount', 10, 2);
            $table->string('payment_status', 20)->default('pending');
            // Para una fase posterior: hoy nada los llena.
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->unique(['tournament_id', 'number']);
            $table->index(['league_id', 'starts_on']);
            $table->index('starts_on');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_periods');
    }
};
