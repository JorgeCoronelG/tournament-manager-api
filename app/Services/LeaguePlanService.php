<?php

namespace App\Services;

use App\Contracts\Repositories\LeaguePlanRepositoryInterface;
use App\Contracts\Repositories\PlanRepositoryInterface;
use App\Contracts\Repositories\TournamentRepositoryInterface;
use App\Contracts\Services\LeaguePlanServiceInterface;
use App\Core\BaseService;
use App\Core\Enum\Message;
use App\Exceptions\CustomErrorException;
use App\Models\League;
use App\Models\LeaguePlan;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * @extends BaseService<LeaguePlan>
 */
class LeaguePlanService extends BaseService implements LeaguePlanServiceInterface
{
    public function __construct(
        protected LeaguePlanRepositoryInterface $leaguePlanRepository,
        protected PlanRepositoryInterface $planRepository,
        protected TournamentRepositoryInterface $tournamentRepository
    ) {
        parent::__construct($leaguePlanRepository);
    }

    public function findByLeague(League $league): Collection
    {
        return $this->leaguePlanRepository->findByLeague($league);
    }

    public function assign(League $league, int $planId, int $quantity, User $actor): LeaguePlan
    {
        $plan = $this->planRepository->findById($planId);

        if (! $plan->is_active) {
            throw new CustomErrorException(Message::PLAN_INACTIVE_NOT_ASSIGNABLE, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->leaguePlanRepository->createForLeague($league, [
            'plan_id' => $plan->id,
            'quantity' => $quantity,
            'plan_name' => $plan->name,
            'max_teams' => $plan->max_teams,
            'monthly_price' => $plan->monthly_price,
        ], $actor->id);
    }

    public function changeQuantity(LeaguePlan $leaguePlan, int $quantity): LeaguePlan
    {
        // Misma fila bloqueada que al activar un torneo: la ocupación no cambia entre la lectura y el guardado.
        return DB::transaction(function () use ($leaguePlan, $quantity): LeaguePlan {
            $this->tournamentRepository->lockLeague($leaguePlan->league_id);

            if ($quantity < $leaguePlan->occupied()) {
                throw new CustomErrorException(Message::LEAGUE_PLAN_QUANTITY_BELOW_OCCUPIED, Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            return $this->leaguePlanRepository->updateQuantity($leaguePlan, $quantity);
        });
    }

    public function remove(LeaguePlan $leaguePlan): void
    {
        DB::transaction(function () use ($leaguePlan): void {
            $this->tournamentRepository->lockLeague($leaguePlan->league_id);

            if ($leaguePlan->occupied() > 0) {
                throw new CustomErrorException(Message::LEAGUE_PLAN_IN_USE, Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $this->leaguePlanRepository->deleteModel($leaguePlan);
        });
    }
}
