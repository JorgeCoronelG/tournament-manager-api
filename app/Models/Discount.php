<?php

namespace App\Models;

use App\Core\Enum\DiscountDuration;
use Database\Factories\DiscountFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Discount extends Model
{
    /** @use HasFactory<DiscountFactory> */
    use HasFactory;

    public const NAME_MAX_LENGTH = 100;

    public const MIN_PERCENTAGE = 0.01;

    public const MAX_PERCENTAGE = 100;

    public const MIN_MONTHS = 1;

    public const MAX_MONTHS = 60;

    /**
     * is_active no se asigna en masa: solo cambia con su propio PATCH.
     *
     * @var list<string>
     */
    protected $fillable = ['name', 'percentage', 'duration_type', 'duration_months'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['is_active' => true];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'percentage' => 'float',
        'duration_type' => DiscountDuration::class,
        'duration_months' => 'integer',
        'is_active' => 'boolean',
    ];

    /**
     * Un descuento está en uso cuando algún plan de una liga lo referencia o algún torneo lo recibió; entonces su
     * porcentaje y su duración quedan fijos, aunque después se quite de todos los planes.
     */
    public function isInUse(): bool
    {
        return $this->plansCount() > 0 || $this->tournamentsCount() > 0;
    }

    /**
     * Planes de liga que tienen este descuento. Los listados lo precargan con withCount('leaguePlans').
     */
    public function plansCount(): int
    {
        $preloaded = $this->getAttributes()['league_plans_count'] ?? null;

        return is_numeric($preloaded) ? (int) $preloaded : $this->leaguePlans()->count();
    }

    /**
     * @return HasMany<LeaguePlan, $this>
     */
    public function leaguePlans(): HasMany
    {
        return $this->hasMany(LeaguePlan::class);
    }

    /**
     * Torneos que recibieron este descuento al activarse. Los listados lo precargan con withCount('tournaments').
     */
    public function tournamentsCount(): int
    {
        $preloaded = $this->getAttributes()['tournaments_count'] ?? null;

        return is_numeric($preloaded) ? (int) $preloaded : $this->tournaments()->count();
    }

    /**
     * @return HasMany<Tournament, $this>
     */
    public function tournaments(): HasMany
    {
        return $this->hasMany(Tournament::class);
    }
}
