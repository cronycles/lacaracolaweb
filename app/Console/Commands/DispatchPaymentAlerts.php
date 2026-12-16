<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Payments\PaymentAlertService;
use Illuminate\Console\Command;

class DispatchPaymentAlerts extends Command
{
    protected $signature = 'payments:alerts';

    protected $description = 'Queue and deliver actionable payment alerts';

    public function handle(PaymentAlertService $alerts): int
    {
        $alerts->run();

        return self::SUCCESS;
    }
}
