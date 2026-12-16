<?php

declare(strict_types=1);

namespace App\Services\Payments;

enum ApprovedBookingCancellationOutcome
{
    case CANCELLED;
    case CANCELLED_WITH_PAYMENT_RISK;
    case CONFIRMATION_REQUIRED;
    case BLOCKED;
    case PAYMENT_SUCCEEDED;
}
