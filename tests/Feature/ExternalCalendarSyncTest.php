<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AvailabilityBlock;
use App\Models\Booking;
use App\Models\ExternalCalendarEvent;
use App\Models\ExternalCalendarProvider;
use App\Models\PaymentAttempt;
use App\Models\PaymentConflict;
use App\Models\PaymentOffer;
use App\Models\Person;
use App\Services\ExternalCalendarSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class ExternalCalendarSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_successful_sync_replaces_provider_events_idempotently(): void
    {
        Http::fake(['https://airbnb.example/calendar.ics' => Http::response($this->fixture('booking-com.ics'))]);
        $provider = ExternalCalendarProvider::factory()->create(['key' => 'airbnb', 'url' => 'https://airbnb.example/calendar.ics']);
        ExternalCalendarEvent::factory()->create(['external_calendar_provider_id' => $provider->id, 'external_uid' => 'obsolete']);

        $syncService = app(ExternalCalendarSyncService::class);
        $firstResult = $syncService->syncProvider($provider);
        $secondResult = $syncService->syncProvider($provider->fresh());

        $this->assertSame('success', $firstResult['status']);
        $this->assertSame('success', $secondResult['status']);
        $this->assertDatabaseCount('external_calendar_events', 2);
        $event = ExternalCalendarEvent::query()
            ->where('external_calendar_provider_id', $provider->id)
            ->where('external_uid', 'booking-com-all-day-1')
            ->firstOrFail();
        $this->assertSame('2026-09-10', $event->start_date->toDateString());
        $this->assertSame('2026-09-14', $event->end_date->toDateString());
        $this->assertDatabaseHas('external_calendar_providers', ['id' => $provider->id, 'sync_status' => 'success', 'imported_event_count' => 2]);
    }

    public function test_valid_empty_calendar_clears_existing_events(): void
    {
        Http::fake(['https://booking.example/calendar.ics' => Http::response("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nEND:VCALENDAR\r\n")]);
        $provider = ExternalCalendarProvider::factory()->create(['key' => 'booking', 'url' => 'https://booking.example/calendar.ics']);
        ExternalCalendarEvent::factory()->create(['external_calendar_provider_id' => $provider->id]);

        $result = app(ExternalCalendarSyncService::class)->syncProvider($provider);

        $this->assertSame('success', $result['status']);
        $this->assertDatabaseCount('external_calendar_events', 0);
        $this->assertDatabaseHas('external_calendar_providers', ['id' => $provider->id, 'imported_event_count' => 0]);
    }

    public function test_failed_sync_preserves_events_and_does_not_stop_other_providers(): void
    {
        Http::fake([
            'https://airbnb.example/calendar.ics' => Http::response('Unavailable', 503),
            'https://google.example/calendar.ics' => Http::response($this->fixture('google-calendar.ics')),
        ]);
        $failedProvider = ExternalCalendarProvider::factory()->create(['key' => 'airbnb', 'url' => 'https://airbnb.example/calendar.ics']);
        $successfulProvider = ExternalCalendarProvider::factory()->create(['key' => 'google_calendar', 'url' => 'https://google.example/calendar.ics']);
        ExternalCalendarEvent::factory()->create(['external_calendar_provider_id' => $failedProvider->id, 'external_uid' => 'trusted-event']);

        $results = app(ExternalCalendarSyncService::class)->syncEnabledProviders();

        $this->assertSame(['airbnb', 'google_calendar'], array_column($results, 'provider'));
        $this->assertSame(['error', 'success'], array_column($results, 'status'));
        $this->assertDatabaseHas('external_calendar_events', ['external_calendar_provider_id' => $failedProvider->id, 'external_uid' => 'trusted-event']);
        $this->assertDatabaseCount('external_calendar_events', 3);
        $this->assertDatabaseHas('external_calendar_providers', ['id' => $failedProvider->id, 'sync_status' => 'error']);
        $this->assertDatabaseHas('external_calendar_providers', ['id' => $successfulProvider->id, 'sync_status' => 'success', 'imported_event_count' => 2]);
    }

    public function test_malformed_events_preserve_previously_synchronized_data(): void
    {
        Http::fake(['https://hometogo.example/calendar.ics' => Http::response(<<<'ICAL'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:valid-event
DTSTART;VALUE=DATE:20260910
DTEND;VALUE=DATE:20260912
END:VEVENT
BEGIN:VEVENT
DTSTART;VALUE=DATE:20260913
DTEND;VALUE=DATE:20260915
END:VEVENT
END:VCALENDAR
ICAL)]);
        $provider = ExternalCalendarProvider::factory()->create(['key' => 'hometogo', 'url' => 'https://hometogo.example/calendar.ics']);
        ExternalCalendarEvent::factory()->create(['external_calendar_provider_id' => $provider->id, 'external_uid' => 'trusted-event']);

        $result = app(ExternalCalendarSyncService::class)->syncProvider($provider);

        $this->assertSame('error', $result['status']);
        $this->assertDatabaseCount('external_calendar_events', 1);
        $this->assertDatabaseHas('external_calendar_events', ['external_calendar_provider_id' => $provider->id, 'external_uid' => 'trusted-event']);
    }

    public function test_sync_records_pending_and_paid_stripe_overlaps_once_across_reimports(): void
    {
        Http::fake(['https://airbnb.example/calendar.ics' => Http::response(<<<'ICAL'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:ota-pending-overlap
DTSTART;VALUE=DATE:20300711
DTEND;VALUE=DATE:20300713
END:VEVENT
BEGIN:VEVENT
UID:ota-paid-overlap
DTSTART;VALUE=DATE:20300721
DTEND;VALUE=DATE:20300723
END:VEVENT
BEGIN:VEVENT
UID:ota-conflict-overlap
DTSTART;VALUE=DATE:20300731
DTEND;VALUE=DATE:20300802
END:VEVENT
END:VCALENDAR
ICAL)]);
        $provider = ExternalCalendarProvider::factory()->create([
            'key' => 'airbnb',
            'url' => 'https://airbnb.example/calendar.ics',
        ]);
        $pendingOffer = $this->createOffer('2030-07-10', '2030-07-13', PaymentOffer::STATE_OPEN);
        $paidOffer = $this->createOffer('2030-07-20', '2030-07-23', PaymentOffer::STATE_PAID, paid: true);
        $conflictedOffer = $this->createOffer('2030-07-30', '2030-08-02', PaymentOffer::STATE_CONFLICT);

        $syncService = app(ExternalCalendarSyncService::class);
        $this->assertSame('success', $syncService->syncProvider($provider)['status']);
        $this->assertSame('success', $syncService->syncProvider($provider->fresh())['status']);

        $this->assertDatabaseCount('payment_conflicts', 3);
        $this->assertDatabaseHas('payment_conflicts', [
            'payment_offer_id' => $pendingOffer->id,
            'external_event_uid' => 'ota-pending-overlap',
            'state' => PaymentConflict::STATE_OPEN,
        ]);
        $this->assertDatabaseHas('payment_conflicts', [
            'payment_offer_id' => $paidOffer->id,
            'booking_id' => $paidOffer->booking_id,
            'external_event_uid' => 'ota-paid-overlap',
            'state' => PaymentConflict::STATE_OPEN,
        ]);
        $this->assertDatabaseHas('payment_conflicts', [
            'payment_offer_id' => $conflictedOffer->id,
            'external_event_uid' => 'ota-conflict-overlap',
            'state' => PaymentConflict::STATE_OPEN,
        ]);
        $this->assertSame(PaymentOffer::STATE_OPEN, $pendingOffer->fresh()->state);
        $this->assertSame(PaymentOffer::STATE_PAID, $paidOffer->fresh()->state);
        $this->assertTrue($paidOffer->booking->fresh()->income_paid);
    }

    public function test_sync_does_not_record_the_sites_own_export_as_a_conflict(): void
    {
        $domain = parse_url((string) config('app.url'), PHP_URL_HOST)
            ?: (string) config('apartment.schema.identifier');
        Http::fake(['https://airbnb.example/calendar.ics' => Http::response(<<<ICAL
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:payment-hold-123@{$domain}
DTSTART;VALUE=DATE:20300711
DTEND;VALUE=DATE:20300713
END:VEVENT
END:VCALENDAR
ICAL)]);
        $provider = ExternalCalendarProvider::factory()->create([
            'key' => 'airbnb',
            'url' => 'https://airbnb.example/calendar.ics',
        ]);
        $this->createOffer('2030-07-10', '2030-07-13', PaymentOffer::STATE_OPEN);

        $result = app(ExternalCalendarSyncService::class)->syncProvider($provider);

        $this->assertSame('success', $result['status']);
        $this->assertDatabaseCount('payment_conflicts', 0);
    }

    public function test_command_synchronizes_one_selected_provider(): void
    {
        Http::fake([
            'https://airbnb.example/calendar.ics' => Http::response($this->fixture('booking-com.ics')),
            'https://booking.example/calendar.ics' => Http::response($this->fixture('booking-com.ics')),
        ]);
        ExternalCalendarProvider::factory()->create(['key' => 'airbnb', 'url' => 'https://airbnb.example/calendar.ics']);
        $otherProvider = ExternalCalendarProvider::factory()->create(['key' => 'booking', 'url' => 'https://booking.example/calendar.ics']);

        $this->artisan('calendar:sync-external', ['--provider' => 'airbnb'])
            ->expectsOutputToContain('airbnb: success (2 events)')
            ->assertExitCode(0);

        Http::assertSentCount(1);
        $this->assertDatabaseCount('external_calendar_events', 2);
        $this->assertDatabaseHas('external_calendar_providers', ['id' => $otherProvider->id, 'sync_status' => 'success', 'imported_event_count' => 0]);
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(base_path("tests/Fixtures/Calendars/{$name}"));
    }

    private function createOffer(string $checkin, string $checkout, string $state, bool $paid = false): PaymentOffer
    {
        $person = Person::create([
            'first_name' => 'Calendar',
            'last_name' => 'Guest',
        ]);
        $booking = $paid
            ? Booking::create([
                'person_id' => $person->id,
                'checkin' => $checkin,
                'checkout' => $checkout,
                'adults' => 2,
                'source' => 'direct',
                'income_amount' => '300.00',
                'income_paid' => true,
                'income_paid_at' => '2030-07-10',
            ])
            : null;
        $availabilityBlock = $paid ? null : AvailabilityBlock::create([
            'start_date' => $checkin,
            'end_date' => $checkout,
            'reason' => 'pending_payment',
        ]);
        $offer = PaymentOffer::create([
            'booking_id' => $booking?->id,
            'availability_block_id' => $availabilityBlock?->id,
            'flow' => PaymentOffer::FLOW_DIRECT,
            'state' => $state,
            'public_token_hash' => hash('sha256', Str::random(64)),
            'idempotency_key' => (string) Str::uuid(),
            'checkin' => $checkin,
            'checkout' => $checkout,
            'amount_cents' => 30000,
            'currency' => 'EUR',
            'locale' => 'it',
            'policy_snapshot' => [],
            'completed_at' => $paid ? now() : null,
        ]);

        if ($paid) {
            PaymentAttempt::create([
                'payment_offer_id' => $offer->id,
                'provider' => 'stripe',
                'state' => PaymentAttempt::STATE_PAID,
                'provider_idempotency_key' => (string) Str::uuid(),
                'livemode' => false,
                'amount_cents' => 30000,
                'currency' => 'EUR',
                'paid_at' => now(),
            ]);
        }

        return $offer;
    }
}
