<?php

namespace App\Models;

use Database\Factories\PlanFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    /** @use HasFactory<PlanFactory> */
    use HasFactory;

    public const MIN_TEAMS = 2;

    public const MAX_TEAMS = 65535;

    public const MAX_MONTHLY_PRICE = 99999999.99;

    public const NAME_MAX_LENGTH = 100;

    /**
     * is_active no se asigna en masa: solo cambia con su propio PATCH.
     *
     * @var list<string>
     */
    protected $fillable = ['name', 'max_teams', 'monthly_price'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['is_active' => true];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'max_teams' => 'integer',
        'monthly_price' => 'float',
        'is_active' => 'boolean',
    ];

    /**
     * Un plan está en uso cuando algún plan de una liga no eliminada lo referencia; entonces su tope y su precio
     * quedan fijos. Los listados lo precargan con withExists('leaguePlansInUse') para no consultar por fila.
     */
    public function isInUse(): bool
    {
        return (bool) ($this->getAttributes()['league_plans_in_use_exists'] ?? $this->leaguePlansInUse()->exists());
    }

    /**
     * @return HasMany<LeaguePlan, $this>
     */
    public function leaguePlans(): HasMany
    {
        return $this->hasMany(LeaguePlan::class);
    }

    /**
     * Planes de liga que cuentan para el uso: los de ligas eliminadas se conservan como historial, pero no bloquean.
     *
     * @return HasMany<LeaguePlan, $this>
     */
    public function leaguePlansInUse(): HasMany
    {
        return $this->leaguePlans()->whereHas('league');
    }
}
