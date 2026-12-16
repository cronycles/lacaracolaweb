<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentNotificationOutbox extends Model
{
    protected $table = 'payment_notification_outbox';

    protected $fillable = [
        'payment_offer_id',
        'payment_attempt_id',
        'booking_id',
        'notification_type',
        'channel',
        'recipient',
        'idempotency_key',
        'state',
        'payload',
        'delivery_attempts',
        'available_at',
        'processing_at',
        'sent_at',
        'last_error',
    ];

    protected $casts = [
        'payload' => 'array',
        'delivery_attempts' => 'integer',
        'available_at' => 'datetime',
        'processing_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    public function offer(): BelongsTo
    {
        return $this->belongsTo(PaymentOffer::class, 'payment_offer_id');
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(PaymentAttempt::class, 'payment_attempt_id');
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class)->withTrashed();
    }
}
