<?php

namespace App\Services;

use App\Contracts\Services\MatchLiveNoticeServiceInterface;
use App\Core\Enum\RosterStatus;
use App\Models\GameMatch;
use App\Models\PushToken;
use App\Models\Registration;
use App\Notifications\Channels\ExpoPushChannel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class MatchLiveNoticeService implements MatchLiveNoticeServiceInterface
{
    /** Un aviso del partido en curso que no se pudo entregar en una hora ya no sirve. */
    private const LIVE_TTL_SECONDS = 3600;

    public function __construct(protected ExpoPushChannel $push) {}

    public function started(GameMatch $match): void
    {
        [$home, $away] = $this->teamNames($match);

        $this->send($match, 'match_started', 'Empezó el partido', "{$home} vs {$away}\nSíguelo en vivo");
    }

    public function finished(GameMatch $match, int $homeScore, int $awayScore, ?int $homePenalties, ?int $awayPenalties): void
    {
        [$home, $away] = $this->teamNames($match);
        $penalties = $homePenalties === null || $awayPenalties === null ? '' : " ({$homePenalties} - {$awayPenalties} en penales)";

        $this->send($match, 'match_finished', 'Terminó el partido', "{$home} {$homeScore} - {$awayScore} {$away}{$penalties}\nMira el resumen", live: false);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function teamNames(GameMatch $match): array
    {
        $match->loadMissing(['home.team', 'away.team']);
        $name = fn (?Registration $side): string => $side->team->name ?? 'Equipo por definir';

        return [$name($match->home), $name($match->away)];
    }

    private function send(GameMatch $match, string $type, string $title, string $body, bool $live = true): void
    {
        $message = [
            'title' => $title,
            'body' => $body,
            'data' => ['type' => $type, 'match_id' => $match->id],
            'sound' => 'default',
            'priority' => 'high',
            // El aviso del final ocupa el lugar del que avisó el inicio (Android y iPhone).
            'tag' => "match-{$match->id}",
            'collapseId' => "match-{$match->id}",
        ] + ($live ? ['ttl' => self::LIVE_TTL_SECONDS] : []);

        defer(fn () => $this->push->deliver(array_map(
            fn (string $token): array => ['to' => $token] + $message,
            $this->tokens($match),
        )));
    }

    /**
     * Celulares de los jugadores activos y los delegados de los dos equipos, sin repetir.
     *
     * @return list<string>
     */
    private function tokens(GameMatch $match): array
    {
        $registrationIds = array_values(array_filter([$match->home_registration_id, $match->away_registration_id]));

        $players = DB::table('rosters')
            ->join('players', 'players.id', '=', 'rosters.player_id')
            ->whereIn('rosters.registration_id', $registrationIds)
            ->where('rosters.status', RosterStatus::ACTIVE->value)
            ->select('players.user_id');
        $managers = DB::table('registrations')
            ->join('teams', 'teams.id', '=', 'registrations.team_id')
            ->whereIn('registrations.id', $registrationIds)
            ->whereNotNull('teams.manager_user_id')
            ->select('teams.manager_user_id');

        /** @var list<string> $tokens */
        $tokens = PushToken::query()
            ->where(fn (Builder $query) => $query->whereIn('user_id', $players)->orWhereIn('user_id', $managers))
            ->when($match->referee_user_id !== null, fn (Builder $query) => $query->where('user_id', '!=', $match->referee_user_id))
            ->whereHas('user')
            ->orderBy('id')
            ->pluck('token')
            ->all();

        return $tokens;
    }
}
