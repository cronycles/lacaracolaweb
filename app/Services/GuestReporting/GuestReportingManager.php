<?php

declare(strict_types=1);

namespace App\Services\GuestReporting;

use App\Contracts\GuestReportingDriverInterface;
use InvalidArgumentException;
use RuntimeException;

/**
 * Resolves and delegates to the configured guest-reporting driver.
 *
 * To add a new driver:
 * 1. Implement GuestReportingDriverInterface in a new class under App\Services\GuestReporting.
 * 2. Add a config block for it in config/guest-reporting.php under 'drivers'.
 * 3. Register it in the match() expression below.
 * 4. Set GUEST_REPORTING_DRIVER=your_key in .env.
 *
 * See openspec/changes/guest-reporting/design.md § "How to Add a New Driver".
 */
class GuestReportingManager implements GuestReportingDriverInterface
{
    private GuestReportingDriverInterface $driver;

    public function __construct()
    {
        $driverKey = config('guest-reporting.default');
        $driverConfig = config("guest-reporting.drivers.{$driverKey}", []);

        $this->driver = $this->resolve((string) $driverKey, (array) $driverConfig);
    }

    public function checkConnection(): bool
    {
        $this->assertEnabled();

        return $this->driver->checkConnection();
    }

    public function testDraft(array $guests): SubmissionResult
    {
        $this->assertEnabled();

        return $this->driver->testDraft($guests);
    }

    public function sendGuests(array $guests): SubmissionResult
    {
        $this->assertEnabled();

        return $this->driver->sendGuests($guests);
    }

    private function assertEnabled(): void
    {
        if (config('staging.enabled') && ! config('staging.integrations.guest_reporting')) {
            throw new RuntimeException('Guest reporting is disabled in staging.');
        }
    }

    private function resolve(string $driverKey, array $config): GuestReportingDriverInterface
    {
        return match ($driverKey) {
            'polizia_stato' => new PoliziaStatoAlloggiatiDriver($config),
            default => throw new InvalidArgumentException("Unknown guest-reporting driver: [{$driverKey}]"),
        };
    }
}
