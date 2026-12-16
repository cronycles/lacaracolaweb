<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentRefund extends Model
{
    protected $fillable = [
        'payment_attempt_id',
        'provider',
        'provider_refund_id',
        'state',
        'amount_cents',
        'currency',
        'reason',
        'refunded_at',
        'provider_snapshot',
    ];

    protected $casts = [
        'amount_cents' => 'integer',
        'refunded_at' => 'datetime',
        'provider_snapshot' => 'array',
    ];

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(PaymentAttempt::class, 'payment_attempt_id');
    }
}
