<?php

namespace App\Data\Billing;

use App\Core\Enum\BillingAccessState;
use Carbon\CarbonImmutable;

final readonly class BillingAccessData
{
    public function __construct(
        public BillingAccessState $state,
        public ?CarbonImmutable $blockedFrom,
        public int $graceDays,
    ) {}

    public function isSuspended(): bool
    {
        return $this->state === BillingAccessState::SUSPENDED;
    }

    /**
     * @return array{state: string, blocked_from: string|null, grace_days: int}
     */
    public function toArray(): array
    {
        return ['state' => $this->state->value, 'blocked_from' => $this->blockedFrom?->toDateString(), 'grace_days' => $this->graceDays];
    }
}
