<?php

namespace App\Data\Tournaments;

use App\Core\Enum\Sport;
use App\Core\Enum\TournamentGender;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

class TournamentData extends Data
{
    public function __construct(
        public string $name,
        public TournamentGender $gender,
        public string $start_date,
        public ?Sport $sport = null,
        public ?int $min_age = null,
        public ?int $max_age = null,
        public ?int $max_roster_size = null,
        public ?int $min_matches_for_playoffs = null,
        public ?int $rounds = null,
        public ?int $match_duration_minutes = null,
        public ?int $walkover_goals = null,
        /** @var list<string>|null */
        public ?array $tiebreakers = null,
        /** null es «sin límite»; Optional, que no vino en la petición (y toArray() lo omite). */
        public int|null|Optional $yellow_card_limit = new Optional,
    ) {}
}
