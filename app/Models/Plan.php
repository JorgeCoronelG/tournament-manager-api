<?php

namespace App\Models;

use Database\Factories\PlanFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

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
     * Un plan está en uso cuando algún cupo de liga lo referencia; entonces su tope y su precio quedan fijos.
     *
     * Fase 2: la tabla de cupos aún no existe. Este es el único método que hay que completar para consultarla.
     */
    public function isInUse(): bool
    {
        return false;
    }
}
