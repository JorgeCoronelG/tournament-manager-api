<?php

namespace App\Repositories;

use App\Contracts\Repositories\LeagueRepositoryInterface;
use App\Core\BaseRepository;
use App\Core\Classes\ListQuery;
use App\Core\Enum\LeagueStatus;
use App\Models\League;
use App\Models\Tournament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * @extends BaseRepository<League>
 */
class LeagueRepository extends BaseRepository implements LeagueRepositoryInterface
{
    public function __construct(League $entity)
    {
        parent::__construct($entity);
    }

    public function paginateManaged(ListQuery $query, ?int $adminUserId, ?string $search, ?LeagueStatus $status = null): LengthAwarePaginator
    {
        return $this->entity->newQuery()
            ->filter($query->filters)
            ->applySort($query->sort)
            ->when($adminUserId !== null, fn (Builder $builder) => $builder->where('admin_user_id', $adminUserId))
            ->when($status !== null, fn (Builder $builder) => $builder->where('status', $status))
            ->when($search !== null, function (Builder $builder) use ($search) {
                $builder->where(function (Builder $group) use ($search) {
                    $group->where('name', 'LIKE', "%{$search}%")
                        ->orWhereHas('admin', function (Builder $admin) use ($search) {
                            $admin->where(function (Builder $fields) use ($search) {
                                $fields->where('first_name', 'LIKE', "%{$search}%")
                                    ->orWhere('last_name', 'LIKE', "%{$search}%")
                                    ->orWhere('email', 'LIKE', "%{$search}%");
                            });
                        });
                });
            })
            ->with('admin')
            ->paginate($query->perPage)
            ->withQueryString();
    }

    public function paginateAccessible(ListQuery $query, ?int $adminUserId, ?string $search, ?LeagueStatus $status = null): LengthAwarePaginator
    {
        return $this->entity->newQuery()
            ->applySort($query->sort)
            ->when($adminUserId !== null, fn (Builder $builder) => $builder->where('admin_user_id', $adminUserId))
            ->when($status !== null, fn (Builder $builder) => $builder->where('status', $status))
            ->when($search !== null, fn (Builder $builder) => $builder->where('name', 'LIKE', "%{$search}%"))
            ->paginate($query->perPage)
            ->withQueryString();
    }

    public function countByAdmin(int $adminUserId): int
    {
        return $this->entity->newQuery()->where('admin_user_id', $adminUserId)->count();
    }

    public function findWithBillableTournaments(): Collection
    {
        return $this->entity->newQuery()
            // Una liga eliminada conserva lo facturable de sus torneos.
            ->withoutGlobalScope(SoftDeletingScope::class)
            ->whereHas('tournaments', function (Builder $tournaments): void {
                /** @var Builder<Tournament> $tournaments */
                $tournaments->billable();
            })
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }
}
