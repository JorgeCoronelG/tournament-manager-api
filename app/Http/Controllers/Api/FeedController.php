<?php

namespace App\Http\Controllers\Api;

use App\Contracts\Services\FeedServiceInterface;
use App\Core\BaseApiController;
use App\Core\Enum\Message;
use App\Exceptions\CustomErrorException;
use App\Http\Resources\Feed\FeedMatchResource;
use App\Models\GameMatch;
use App\Models\Tournament;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * App móvil, todos los roles: Inicio (por semana, o la portada vieja de hoy, próximos y resultados), detalle de un
 * partido y Tabla.
 * Filtros de Inicio: `tournament_id` y `mine=1` (solo los partidos de los equipos del usuario).
 */
class FeedController extends BaseApiController
{
    public function __construct(protected FeedServiceInterface $feedService) {}

    public function home(Request $request): JsonResponse
    {
        $home = $this->feedService->home($this->actor($request), $this->parseId($request, 'tournament_id'), $this->parseBool($request, 'mine') ?? false);

        return $this->successResponse([
            'today' => FeedMatchResource::collection($home['today']),
            'upcoming' => FeedMatchResource::collection($home['upcoming']),
            'results' => $this->pageResponse($home['results']),
            'tournaments' => $home['tournaments']->map(fn (Tournament $tournament) => [
                'id' => $tournament->id,
                'name' => $tournament->name,
                'status' => $tournament->status->value,
                'league_name' => $tournament->league->name ?? '',
            ])->values(),
            'my_registration_ids' => $home['my_registration_ids'],
        ], Response::HTTP_OK);
    }

    /**
     * Inicio por semana (rediseño de Jorge, 17 dic 2026). `start` es cualquier día de la semana (Y-m-d); sin él,
     * la semana actual. Filtros: `tournament_id` y `mine=1`.
     */
    public function week(Request $request): JsonResponse
    {
        $start = $this->parseDate($request, 'start') ?? CarbonImmutable::now();
        // Semanas de lunes a domingo, igual que en el panel web (Jorge, 22 dic 2026).
        $start = $start->startOfDay()->subDays($start->dayOfWeekIso - 1);

        $week = $this->feedService->week($this->actor($request), $start, $this->parseId($request, 'tournament_id'), $this->parseBool($request, 'mine') ?? false);

        return $this->successResponse([
            'start' => $week['start'],
            'matches' => FeedMatchResource::collection($week['matches']),
            'reminders' => FeedMatchResource::collection($week['reminders']),
            'tournaments' => $week['tournaments']->map(fn (Tournament $tournament) => [
                'id' => $tournament->id,
                'name' => $tournament->name,
                'status' => $tournament->status->value,
                'league_name' => $tournament->league->name ?? '',
            ])->values(),
            'my_registration_ids' => $week['my_registration_ids'],
            'other_teams_play' => $week['other_teams_play'],
            'nearest_date' => $week['nearest_date'],
        ], Response::HTTP_OK);
    }

    /**
     * Días con partidos entre `from` y `to` (Y-m-d, máximo 62 días) con los filtros de Inicio: puntos del calendario.
     */
    public function calendar(Request $request): JsonResponse
    {
        $from = $this->parseDate($request, 'from') ?? CarbonImmutable::now()->startOfMonth();
        $to = $this->parseDate($request, 'to') ?? $from->endOfMonth();

        if ($to->lessThan($from) || $from->diffInDays($to) > 62) {
            throw new CustomErrorException(Message::INVALID_QUERY_PARAMETER, Response::HTTP_BAD_REQUEST);
        }

        return $this->successResponse([
            'dates' => $this->feedService->calendar($this->actor($request), $from, $to, $this->parseId($request, 'tournament_id'), $this->parseBool($request, 'mine') ?? false),
        ], Response::HTTP_OK);
    }

    public function results(Request $request): JsonResponse
    {
        $cursor = $request->query('cursor');
        $offset = is_string($cursor) && ctype_digit($cursor) ? (int) $cursor : 0;

        return $this->successResponse($this->pageResponse($this->feedService->results(
            $this->actor($request),
            $this->parseId($request, 'tournament_id'),
            $this->parseBool($request, 'mine') ?? false,
            $offset
        )), Response::HTTP_OK);
    }

    public function match(Request $request, GameMatch $match): JsonResponse
    {
        $detail = $this->feedService->match($this->actor($request), $match);

        return $this->successResponse(
            (new FeedMatchResource($detail['match']))->resolve($request) + [
                'events' => $detail['events'],
                'lineups' => $detail['lineups'],
                'my_registration_ids' => $detail['my_registration_ids'],
            ],
            Response::HTTP_OK
        );
    }

    public function stats(Request $request, Tournament $tournament): JsonResponse
    {
        return $this->successResponse($this->feedService->stats($this->actor($request), $tournament), Response::HTTP_OK);
    }

    /**
     * @param  array{data: Collection<int, GameMatch>, next_cursor: string|null}  $page
     * @return array<string, mixed>
     */
    private function pageResponse(array $page): array
    {
        return ['data' => FeedMatchResource::collection($page['data']), 'next_cursor' => $page['next_cursor']];
    }

    private function parseDate(Request $request, string $key): ?CarbonImmutable
    {
        if (! $request->filled($key)) {
            return null;
        }

        $value = $request->query($key);

        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1 || ! checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
            throw new CustomErrorException(Message::INVALID_QUERY_PARAMETER, Response::HTTP_BAD_REQUEST);
        }

        return CarbonImmutable::createFromFormat('Y-m-d', $value)?->startOfDay()
            ?? throw new CustomErrorException(Message::INVALID_QUERY_PARAMETER, Response::HTTP_BAD_REQUEST);
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
