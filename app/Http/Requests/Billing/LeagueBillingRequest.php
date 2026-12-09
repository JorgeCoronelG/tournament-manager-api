<?php

namespace App\Http\Requests\Billing;

use App\Core\Enum\BillingSort;
use App\Core\Enum\Message;
use App\Models\League;
use Illuminate\Validation\Rule;

/**
 * Los mismos parámetros que la facturación general, con la liga fijada por la ruta.
 */
class LeagueBillingRequest extends MonthlyBillingRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['league_id']);
        // Dentro de una liga no se ordena por liga.
        $rules['sort'] = ['nullable', Rule::enum(BillingSort::class)->except(BillingSort::LEAGUE)];

        return $rules;
    }

    public function leagueId(): int
    {
        /** @var League $league */
        $league = $this->route('league');

        return $league->id;
    }

    /** No distingue un torneo ajeno de uno inexistente: no revela nada de otras ligas. */
    protected function otherLeagueMessage(): string
    {
        return Message::BILLING_FILTER_TOURNAMENT_NOT_BILLABLE;
    }
}
