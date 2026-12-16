<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class Booking extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'person_id',
        'booking_request_id',
        'checkin',
        'checkout',
        'adults',
        'children',
        'babies',
        'pets',
        'source',
        'external_ref',
        'notes',
        'canceled_at',
        'confirmation_sent_at',
        'payment_received_sent_at',
        'checkin_token',
        'checkin_token_expires_at',
        'checkin_completed_at',
        'checkin_reminder_enabled',
        'checkin_reminder_sent_at',
        'review_token',
        'review_token_expires_at',
        'review_request_sent_at',
        'telegram_notified_at',
        'locale',
        'income_amount',
        'income_paid',
        'income_paid_at',
        'income_includes_cleaning',
        'income_includes_linen',
        'income_includes_parking',
        'cleaning_amount',
        'cleaning_paid',
        'linen_amount',
        'linen_paid',
        'parking_amount',
        'parking_paid',
        'parking_paid_at',
        'services_paid_at',
        'income_tax',
        'cleaning_tax',
        'linen_tax',
        'parking_tax',
    ];

    protected $casts = [
        'checkin' => 'date',
        'checkout' => 'date',
        'adults' => 'integer',
        'children' => 'integer',
        'babies' => 'integer',
        'pets' => 'integer',
        'canceled_at' => 'datetime',
        'confirmation_sent_at' => 'datetime',
        'payment_received_sent_at' => 'datetime',
        'checkin_token_expires_at' => 'datetime',
        'checkin_completed_at' => 'datetime',
        'checkin_reminder_enabled' => 'boolean',
        'checkin_reminder_sent_at' => 'datetime',
        'review_token_expires_at' => 'datetime',
        'review_request_sent_at' => 'datetime',
        'telegram_notified_at' => 'datetime',
        'income_amount' => 'decimal:2',
        'income_paid' => 'boolean',
        'income_paid_at' => 'date',
        'income_includes_cleaning' => 'boolean',
        'income_includes_linen' => 'boolean',
        'income_includes_parking' => 'boolean',
        'cleaning_amount' => 'decimal:2',
        'cleaning_paid' => 'boolean',
        'linen_amount' => 'decimal:2',
        'linen_paid' => 'boolean',
        'parking_amount' => 'decimal:2',
        'parking_paid' => 'boolean',
        'parking_paid_at' => 'date',
        'services_paid_at' => 'date',
        'income_tax' => 'boolean',
        'cleaning_tax' => 'boolean',
        'linen_tax' => 'boolean',
        'parking_tax' => 'boolean',
    ];

    /**
     * Applies the "Dichiarazione dei redditi" tax-flag defaults (config
     * `finance.tax_declaration_defaults`) to any booking created without
     * them explicitly set. Centralized here (instead of in each controller/
     * service that creates a Booking) so every creation path — the admin
     * "new booking" form, accepting a booking request, and the Interhome
     * PDF import — stays in sync and never silently gets `false` from the
     * column's DB default.
     */
    protected static function booted(): void
    {
        static::saving(function (Booking $booking): void {
            if ($booking->income_includes_parking) {
                $booking->parking_paid = (bool) $booking->income_paid;
                $booking->parking_paid_at = $booking->income_paid_at;
            }
        });

        static::creating(function (Booking $booking) {
            $defaults = config('finance.tax_declaration_defaults', [
                'income' => true,
                'cleaning' => true,
                'linen' => true,
                'parking' => false,
            ]);

            $booking->income_tax ??= $defaults['income'];
            $booking->cleaning_tax ??= $defaults['cleaning'];
            $booking->linen_tax ??= $defaults['linen'];
            $booking->parking_tax ??= $defaults['parking'];
        });

        static::created(function (Booking $booking): void {
            if ($booking->checkout && ! $booking->review_token) {
                $booking->generateReviewToken();
            }
        });
    }

    public function person(): BelongsTo
    {
        // withTrashed(): a Person can be soft-deleted while still referenced
        // by historical bookings (person_id FK). Without this, $booking->person
        // resolves to null for those bookings and breaks every view that reads
        // $booking->person->full_name (index/show/calendar/dashboard/reporting).
        return $this->belongsTo(Person::class)->withTrashed();
    }

    public function bookingRequest(): BelongsTo
    {
        return $this->belongsTo(BookingRequest::class);
    }

    public function availabilityBlock(): HasOne
    {
        return $this->hasOne(AvailabilityBlock::class);
    }

    public function paymentOffers(): HasMany
    {
        return $this->hasMany(PaymentOffer::class);
    }

    public function freeCancellationDays(): int
    {
        $requestPolicy = $this->bookingRequest?->policy_snapshot;
        if (is_array($requestPolicy) && is_numeric($requestPolicy['free_cancellation_days'] ?? null)) {
            return (int) $requestPolicy['free_cancellation_days'];
        }

        $offer = $this->paymentOffers()->where('state', PaymentOffer::STATE_PAID)->latest('id')->first()
            ?? $this->paymentOffers()->latest('id')->first();
        $offerPolicy = $offer?->policy_snapshot;
        if (is_array($offerPolicy) && is_numeric($offerPolicy['free_cancellation_days'] ?? null)) {
            return (int) $offerPolicy['free_cancellation_days'];
        }

        return (int) config('apartment.payment.free_cancellation_days', 14);
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(FinancialAttachment::class, 'attachable');
    }

    public function review(): HasOne
    {
        return $this->hasOne(Review::class);
    }

    public function guestReports(): HasMany
    {
        return $this->hasMany(GuestReport::class);
    }

    /**
     * Additional guests linked to this booking (excludes the primary person).
     * The primary guest is always $this->person.
     */
    public function additionalGuests(): BelongsToMany
    {
        return $this->belongsToMany(Person::class, 'booking_person')
            ->withTimestamps();
    }

    /**
     * All guests for Alloggiati purposes: primary person + additional guests.
     *
     * @return Collection<int, Person>
     */
    public function allGuests(): Collection
    {
        return collect([$this->person])
            ->merge($this->additionalGuests)
            ->unique('id');
    }

    /** Guests occupying bed spaces */
    public function getTotalGuestsAttribute(): int
    {
        return $this->adults + $this->children;
    }

    /** Number of nights */
    public function getNightsAttribute(): int
    {
        return (int) $this->checkin->diffInDays($this->checkout);
    }

    /** Total expenses for this booking (cleaning + linen), null if both unknown */
    public function getTotalExpensesAttribute(): ?float
    {
        if ($this->cleaning_amount === null && $this->linen_amount === null) {
            return null;
        }

        return (float) ($this->cleaning_amount ?? 0) + (float) ($this->linen_amount ?? 0);
    }

    /** The booking amount is also the house price shown to guests. */
    public function getHousePriceAttribute(): ?float
    {
        return $this->income_amount === null ? null : (float) $this->income_amount;
    }

    public function getIndicativeNetAttribute(): ?float
    {
        if ($this->income_amount === null) {
            return null;
        }

        return (float) $this->income_amount
            + ($this->income_includes_parking ? 0 : (float) ($this->parking_amount ?? 0))
            - (float) ($this->cleaning_amount ?? 0)
            - (float) ($this->linen_amount ?? 0);
    }

    /** Total booking amount plus separately charged parking. */
    public function getTotalPriceAttribute(): ?float
    {
        if ($this->income_amount === null) {
            return null;
        }

        return (float) ($this->income_amount ?? 0)
            + ($this->income_includes_parking ? 0 : (float) ($this->parking_amount ?? 0));
    }

    /** Paid income from this booking (only if marked as paid, includes parking) */
    public function getPaidIncomeAttribute(): float
    {
        $total = $this->income_paid && $this->income_paid_at && $this->income_amount !== null
            ? (float) $this->income_amount
            : 0;
        if (! $this->income_includes_parking && $this->parking_paid && $this->parking_paid_at && $this->parking_amount !== null) {
            $total += (float) $this->parking_amount;
        }

        return $total;
    }

    /** Paid expenses for this booking (only paid items) */
    public function getPaidExpensesAttribute(): float
    {
        $total = 0;
        if ($this->cleaning_paid && $this->services_paid_at && $this->cleaning_amount !== null) {
            $total += (float) $this->cleaning_amount;
        }
        if ($this->linen_paid && $this->services_paid_at && $this->linen_amount !== null) {
            $total += (float) $this->linen_amount;
        }

        return $total;
    }

    public function isCanceled(): bool
    {
        return $this->canceled_at !== null;
    }

    public function hasActiveReviewWindow(): bool
    {
        return ! $this->isCanceled()
            && filled($this->review_token)
            && $this->review_token_expires_at?->isFuture();
    }

    /**
     * Generate (or regenerate) a high-entropy check-in token for this booking,
     * expiring at the end of the checkout day. Persists the change immediately.
     */
    public function generateCheckinToken(): string
    {
        do {
            $token = Str::random(48);
        } while (self::where('checkin_token', $token)->exists());

        $this->forceFill([
            'checkin_token' => $token,
            'checkin_token_expires_at' => $this->checkout->copy()->endOfDay(),
        ])->save();

        return $token;
    }

    public function generateReviewToken(): string
    {
        do {
            $token = Str::random(48);
        } while (self::where('review_token', $token)->exists());

        $this->forceFill([
            'review_token' => $token,
            'review_token_expires_at' => $this->checkout->copy()->addDays((int) config('apartment.review.token_expiry_days', 20))->endOfDay(),
        ])->save();

        return $token;
    }
}
