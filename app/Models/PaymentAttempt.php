<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentAttempt extends Model
{
    public const STATE_CREATED = 'created';

    public const STATE_OPEN = 'open';

    public const STATE_PROCESSING = 'processing';

    public const STATE_UNCERTAIN = 'uncertain';

    public const STATE_PAID = 'paid';

    public const STATE_FAILED = 'failed';

    public const STATE_CANCELLED = 'cancelled';

    public const STATE_EXPIRED = 'expired';

    protected $fillable = [
        'payment_offer_id',
        'provider',
        'state',
        'provider_account_id',
        'provider_checkout_session_id',
        'provider_payment_id',
        'provider_idempotency_key',
        'livemode',
        'amount_cents',
        'currency',
        'checkout_expires_at',
        'processing_at',
        'paid_at',
        'failed_at',
        'last_reconciled_at',
        'fee_cents',
        'net_cents',
        'failure_code',
        'failure_message',
        'provider_snapshot',
    ];

    protected $casts = [
        'livemode' => 'boolean',
        'amount_cents' => 'integer',
        'fee_cents' => 'integer',
        'net_cents' => 'integer',
        'checkout_expires_at' => 'datetime',
        'processing_at' => 'datetime',
        'paid_at' => 'datetime',
        'failed_at' => 'datetime',
        'last_reconciled_at' => 'datetime',
        'provider_snapshot' => 'array',
    ];

    public function offer(): BelongsTo
    {
        return $this->belongsTo(PaymentOffer::class, 'payment_offer_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(PaymentEventInbox::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class);
    }

    public function disputes(): HasMany
    {
        return $this->hasMany(PaymentDispute::class);
    }
}
