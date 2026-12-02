<?php

namespace App\Services;

use App\Contracts\Repositories\ScheduleRepositoryInterface;
use App\Contracts\Services\ScheduleServiceInterface;
use App\Core\Enum\Message;
use App\Core\Enum\TournamentStatus;
use App\Exceptions\CustomErrorException;
use App\Helpers\ScheduleCapacity;
use App\Models\Tournament;
use App\Models\TournamentScheduleBlock;
use App\Models\TournamentScheduleWindow;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ScheduleService implements ScheduleServiceInterface
{
    /** Tope de semanas que se recorren para ubicar las jornadas. */
    public const MAX_WEEKS = 52;

    public function __construct(
        protected ScheduleRepositoryInterface $scheduleRepository,
        protected FieldAvailability $fieldAvailability,
    ) {}

    public function show(Tournament $tournament): array
    {
        return [
            'schedule_start_date' => $tournament->effectiveScheduleStartDate()->toDateString(),
            'match_duration_minutes' => $tournament->match_duration_minutes,
            'windows' => $this->scheduleRepository->windows($tournament->id)->map(fn (TournamentScheduleWindow $window) => [
                'weekday' => (int) $window->weekday,
                'field' => ['id' => $window->field_id, 'name' => $window->field->name ?? null],
                'start_time' => ScheduleCapacity::time(ScheduleCapacity::minutes($window->start_time)),
                'end_time' => ScheduleCapacity::time(ScheduleCapacity::minutes($window->end_time)),
            ])->values()->all(),
            'blocks' => $this->scheduleRepository->blocks($tournament->id)->map(fn (TournamentScheduleBlock $block) => [
                'date' => $block->date->toDateString(),
                'field' => $block->field_id === null ? null : ['id' => $block->field_id, 'name' => $block->field->name ?? null],
                'start_time' => $block->start_time === null ? null : ScheduleCapacity::time(ScheduleCapacity::minutes($block->start_time)),
                'end_time' => $block->end_time === null ? null : ScheduleCapacity::time(ScheduleCapacity::minutes($block->end_time)),
                'reason' => $block->reason,
            ])->values()->all(),
        ];
    }

    public function save(Tournament $tournament, array $data): array
    {
        if (! in_array($tournament->status, [TournamentStatus::PLANNING, TournamentStatus::IN_PROGRESS, TournamentStatus::PLAYOFFS], true)) {
            throw new CustomErrorException(Message::SCHEDULE_NOT_EDITABLE, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $duration = $this->duration($tournament);
        $windows = $data['windows'];
        $blocks = $data['blocks'];

        $this->validateWindows($tournament, $windows, $duration);
        $this->validateBlocks($tournament, $blocks);

        $startDate = $data['schedule_start_date'];
        $this->validateStartDate($tournament, $startDate);

        // Sin fecha y sin ventanas no hay calendario: se deja en null para que siga al inicio del torneo.
        if ($startDate !== null || $windows !== []) {
            $startDate = $tournament->clampScheduleStartDate($startDate)->toDateString();
        }

        $this->scheduleRepository->replace($tournament, $startDate, $windows, $blocks);

        return $this->show($tournament->refresh());
    }

    public function capacity(Tournament $tournament): array
    {
        return $this->computeCapacity($tournament, $tournament->effectiveScheduleStartDate(), $this->loadWindows($tournament), $this->loadBlocks($tournament));
    }

    public function plan(Tournament $tournament, array $matchdays, int $limit): array
    {
        $names = [];

        foreach ($this->scheduleRepository->windows($tournament->id) as $window) {
            $names[(int) $window->field_id] = $window->field->name ?? '';
        }

        $planned = ScheduleCapacity::plan($tournament->effectiveScheduleStartDate(), $this->loadWindows($tournament), $this->loadBlocks($tournament), $this->duration($tournament), $matchdays, $limit);

        return $planned + ['names' => $names];
    }

    public function slotsOfDate(Tournament $tournament, string $date, ?array $config = null): array
    {
        if ($config !== null) {
            ['windows' => $windows, 'blocks' => $blocks] = $this->normalizeConfig($config);
            $day = CarbonImmutable::parse($date);
            $monday = $day->startOfWeek(CarbonImmutable::MONDAY);
            $slots = ScheduleCapacity::weekSlots($monday, $monday, $windows, $blocks, $this->duration($tournament));

            return array_values(array_filter($slots, fn (array $slot) => $slot['date'] === $day->toDateString()));
        }

        $day = CarbonImmutable::parse($date);
        $slots = ScheduleCapacity::weekSlots($day->startOfWeek(CarbonImmutable::MONDAY), $tournament->effectiveScheduleStartDate(), $this->loadWindows($tournament), $this->loadBlocks($tournament), $this->duration($tournament));

        return array_values(array_filter($slots, fn (array $slot) => $slot['date'] === $day->toDateString()));
    }

    public function firstSlotDate(Tournament $tournament): ?string
    {
        foreach ($this->plan($tournament, [], 12)['weeks'] as $week) {
            if ($week['slots'] !== []) {
                return $week['slots'][0]['date'];
            }
        }

        return null;
    }

    public function fitsWindows(Tournament $tournament, CarbonImmutable $at, ?int $fieldId): ?bool
    {
        $windows = $this->loadWindows($tournament);
        $startDate = $tournament->effectiveScheduleStartDate();

        if ($windows === []) {
            return null;
        }

        $date = $at->toDateString();
        $start = (int) $at->format('G') * 60 + (int) $at->format('i');
        $end = $start + $this->duration($tournament);

        if ($at->startOfDay()->lt($startDate)) {
            return false;
        }

        foreach ($this->loadBlocks($tournament) as $block) {
            if ($block['date'] === $date
                && ($block['field_id'] === null || $fieldId === null || $block['field_id'] === $fieldId)
                && ($block['start'] === null || $block['end'] === null || ScheduleCapacity::overlap(['start' => $start, 'end' => $end], ['start' => $block['start'], 'end' => $block['end']]))) {
                return false;
            }
        }

        foreach ($windows as $window) {
            if ($window['weekday'] === $at->dayOfWeekIso && ($fieldId === null || $window['field_id'] === $fieldId) && $start >= $window['start'] && $end <= $window['end']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array{weekday: int, field_id: int, start: int, end: int}>
     */
    private function loadWindows(Tournament $tournament): array
    {
        return array_values($this->scheduleRepository->windows($tournament->id)->map(fn (TournamentScheduleWindow $window) => [
            'weekday' => (int) $window->weekday,
            'field_id' => (int) $window->field_id,
            'start' => ScheduleCapacity::minutes($window->start_time),
            'end' => ScheduleCapacity::minutes($window->end_time),
        ])->all());
    }

    /**
     * @return list<array{date: string, field_id: int|null, start: int|null, end: int|null}>
     */
    private function loadBlocks(Tournament $tournament): array
    {
        return array_values($this->scheduleRepository->blocks($tournament->id)->map(fn (TournamentScheduleBlock $block) => [
            'date' => $block->date->toDateString(),
            'field_id' => $block->field_id === null ? null : (int) $block->field_id,
            'start' => $block->start_time === null ? null : ScheduleCapacity::minutes($block->start_time),
            'end' => $block->end_time === null ? null : ScheduleCapacity::minutes($block->end_time),
        ])->all());
    }

    /**
     * @param  array{windows: list<array{weekday: int, field_id: int, start_time: string, end_time: string}>, blocks: list<array{date: string, field_id: int|null, start_time: string|null, end_time: string|null}>}  $data
     * @return array{windows: list<array{weekday: int, field_id: int, start: int, end: int}>, blocks: list<array{date: string, field_id: int|null, start: int|null, end: int|null}>}
     */
    private function normalizeConfig(array $data): array
    {
        $windows = array_map(fn (array $window) => [
            'weekday' => $window['weekday'],
            'field_id' => $window['field_id'],
            'start' => ScheduleCapacity::minutes($window['start_time']),
            'end' => ScheduleCapacity::minutes($window['end_time']),
        ], $data['windows']);
        $blocks = array_map(fn (array $block) => [
            'date' => $block['date'],
            'field_id' => $block['field_id'],
            'start' => $block['start_time'] === null ? null : ScheduleCapacity::minutes($block['start_time']),
            'end' => $block['end_time'] === null ? null : ScheduleCapacity::minutes($block['end_time']),
        ], $data['blocks']);

        return ['windows' => $windows, 'blocks' => $blocks];
    }

    public function previewCapacity(Tournament $tournament, array $data): array
    {
        ['windows' => $windows, 'blocks' => $blocks] = $this->normalizeConfig($data);
        $startDate = $tournament->clampScheduleStartDate($data['schedule_start_date']);

        return $this->computeCapacity($tournament, $startDate, $windows, $blocks)
            + ['config_overlaps' => $this->configOverlaps($tournament, $windows)];
    }

    /**
     * Ventanas de otros torneos de la liga (en planeación o en curso) que coinciden con las recibidas en día de la
     * semana, cancha y horario (no se comparan fechas). El rango devuelto es la intersección. Solo informa.
     *
     * @param  list<array{weekday: int, field_id: int, start: int, end: int}>  $windows
     * @return list<array{tournament_id: int, tournament_name: string|null, field_id: int, field_name: string|null, weekday: int, start_time: string, end_time: string}>
     */
    private function configOverlaps(Tournament $tournament, array $windows): array
    {
        $overlaps = [];

        foreach ($this->scheduleRepository->windowsOfOtherTournaments($tournament->league_id, $tournament->id) as $other) {
            $range = ['start' => ScheduleCapacity::minutes($other->start_time), 'end' => ScheduleCapacity::minutes($other->end_time)];

            foreach ($windows as $window) {
                if ($window['weekday'] !== (int) $other->weekday || $window['field_id'] !== (int) $other->field_id || ! ScheduleCapacity::overlap($window, $range)) {
                    continue;
                }

                $overlaps[] = [
                    'tournament_id' => (int) $other->tournament_id,
                    'tournament_name' => $other->tournament?->name,
                    'field_id' => (int) $other->field_id,
                    'field_name' => $other->field?->name,
                    'weekday' => (int) $other->weekday,
                    'start_time' => ScheduleCapacity::time(max($window['start'], $range['start'])),
                    'end_time' => ScheduleCapacity::time(min($window['end'], $range['end'])),
                ];
            }
        }

        usort($overlaps, fn (array $a, array $b) => [$a['tournament_id'], $a['weekday'], $a['field_id'], $a['start_time']] <=> [$b['tournament_id'], $b['weekday'], $b['field_id'], $b['start_time']]);

        return $overlaps;
    }

    /**
     * @param  list<array{weekday: int, field_id: int, start: int, end: int}>  $windows
     * @param  list<array{date: string, field_id: int|null, start: int|null, end: int|null}>  $blocks
     * @return array<string, mixed>
     */
    private function computeCapacity(Tournament $tournament, CarbonImmutable $startDate, array $windows, array $blocks): array
    {
        $duration = $this->duration($tournament);
        $perMatchday = $this->scheduleRepository->matchesPerMatchday($tournament->id);
        $hasCalendar = $perMatchday !== [];

        // Las jornadas, en orden, van solo a las semanas con espacios; las de 0 espacios se saltan sin consumir jornada.
        $plan = ! $hasCalendar
            ? ['weeks' => [], 'assigned' => []]
            : ScheduleCapacity::plan($startDate, $windows, $blocks, $duration, array_keys($perMatchday), self::MAX_WEEKS);

        // Las semanas se asignan con los espacios configurados (igual que el generador); de cada jornada se descuentan
        // después los que ya ocupan partidos de otros torneos de la liga.
        $others = $plan['weeks'] === [] ? null : $this->fieldAvailability
            ->forRange($tournament->league_id, $plan['weeks'][0]['monday'], $plan['weeks'][array_key_last($plan['weeks'])]['monday']->addDays(7))
            ->withoutTournament($tournament->id);

        $matchdays = [];

        foreach ($perMatchday as $matchday => $required) {
            $week = isset($plan['assigned'][$matchday]) ? $plan['weeks'][$plan['assigned'][$matchday]] : null;
            $slotsConfigured = $week === null ? 0 : count($week['slots']);
            $slotsOccupied = 0;
            $occupiedBy = [];

            foreach ($week['slots'] ?? [] as $slot) {
                $occupant = $others?->occupant($slot['field_id'], $slot['date'], $slot['start'], $duration);

                if ($occupant !== null) {
                    $slotsOccupied++;
                    $occupiedBy[$occupant->id] = FieldAvailability::describe($occupant);
                }
            }

            $slotsAvailable = $slotsConfigured - $slotsOccupied;
            $matchdays[] = [
                'matchday' => $matchday,
                'week' => $week['week'] ?? null,
                'start_date' => $week === null ? null : $week['monday']->toDateString(),
                'end_date' => $week === null ? null : $week['monday']->addDays(6)->toDateString(),
                'matches_required' => $required,
                'slots_configured' => $slotsConfigured,
                'slots_occupied' => $slotsOccupied,
                'slots_available' => $slotsAvailable,
                'deficit' => max(0, $required - $slotsAvailable),
                'occupied_by_others' => array_values($occupiedBy),
            ];
        }

        $staleness = $this->staleness($tournament, $windows, $blocks, $duration, $startDate);

        return [
            'schedule_start_date' => $startDate->toDateString(),
            'match_duration_minutes' => $duration,
            'has_calendar' => $hasCalendar,
            'schedule_outdated' => $staleness['outdated'],
            'locked_outside_schedule' => $staleness['locked_outside'],
            'matchdays' => $matchdays,
            'warnings' => array_values(array_filter($matchdays, fn (array $matchday) => $matchday['deficit'] > 0)),
        ];
    }

    /**
     * Partidos no jugados con un horario que ya no existe entre los espacios actuales (ventana eliminada, bloqueo
     * nuevo, cancha distinta o cambio de duración): `outdated` si algún partido no fijado lo tiene, y
     * `locked_outside` con cuántos fijados a mano están fuera de los espacios (solo informativo).
     *
     * @param  list<array{weekday: int, field_id: int, start: int, end: int}>  $windows
     * @param  list<array{date: string, field_id: int|null, start: int|null, end: int|null}>  $blocks
     * @return array{outdated: bool, locked_outside: int}
     */
    private function staleness(Tournament $tournament, array $windows, array $blocks, int $duration, CarbonImmutable $startDate): array
    {
        $outdated = false;
        $lockedOutside = 0;
        $weekSlots = [];

        foreach ($this->scheduleRepository->timedMatches($tournament->id) as $match) {
            $monday = CarbonImmutable::parse($match['date'])->startOfWeek(CarbonImmutable::MONDAY);
            $weekSlots[$monday->toDateString()] ??= array_map(
                fn (array $slot) => "{$slot['date']}|{$slot['field_id']}|{$slot['start']}",
                ScheduleCapacity::weekSlots($monday, $startDate, $windows, $blocks, $duration)
            );

            if (in_array("{$match['date']}|{$match['field_id']}|{$match['start']}", $weekSlots[$monday->toDateString()], true)) {
                continue;
            }

            if ($match['locked']) {
                $lockedOutside++;
            } else {
                $outdated = true;
            }
        }

        return ['outdated' => $outdated, 'locked_outside' => $lockedOutside];
    }

    private function duration(Tournament $tournament): int
    {
        $raw = $tournament->getAttribute('match_duration_minutes');
        $minutes = is_numeric($raw) ? (int) $raw : 0;

        if ($minutes <= 0) {
            throw new CustomErrorException(Message::SCHEDULE_DURATION_REQUIRED, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $minutes;
    }

    /**
     * No se admite una fecha anterior al inicio del torneo, salvo que sea la ya guardada: así no se bloquean los
     * guardados que solo cambian ventanas o bloqueos (al persistir se corrige).
     */
    private function validateStartDate(Tournament $tournament, ?string $date): void
    {
        if ($date !== null
            && $date < $tournament->start_date->toDateString()
            && $date !== $tournament->schedule_start_date?->toDateString()) {
            throw ValidationException::withMessages(['schedule_start_date' => Message::SCHEDULE_START_DATE_BEFORE_TOURNAMENT]);
        }
    }

    /**
     * @param  list<array{weekday: int, field_id: int, start_time: string, end_time: string}>  $windows
     */
    private function validateWindows(Tournament $tournament, array $windows, int $duration): void
    {
        $ranges = [];

        foreach ($windows as $window) {
            $range = ['start' => ScheduleCapacity::minutes($window['start_time']), 'end' => ScheduleCapacity::minutes($window['end_time'])];

            if ($range['start'] >= $range['end']) {
                throw ValidationException::withMessages(['windows' => Message::SCHEDULE_TIME_ORDER]);
            }

            $ranges[] = $range + ['weekday' => $window['weekday'], 'field_id' => $window['field_id']];
        }

        foreach ($ranges as $i => $a) {
            foreach (array_slice($ranges, $i + 1) as $b) {
                if ($a['field_id'] === $b['field_id'] && $a['weekday'] === $b['weekday'] && ScheduleCapacity::overlap($a, $b)) {
                    throw ValidationException::withMessages(['windows' => Message::SCHEDULE_WINDOWS_OVERLAP]);
                }
            }
        }

        $this->assertFields($tournament, array_column($windows, 'field_id'), true, 'windows');

        foreach ($ranges as $range) {
            if ($duration > $range['end'] - $range['start']) {
                throw ValidationException::withMessages(['windows' => Message::SCHEDULE_WINDOW_TOO_SHORT]);
            }
        }
    }

    /**
     * @param  list<array{date: string, field_id: int|null, start_time: string|null, end_time: string|null, reason: string|null}>  $blocks
     */
    private function validateBlocks(Tournament $tournament, array $blocks): void
    {
        foreach ($blocks as $block) {
            if (($block['start_time'] === null) !== ($block['end_time'] === null)) {
                throw ValidationException::withMessages(['blocks' => Message::SCHEDULE_BLOCK_TIME_PAIR]);
            }

            if ($block['start_time'] !== null && $block['end_time'] !== null
                && ScheduleCapacity::minutes($block['start_time']) >= ScheduleCapacity::minutes($block['end_time'])) {
                throw ValidationException::withMessages(['blocks' => Message::SCHEDULE_TIME_ORDER]);
            }
        }

        $fieldIds = array_filter(array_column($blocks, 'field_id'), fn (?int $id) => $id !== null);

        // Un bloqueo puede apuntar a una cancha que luego se desactivó: basta con que sea de la liga.
        $this->assertFields($tournament, array_values($fieldIds), false, 'blocks');
    }

    /**
     * @param  list<int>  $fieldIds
     */
    private function assertFields(Tournament $tournament, array $fieldIds, bool $onlyActive, string $key): void
    {
        $distinct = array_values(array_unique($fieldIds));

        if ($distinct !== [] && $this->scheduleRepository->countLeagueFields($tournament->league_id, $distinct, $onlyActive) !== count($distinct)) {
            throw ValidationException::withMessages([$key => Message::SCHEDULE_FIELD_UNAVAILABLE]);
        }
    }
}
