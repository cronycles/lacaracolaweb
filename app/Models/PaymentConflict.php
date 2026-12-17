<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentConflict extends Model
{
    public const STATE_OPEN = 'open';

    public const STATE_RESOLVED = 'resolved';

    protected $table = 'payment_conflicts';

    protected $fillable = [
        'payment_offer_id',
        'payment_attempt_id',
        'booking_id',
        'external_calendar_provider_id',
        'external_calendar_event_id',
        'resolved_by',
        'conflict_key',
        'state',
        'external_event_uid',
        'external_start_date',
        'external_end_date',
        'resolution_note',
        'detected_at',
        'resolved_at',
    ];

    protected $casts = [
        'external_start_date' => 'date',
        'external_end_date' => 'date',
        'detected_at' => 'datetime',
        'resolved_at' => 'datetime',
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

    public function provider(): BelongsTo
    {
        return $this->belongsTo(ExternalCalendarProvider::class, 'external_calendar_provider_id');
    }

    public function externalEvent(): BelongsTo
    {
        return $this->belongsTo(ExternalCalendarEvent::class, 'external_calendar_event_id');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
