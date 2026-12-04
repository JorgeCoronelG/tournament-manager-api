<?php

namespace App\Services;

use App\Contracts\Repositories\DiscountRepositoryInterface;
use App\Contracts\Repositories\LeaguePlanRepositoryInterface;
use App\Contracts\Repositories\PlanRepositoryInterface;
use App\Contracts\Repositories\TournamentRepositoryInterface;
use App\Contracts\Services\LeaguePlanServiceInterface;
use App\Core\BaseService;
use App\Core\Enum\Message;
use App\Exceptions\CustomErrorException;
use App\Models\Discount;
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
        protected TournamentRepositoryInterface $tournamentRepository,
        protected DiscountRepositoryInterface $discountRepository
    ) {
        parent::__construct($leaguePlanRepository);
    }

    public function findByLeague(League $league): Collection
    {
        return $this->leaguePlanRepository->findByLeague($league);
    }

    public function assign(League $league, int $planId, int $quantity, User $actor, ?int $discountId = null): LeaguePlan
    {
        $plan = $this->planRepository->findById($planId);

        if (! $plan->is_active) {
            throw new CustomErrorException(Message::PLAN_INACTIVE_NOT_ASSIGNABLE, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $discount = $discountId === null ? null : $this->assignableDiscount($discountId);

        return DB::transaction(function () use ($league, $plan, $quantity, $actor, $discount): LeaguePlan {
            $leaguePlan = $this->leaguePlanRepository->createForLeague($league, [
                'plan_id' => $plan->id,
                'quantity' => $quantity,
                'plan_name' => $plan->name,
                'max_teams' => $plan->max_teams,
                'monthly_price' => $plan->monthly_price,
            ], $actor->id);

            return $discount === null ? $leaguePlan : $this->leaguePlanRepository->applyDiscount($leaguePlan, $discount);
        });
    }

    public function change(LeaguePlan $leaguePlan, ?int $quantity, bool $changeDiscount, ?int $discountId): LeaguePlan
    {
        // Misma fila bloqueada que al activar un torneo: ni la ocupación ni los usos cambian entre la lectura y el
        // guardado.
        return DB::transaction(function () use ($leaguePlan, $quantity, $changeDiscount, $discountId): LeaguePlan {
            $this->tournamentRepository->lockLeague($leaguePlan->league_id);
            // La copia leída antes del bloqueo puede tener usos atrasados y el reinicio a 0 no se guardaría.
            $leaguePlan->refresh();

            if ($quantity !== null) {
                if ($quantity < $leaguePlan->occupied()) {
                    throw new CustomErrorException(Message::LEAGUE_PLAN_QUANTITY_BELOW_OCCUPIED, Response::HTTP_UNPROCESSABLE_ENTITY);
                }

                $this->leaguePlanRepository->updateQuantity($leaguePlan, $quantity);
            }

            if ($changeDiscount && $discountId !== $leaguePlan->discount_id) {
                $this->leaguePlanRepository->applyDiscount(
                    $leaguePlan,
                    $discountId === null ? null : $this->assignableDiscount($discountId)
                );
            }

            return $leaguePlan;
        });
    }

    /**
     * @throws CustomErrorException
     */
    private function assignableDiscount(int $discountId): Discount
    {
        $discount = $this->discountRepository->findById($discountId);

        if (! $discount->is_active) {
            throw new CustomErrorException(Message::DISCOUNT_INACTIVE_NOT_ASSIGNABLE, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $discount;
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
