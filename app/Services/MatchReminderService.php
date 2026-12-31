<?php

namespace App\Services;

use App\Contracts\Services\MatchReminderServiceInterface;
use App\Contracts\Services\SuspensionServiceInterface;
use App\Core\Enum\LeagueRefereeStatus;
use App\Core\Enum\LeagueStatus;
use App\Core\Enum\MatchStatus;
use App\Core\Enum\RosterStatus;
use App\Core\Enum\TournamentStatus;
use App\Models\GameMatch;
use App\Models\LeagueReferee;
use App\Models\PushToken;
use App\Models\Registration;
use App\Notifications\Channels\ExpoPushChannel;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * @phpstan-type Item array{match: GameMatch, team: string, team_id: int}
 */
class MatchReminderService implements MatchReminderServiceInterface
{
    /** Con cuántos días de anticipación se avisa. */
    private const DAYS_BEFORE = [3, 1];

    private const WEEKDAYS = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];

    private const PLAYER = 'player';

    private const MANAGER = 'manager';

    private const REFEREE = 'referee';

    public function __construct(
        protected ExpoPushChannel $push,
        protected SuspensionServiceInterface $suspensions,
    ) {}

    public function send(): int
    {
        $sent = 0;

        foreach (self::DAYS_BEFORE as $daysBefore) {
            $sent += $this->sendFor(CarbonImmutable::today()->addDays($daysBefore), $daysBefore);
        }

        return $sent;
    }

    private function sendFor(CarbonImmutable $date, int $daysBefore): int
    {
        $matches = $this->matchesOn($date);

        if ($matches->isEmpty()) {
            return 0;
        }

        $sent = 0;

        foreach ($this->recipients($matches) as $role => $users) {
            foreach (array_chunk($users, 500, true) as $chunk) {
                $sent += $this->deliver($role, $chunk, $date, $daysBefore);
            }
        }

        return $sent;
    }

    /**
     * Partidos por jugar de ese día con los dos equipos definidos, en torneos en curso de ligas activas.
     *
     * @return Collection<int, GameMatch>
     */
    private function matchesOn(CarbonImmutable $date): Collection
    {
        return GameMatch::query()
            ->where('status', MatchStatus::SCHEDULED)
            ->whereBetween('match_datetime', [$date->startOfDay(), $date->endOfDay()])
            ->whereNotNull('home_registration_id')
            ->whereNotNull('away_registration_id')
            ->whereHas('tournament', fn (Builder $tournament) => $tournament
                ->whereIn('status', [TournamentStatus::IN_PROGRESS, TournamentStatus::PLAYOFFS])
                ->whereHas('league', fn (Builder $league) => $league->where('status', LeagueStatus::ACTIVE)))
            ->with(['field', 'tournament', 'home.team', 'away.team'])
            ->orderBy('match_datetime')
            ->orderBy('id')
            ->get();
    }

    /**
     * Partidos de cada persona por rol. Quien juega y es delegado del mismo equipo solo recibe el aviso de jugador; un
     * suspendido o vetado no recibe el de jugador, pero sí el de delegado o árbitro.
     *
     * @param  Collection<int, GameMatch>  $matches
     * @return array<string, array<int, list<Item>>>
     */
    private function recipients(Collection $matches): array
    {
        $registrationIds = $matches->flatMap(fn (GameMatch $match) => [$match->home_registration_id, $match->away_registration_id])
            ->filter()->unique()->values()->all();
        $players = $this->playersByRegistration($registrationIds);
        $referees = LeagueReferee::query()
            ->whereIn('user_id', $matches->pluck('referee_user_id')->filter()->unique()->values())
            ->where('status', LeagueRefereeStatus::ACTIVE)
            ->get(['league_id', 'user_id'])
            ->mapWithKeys(fn (LeagueReferee $row) => ["{$row->league_id}-{$row->user_id}" => true])
            ->all();

        $recipients = [self::PLAYER => [], self::MANAGER => [], self::REFEREE => []];

        foreach ($matches as $match) {
            foreach ([$match->home, $match->away] as $side) {
                if ($side === null) {
                    continue;
                }

                $item = ['match' => $match, 'team' => $this->teamName($side), 'team_id' => (int) $side->team_id];
                $playerIds = $this->withoutSuspended($match, $players[$side->id] ?? []);

                foreach ($playerIds as $userId) {
                    $recipients[self::PLAYER][$userId][] = $item;
                }

                $managerId = $side->team?->manager_user_id;

                if ($managerId !== null && ! in_array((int) $managerId, $playerIds, true)) {
                    $recipients[self::MANAGER][(int) $managerId][] = $item;
                }
            }

            if ($match->referee_user_id !== null && isset($referees["{$match->tournament?->league_id}-{$match->referee_user_id}"])) {
                $recipients[self::REFEREE][$match->referee_user_id][] = ['match' => $match, 'team' => '', 'team_id' => 0];
            }
        }

        return $recipients;
    }

    /**
     * @param  array<int, int>  $users  Usuarios por id de jugador
     * @return list<int>
     */
    private function withoutSuspended(GameMatch $match, array $users): array
    {
        $suspended = $this->suspensions->suspended((int) $match->tournament_id, array_keys($users), $match->match_datetime, $match->id);

        return array_values(array_diff_key($users, $suspended));
    }

    /**
     * Usuarios de cada inscripción por id de jugador: activos en la plantilla y sin veto. La suspensión se revisa por
     * partido, porque depende de su fecha.
     *
     * @param  array<array-key, mixed>  $registrationIds
     * @return array<int, array<int, int>>
     */
    private function playersByRegistration(array $registrationIds): array
    {
        $rows = DB::table('rosters as r')
            ->join('players as p', 'p.id', '=', 'r.player_id')
            ->join('tournaments as t', 't.id', '=', 'r.tournament_id')
            ->whereIn('r.registration_id', $registrationIds)
            ->where('r.status', RosterStatus::ACTIVE->value)
            ->whereNotExists(fn ($ban) => $ban->from('player_league_bans as b')
                ->whereColumn('b.player_id', 'r.player_id')
                ->whereColumn('b.league_id', 't.league_id')
                ->whereNull('b.lifted_at'))
            ->distinct()
            ->get(['r.registration_id', 'r.player_id', 'p.user_id']);

        $players = [];

        foreach ($rows as $row) {
            /** @var stdClass $row */
            $players[self::int($row->registration_id)][self::int($row->player_id)] = self::int($row->user_id);
        }

        return $players;
    }

    /**
     * @param  array<int, list<Item>>  $users
     */
    private function deliver(string $role, array $users, CarbonImmutable $date, int $daysBefore): int
    {
        $tokens = PushToken::query()
            ->whereIn('user_id', array_keys($users))
            ->whereHas('user', fn (Builder $user) => $user->where('is_active', true))
            ->orderBy('id')
            ->get(['user_id', 'token'])
            ->groupBy('user_id');

        $messages = [];
        $sent = 0;

        foreach ($users as $userId => $items) {
            $phones = $tokens->get($userId);

            // Se aparta antes de mandar: si el comando corre dos veces, la segunda no encuentra nada que enviar.
            if ($phones === null || ! $this->claim($userId, $role, $date, $daysBefore)) {
                continue;
            }

            $message = $this->message($role, $items, $date, $daysBefore);
            $sent++;

            foreach ($phones as $phone) {
                $messages[] = ['to' => $phone->token] + $message;
            }
        }

        $this->push->deliver($messages);

        return $sent;
    }

    private function claim(int $userId, string $role, CarbonImmutable $date, int $daysBefore): bool
    {
        return DB::table('match_reminders')->insertOrIgnore([
            'user_id' => $userId,
            'role' => $role,
            'match_date' => $date->toDateString(),
            'days_before' => $daysBefore,
            'sent_at' => now(),
        ]) === 1;
    }

    /**
     * @param  list<Item>  $items
     * @return array<string, mixed>
     */
    private function message(string $role, array $items, CarbonImmutable $date, int $daysBefore): array
    {
        $day = $daysBefore === 1 ? null : 'el '.self::WEEKDAYS[$date->dayOfWeek];
        $matchIds = array_values(array_unique(array_map(fn (array $item) => $item['match']->id, $items)));
        $single = count($items) === 1;
        $key = "reminder-{$role}-{$date->toDateString()}";

        return [
            'title' => $single ? $this->title($role, $items[0]['team'], $day) : $this->titleOfMany($role, $items, $day),
            'body' => $single ? $this->body($role, $items[0], $daysBefore) : 'Abre Velto para ver los horarios',
            'data' => ['type' => 'match_reminder', 'role' => $role] + (count($matchIds) === 1 ? ['match_id' => $matchIds[0]] : []),
            'sound' => 'default',
            'priority' => 'high',
            // "Mañana" deja de ser cierto a medianoche.
            'ttl' => (int) now()->secondsUntilEndOfDay(),
            // El de 1 día ocupa el lugar del de 3 días.
            'tag' => $key,
            'collapseId' => $key,
        ];
    }

    private function title(string $role, string $team, ?string $day): string
    {
        return match ($role) {
            self::PLAYER => $day === null ? 'Mañana juegas' : "Juegas {$day}",
            self::MANAGER => $day === null ? "Mañana juega {$team}" : "{$team} juega {$day}",
            default => $day === null ? 'Mañana arbitras' : "Arbitras {$day}",
        };
    }

    /**
     * @param  list<Item>  $items
     */
    private function titleOfMany(string $role, array $items, ?string $day): string
    {
        $when = $day === null ? 'Mañana' : ucfirst($day);
        $count = count($items);

        if ($role === self::MANAGER) {
            $teams = count(array_unique(array_column($items, 'team_id')));

            return $teams === 1 ? "{$when} {$items[0]['team']} juega {$count} partidos" : "{$when} juegan tus {$teams} equipos";
        }

        return $role === self::PLAYER ? "{$when} juegas {$count} partidos" : "{$when} arbitras {$count} partidos";
    }

    /**
     * @param  Item  $item
     */
    private function body(string $role, array $item, int $daysBefore): string
    {
        $match = $item['match'];
        $home = $this->teamName($match->home);
        $away = $this->teamName($match->away);
        $rival = (int) $match->home?->team_id === $item['team_id'] ? $away : $home;
        $time = $match->match_datetime === null ? null : $this->time($match->match_datetime);

        return implode("\n", array_filter([
            $role === self::MANAGER ? "vs {$rival}" : "{$home} vs {$away}",
            implode(' · ', array_filter([$time, $match->field?->name])),
            $role === self::REFEREE && $daysBefore === 1 ? 'Abre Velto y descarga las plantillas' : null,
        ]));
    }

    /** "8:00 p.m." */
    private function time(CarbonInterface $at): string
    {
        return $at->format('g:i').($at->hour < 12 ? ' a.m.' : ' p.m.');
    }

    private function teamName(?Registration $side): string
    {
        return $side->team->name ?? 'Equipo por definir';
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
