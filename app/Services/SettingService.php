<?php

namespace App\Services;

use App\Contracts\Repositories\SettingRepositoryInterface;
use App\Contracts\Services\SettingServiceInterface;
use App\Core\Enum\BillingNotificationType;

class SettingService implements SettingServiceInterface
{
    private const DEFAULT_GRACE_DAYS = 14;

    private const DEFAULT_REMINDER_DAYS = 3;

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

    public function billingReminderDays(): int
    {
        $value = $this->settingRepository->values(['billing_reminder_days'])['billing_reminder_days'] ?? null;

        return is_int($value) ? $value : self::DEFAULT_REMINDER_DAYS;
    }

    public function billingNotificationTypes(): array
    {
        $value = $this->settingRepository->values(['billing_notification_types'])['billing_notification_types'] ?? null;

        return is_array($value)
            ? array_values(array_filter(BillingNotificationType::cases(), fn (BillingNotificationType $type) => in_array($type->value, $value, true)))
            : BillingNotificationType::cases();
    }
}
