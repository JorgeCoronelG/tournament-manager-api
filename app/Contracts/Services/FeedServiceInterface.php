<?php

namespace App\Contracts\Services;

use App\Models\GameMatch;
use App\Models\Tournament;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * Inicio y Tabla de la app móvil, para todos los roles. Se ven los torneos de las ligas con las que el usuario
 * tiene relación (jugador, delegado, árbitro o encargado); si no tiene ninguna, los de todas las ligas activas.
 */
interface FeedServiceInterface
{
    public const RESULTS_PAGE_SIZE = 10;

    public const UPCOMING_DAYS = 7;

    /**
     * Portada: partidos de hoy, próximos 7 días, primera página de resultados, torneos para filtrar y las
     * inscripciones del usuario.
     *
     * @return array{today: Collection<int, GameMatch>, upcoming: Collection<int, GameMatch>, results: array{data: Collection<int, GameMatch>, next_cursor: string|null}, tournaments: Collection<int, Tournament>, my_registration_ids: list<int>}
     */
    public function home(User $user, ?int $tournamentId, bool $mine): array;

    /**
     * Resultados anteriores a hoy, del más reciente al más viejo. El cursor es la posición en la lista.
     *
     * @return array{data: Collection<int, GameMatch>, next_cursor: string|null}
     */
    public function results(User $user, ?int $tournamentId, bool $mine, int $cursor): array;

    /**
     * Inicio por semana (lunes a domingo desde $start): partidos de la semana con los filtros, recordatorio de los
     * próximos partidos del usuario (hoy a 5 días), torneos y, si la semana está vacía, si juegan otros equipos y la
     * fecha del partido más cercano.
     *
     * @return array{start: string, matches: Collection<int, GameMatch>, reminders: Collection<int, GameMatch>, tournaments: Collection<int, Tournament>, my_registration_ids: list<int>, other_teams_play: bool, nearest_date: string|null}
     */
    public function week(User $user, CarbonInterface $start, ?int $tournamentId, bool $mine): array;

    /**
     * Días con partidos (Y-m-d) entre dos fechas con los filtros de Inicio: los puntos verdes del calendario.
     *
     * @return list<string>
     */
    public function calendar(User $user, CarbonInterface $from, CarbonInterface $to, ?int $tournamentId, bool $mine): array;

    /**
     * Detalle público de un partido: eventos, jugadores registrados y las inscripciones del usuario en el torneo. 404 si el torneo no es visible.
     *
     * @return array{match: GameMatch, events: list<array<string, mixed>>, lineups: list<array<string, mixed>>, my_registration_ids: list<int>}
     */
    public function match(User $user, GameMatch $match): array;

    /**
     * Tabla por grupo con los últimos resultados, la racha de victorias y la clasificación a liguilla, goleadores y tarjetas del torneo. 404 si el torneo no es visible.
     *
     * @return array<string, mixed>
     */
    public function stats(User $user, Tournament $tournament): array;
}
