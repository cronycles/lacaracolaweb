<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\Setting;
use Illuminate\Support\Facades\DB;

class PaymentPolicySettings
{
    /**
     * @return array{
     *     enabled: bool,
     *     approved_payment_period_hours: int,
     *     direct_hold_minutes: int,
     *     processing_alert_minutes: int,
     *     free_cancellation_days: int
     * }
     */
    public function current(): array
    {
        $defaults = (array) config('apartment.payment_policy', []);
        $enabledDefault = (bool) ($defaults['enabled'] ?? false);

        return [
            'enabled' => filter_var(
                Setting::get('stripe_enabled', $enabledDefault ? '1' : '0'),
                FILTER_VALIDATE_BOOLEAN,
            ),
            'approved_payment_period_hours' => (int) Setting::get(
                'stripe_approved_payment_period_hours',
                (string) ($defaults['approved_payment_period_hours'] ?? 48),
            ),
            'direct_hold_minutes' => (int) Setting::get(
                'stripe_direct_hold_minutes',
                (string) ($defaults['direct_hold_minutes'] ?? 30),
            ),
            'processing_alert_minutes' => (int) Setting::get(
                'stripe_processing_alert_minutes',
                (string) ($defaults['processing_alert_minutes'] ?? 60),
            ),
            'free_cancellation_days' => (int) Setting::get(
                'stripe_free_cancellation_days',
                (string) ($defaults['free_cancellation_days'] ?? 14),
            ),
        ];
    }

    /**
     * @return array{
     *     approved_payment_period_hours: int,
     *     direct_hold_minutes: int,
     *     processing_alert_minutes: int,
     *     free_cancellation_days: int
     * }
     */
    public function snapshot(): array
    {
        $settings = $this->current();
        unset($settings['enabled']);

        return $settings;
    }

    public function update(
        bool $enabled,
        int $approvedPaymentPeriodHours,
        int $directHoldMinutes,
        int $processingAlertMinutes,
        int $freeCancellationDays,
    ): void {
        DB::transaction(function () use (
            $enabled,
            $approvedPaymentPeriodHours,
            $directHoldMinutes,
            $processingAlertMinutes,
            $freeCancellationDays,
        ): void {
            Setting::set('stripe_enabled', $enabled ? '1' : '0');
            Setting::set('stripe_approved_payment_period_hours', (string) $approvedPaymentPeriodHours);
            Setting::set('stripe_direct_hold_minutes', (string) $directHoldMinutes);
            Setting::set('stripe_processing_alert_minutes', (string) $processingAlertMinutes);
            Setting::set('stripe_free_cancellation_days', (string) $freeCancellationDays);
        });
    }
}
