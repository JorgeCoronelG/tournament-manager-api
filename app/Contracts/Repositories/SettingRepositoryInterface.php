<?php

namespace App\Contracts\Repositories;

interface SettingRepositoryInterface
{
    /**
     * Valores guardados de esas claves; las que no tienen fila no aparecen.
     *
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public function values(array $keys): array;
}
