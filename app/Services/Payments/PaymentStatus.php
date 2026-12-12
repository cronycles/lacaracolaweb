<?php

declare(strict_types=1);

namespace App\Services\Payments;

enum PaymentStatus: string
{
    case OPEN = 'open';
    case PROCESSING = 'processing';
    case SUCCEEDED = 'succeeded';
    case FAILED = 'failed';
    case CANCELLED = 'cancelled';
    case EXPIRED = 'expired';
    case UNKNOWN = 'unknown';
}
