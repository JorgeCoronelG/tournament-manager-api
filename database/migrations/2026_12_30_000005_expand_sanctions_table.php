<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `status` reemplaza a `is_completed` y `duration_type = tournament` a `is_permanent`.
     */
    public function up(): void
    {
        Schema::table('sanctions', function (Blueprint $table) {
            // Equipo con el que se le sancionó.
            $table->foreignId('registration_id')->nullable()->after('tournament_id')->constrained('registrations');
            $table->enum('origin', ['red_card', 'yellow_cards', 'league'])->default('league')->after('match_id');
            $table->enum('duration_type', ['matches', 'months', 'tournament'])->default('matches')->after('origin');
            $table->unsignedTinyInteger('suspension_months')->nullable()->after('suspension_matches');
            // Nulo en una activa: espera a que termine la anterior.
            $table->date('starts_on')->nullable()->after('suspension_months');
            // Solo en las de meses; ese día todavía está suspendido.
            $table->date('ends_on')->nullable()->after('starts_on');
            $table->enum('status', ['active', 'completed', 'lifted', 'expired'])->default('active')->after('ends_on');
            $table->string('reason', 255)->default('')->after('status');
            // Nulo en las automáticas.
            $table->foreignId('created_by_user_id')->nullable()->after('reason')->constrained('users');
            $table->foreignId('lifted_by_user_id')->nullable()->after('created_by_user_id')->constrained('users');
            $table->string('lift_reason', 255)->nullable()->after('lifted_by_user_id');
            // Cuándo se cumplió, se quitó o venció.
            $table->dateTime('closed_at')->nullable()->after('lift_reason');
            // Evita duplicar automáticas: red:{match}:{player} o yellow:{tournament}:{player}:{regular|playoffs}:{n}.
            $table->string('auto_key', 100)->nullable()->unique()->after('closed_at');

            $table->index(['tournament_id', 'status']);
            $table->index(['player_id', 'tournament_id', 'status']);
        });

        // Nada llenaba esta tabla; si hubiera filas, conservan si estaban vigentes.
        DB::table('sanctions')->update(['starts_on' => DB::raw('DATE(created_at)'), 'reason' => 'Sanción anterior']);
        DB::table('sanctions')->where('is_permanent', true)->update(['duration_type' => 'tournament']);
        DB::table('sanctions')->where('is_permanent', false)->where('suspension_matches', 0)->update(['suspension_matches' => 1]);
        DB::table('sanctions')->where('is_completed', true)->update(['status' => 'completed', 'closed_at' => DB::raw('updated_at')]);

        Schema::table('sanctions', function (Blueprint $table) {
            $table->dropIndex(['tournament_id', 'player_id', 'is_completed']);
            $table->dropColumn(['is_completed', 'is_permanent']);
        });
    }

    public function down(): void
    {
        Schema::table('sanctions', function (Blueprint $table) {
            $table->boolean('is_completed')->default(false)->after('suspension_matches');
            $table->boolean('is_permanent')->default(false)->after('is_completed');
            $table->index(['tournament_id', 'player_id', 'is_completed']);
        });

        DB::table('sanctions')->where('status', '!=', 'active')->update(['is_completed' => true]);
        DB::table('sanctions')->where('duration_type', 'tournament')->update(['is_permanent' => true]);

        // Los índices que empiezan con player_id sostienen su llave foránea en MySQL: se deja uno simple antes de quitarlo.
        if (! Schema::hasIndex('sanctions', ['player_id'])) {
            Schema::table('sanctions', fn (Blueprint $table) => $table->index('player_id'));
        }

        Schema::table('sanctions', function (Blueprint $table) {
            $table->dropIndex(['tournament_id', 'status']);
            $table->dropIndex(['player_id', 'tournament_id', 'status']);
            $table->dropUnique(['auto_key']);
            $table->dropConstrainedForeignId('registration_id');
            $table->dropConstrainedForeignId('created_by_user_id');
            $table->dropConstrainedForeignId('lifted_by_user_id');
            $table->dropColumn(['origin', 'duration_type', 'suspension_months', 'starts_on', 'ends_on', 'status', 'reason', 'lift_reason', 'closed_at', 'auto_key']);
        });
    }
};
