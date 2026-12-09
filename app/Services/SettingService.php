<?php

namespace App\Services;

use App\Contracts\Repositories\SettingRepositoryInterface;
use App\Contracts\Services\SettingServiceInterface;

class SettingService implements SettingServiceInterface
{
    private const DEFAULT_GRACE_DAYS = 14;

    public function __construct(protected SettingRepositoryInterface $settingRepository) {}

    public function billingGraceDays(): int
    {
        $value = $this->settingRepository->values(['billing_grace_days'])['billing_grace_days'] ?? null;

        return is_int($value) ? $value : self::DEFAULT_GRACE_DAYS;
    }

    public function billingContact(): ?string
    {
        $value = $this->settingRepository->values(['billing_contact'])['billing_contact'] ?? null;

        return is_string($value) ? $value : null;
    }
}
