<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            // Todo nullable: los torneos existentes quedan sin plan. Las tres copias se llenan al activar.
            $table->foreignId('league_plan_id')->nullable()->after('walkover_goals')->index()->constrained('league_plans')->nullOnDelete();
            $table->string('plan_name', 100)->nullable()->after('league_plan_id');
            $table->unsignedSmallInteger('max_teams')->nullable()->after('plan_name');
            $table->decimal('monthly_price', 10, 2)->nullable()->after('max_teams');
        });
    }

    public function down(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('league_plan_id');
            $table->dropColumn(['plan_name', 'max_teams', 'monthly_price']);
        });
    }
};
