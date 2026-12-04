<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Catálogo de descuentos. No se borran: solo se desactivan.
        Schema::create('discounts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->decimal('percentage', 5, 2);
            $table->string('duration_type', 30);
            // Solo con duration_type = months.
            $table->unsignedSmallInteger('duration_months')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discounts');
    }
};
