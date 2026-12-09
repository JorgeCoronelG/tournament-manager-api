<?php

namespace App\Contracts\Services;

use App\Core\Enum\PaymentMethod;
use App\Exceptions\CustomErrorException;
use App\Models\BillingPeriod;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

interface BillingPaymentServiceInterface
{
    /**
     * Marca los periodos como pagados por su importe completo: todos o ninguno.
     *
     * @param  list<int>  $periodIds
     * @return Collection<int, BillingPeriod>
     *
     * @throws CustomErrorException Si alguno no existe o no está pendiente.
     */
    public function markAsPaid(array $periodIds, CarbonImmutable $paidOn, PaymentMethod $method, ?string $note, User $actor): Collection;

    /**
     * Deshace el pago de un periodo, que vuelve a quedar pendiente.
     *
     * @throws CustomErrorException Si no está pagado.
     */
    public function undo(BillingPeriod $period): BillingPeriod;
}
