<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Ajuste global (clave y valor). Todavía no hay pantalla ni endpoint para editarlos.
 *
 * @property string $key
 * @property mixed $value JSON: conserva el tipo (número, texto, null...).
 */
class Setting extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = ['key', 'value'];

    /**
     * @var array<string, string>
     */
    protected $casts = ['value' => 'json'];
}
