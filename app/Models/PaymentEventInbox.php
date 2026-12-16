<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentEventInbox extends Model
{
    protected $table = 'payment_event_inbox';

    protected $fillable = [
        'payment_attempt_id',
        'provider',
        'provider_event_id',
        'event_type',
        'provider_account_id',
        'livemode',
        'state',
        'normalized_payload',
        'provider_created_at',
        'received_at',
        'processed_at',
        'processing_attempts',
        'last_error',
    ];

    protected $casts = [
        'livemode' => 'boolean',
        'normalized_payload' => 'array',
        'received_at' => 'datetime',
        'processed_at' => 'datetime',
    ];

    protected function providerCreatedAt(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value): ?CarbonImmutable => $value === null ? null : CarbonImmutable::parse($value, 'UTC'),
            set: fn (?DateTimeInterface $value): ?string => $value === null
                ? null
                : CarbonImmutable::instance($value)->utc()->format('Y-m-d H:i:s'),
        );
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(PaymentAttempt::class, 'payment_attempt_id');
    }
}
