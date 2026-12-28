<?php

namespace App\Contracts\Services;

use App\Core\Enum\BlockedIdentityReason;
use App\Exceptions\CustomErrorException;

interface BlockedIdentityServiceInterface
{
    /**
     * Guarda el HMAC del correo, una fila por liga y motivo.
     *
     * @param  list<array{league_id: int, reason: BlockedIdentityReason}>  $blocks
     */
    public function block(string $email, array $blocks): void;

    /**
     * 422 con un mensaje neutro (no revela el motivo) si el correo pertenece a una cuenta eliminada con veto o sanción.
     *
     * @throws CustomErrorException
     */
    public function assertAllowed(string $email): void;
}
