<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentDispute extends Model
{
    protected $fillable = [
        'payment_attempt_id',
        'provider',
        'provider_dispute_id',
        'state',
        'amount_cents',
        'currency',
        'reason',
        'opened_at',
        'closed_at',
        'provider_snapshot',
    ];

    protected $casts = [
        'amount_cents' => 'integer',
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
        'provider_snapshot' => 'array',
    ];

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(PaymentAttempt::class, 'payment_attempt_id');
    }
}
