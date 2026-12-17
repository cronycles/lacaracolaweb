<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExternalCalendarEvent extends Model
{
    use HasFactory;

    protected $fillable = [
        'external_calendar_provider_id',
        'external_uid',
        'start_date',
        'end_date',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
    ];

    public function provider(): BelongsTo
    {
        return $this->belongsTo(ExternalCalendarProvider::class, 'external_calendar_provider_id');
    }

    public function isSiteExportEcho(): bool
    {
        $domain = parse_url((string) config('app.url'), PHP_URL_HOST)
            ?: (string) config('apartment.schema.identifier');
        $pattern = '/^(?:booking|request|payment-hold|block)-\d+@'.preg_quote($domain, '/').'$/D';

        return preg_match($pattern, $this->external_uid) === 1;
    }
}
