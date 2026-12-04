<?php

namespace App\Repositories;

use App\Contracts\Repositories\LeaguePlanRepositoryInterface;
use App\Core\BaseRepository;
use App\Models\Discount;
use App\Models\League;
use App\Models\LeaguePlan;
use Illuminate\Database\Eloquent\Collection;

/**
 * @extends BaseRepository<LeaguePlan>
 */
class LeaguePlanRepository extends BaseRepository implements LeaguePlanRepositoryInterface
{
    public function __construct(LeaguePlan $entity)
    {
        parent::__construct($entity);
    }

    public function findByLeague(League $league): Collection
    {
        return $this->entity->newQuery()
            ->where('league_id', $league->id)
            ->withCount('occupyingTournaments')
            ->orderBy('max_teams')
            ->orderBy('id')
            ->get();
    }

    public function createForLeague(League $league, array $data, int $createdBy): LeaguePlan
    {
        $leaguePlan = $this->entity->newInstance($data);
        $leaguePlan->forceFill(['league_id' => $league->id, 'created_by' => $createdBy]);
        $leaguePlan->saveOrFail();

        return $leaguePlan;
    }

    public function updateQuantity(LeaguePlan $leaguePlan, int $quantity): LeaguePlan
    {
        $leaguePlan->fill(['quantity' => $quantity]);
        $leaguePlan->saveOrFail();

        return $leaguePlan;
    }

    public function applyDiscount(LeaguePlan $leaguePlan, ?Discount $discount): LeaguePlan
    {
        $leaguePlan->forceFill([
            'discount_id' => $discount?->id,
            'discount_name' => $discount?->name,
            'discount_percentage' => $discount?->percentage,
            'discount_duration_type' => $discount?->duration_type,
            'discount_duration_months' => $discount?->duration_months,
            'discount_uses' => 0,
        ]);
        $leaguePlan->saveOrFail();

        return $leaguePlan;
    }

    public function consumeDiscount(LeaguePlan $leaguePlan): bool
    {
        return $this->entity->newQuery()
            ->whereKey($leaguePlan->id)
            ->whereNotNull('discount_name')
            ->whereColumn('discount_uses', '<', 'quantity')
            ->increment('discount_uses') === 1;
    }

    public function deleteModel(LeaguePlan $leaguePlan): void
    {
        $leaguePlan->delete();
    }
}
