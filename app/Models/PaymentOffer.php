<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentOffer extends Model
{
    public const FLOW_APPROVED_REQUEST = 'approved_request';

    public const FLOW_DIRECT = 'direct';

    public const STATE_OPEN = 'open';

    public const STATE_PROCESSING = 'processing';

    public const STATE_PAID = 'paid';

    public const STATE_CANCELLED = 'cancelled';

    public const STATE_EXPIRED = 'expired';

    public const STATE_CONFLICT = 'conflict';

    protected $fillable = [
        'booking_id',
        'booking_request_id',
        'availability_block_id',
        'flow',
        'state',
        'public_token_hash',
        'idempotency_key',
        'checkin',
        'checkout',
        'amount_cents',
        'currency',
        'locale',
        'guest_snapshot',
        'price_snapshot',
        'policy_snapshot',
        'terms_snapshot',
        'consented_at',
        'consent_ip_address',
        'consent_user_agent',
        'indicative_deadline_at',
        'hold_expires_at',
        'sent_at',
        'revoked_at',
        'completed_at',
        'cancellation_confirmed_by',
        'cancellation_confirmed_at',
        'cancellation_snapshot',
    ];

    protected $casts = [
        'checkin' => 'date',
        'checkout' => 'date',
        'amount_cents' => 'integer',
        'guest_snapshot' => 'array',
        'price_snapshot' => 'array',
        'policy_snapshot' => 'array',
        'terms_snapshot' => 'array',
        'consented_at' => 'datetime',
        'indicative_deadline_at' => 'datetime',
        'hold_expires_at' => 'datetime',
        'sent_at' => 'datetime',
        'revoked_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancellation_confirmed_at' => 'datetime',
        'cancellation_snapshot' => 'array',
    ];

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class)->withTrashed();
    }

    public function cancellationConfirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancellation_confirmed_by');
    }

    public function bookingRequest(): BelongsTo
    {
        return $this->belongsTo(BookingRequest::class);
    }

    public function availabilityBlock(): BelongsTo
    {
        return $this->belongsTo(AvailabilityBlock::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(PaymentAttempt::class);
    }
}
