<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AvailabilityBlock;
use App\Models\Booking;
use App\Models\PaymentOffer;
use App\Models\Person;
use App\Models\PricingRule;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\GoogleCalendarPushService;
use App\Services\Payments\PaymentOfferService;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Google\Client as GoogleClient;
use Google\Service\Calendar as GoogleCalendarService;
use Google\Service\Calendar\Event as GoogleEvent;
use Google\Service\Calendar\Events as GoogleEvents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Sabre\VObject\Reader;
use Tests\TestCase;

class PaymentCalendarIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2030-07-01 09:00:00');
        config([
            'app.url' => 'https://lacaracolaandora.com',
            'apartment.booking.hide_price_from' => null,
            'apartment.booking.parking_fee_per_day' => 15,
            'apartment.calendar.export_token' => 'calendar-secret',
            'apartment.google_calendar_push.calendar_id' => 'test-calendar',
            'apartment.google_calendar_push.credentials_path' => null,
        ]);
        Setting::set('stripe_enabled', '1');
        Setting::set('pricing_cleaning_fee', '100');
        Setting::set('pricing_linen_fee_per_person', '20');

        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $this->admin = User::factory()->create([
            'role_id' => Role::query()->where('name', 'host_owner')->value('id'),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_pending_payment_hold_blocks_the_public_calendar_and_appears_in_admin_and_ical(): void
    {
        $offer = $this->createOffer();
        $blockId = $offer->availability_block_id;

        $this->get(route('it.home'))
            ->assertViewHas('unavailableDates', fn (array $dates): bool => in_array('2030-07-10', $dates, true)
                && in_array('2030-07-12', $dates, true)
                && ! in_array('2030-07-13', $dates, true));

        $this->actingAs($this->admin)
            ->get(route('admin.calendar', ['month' => '2030-07']))
            ->assertOk()
            ->assertViewHas('paymentHoldDays', fn (array $days): bool => isset($days['2030-07-10'])
                && isset($days['2030-07-12'])
                && ! isset($days['2030-07-13']))
            ->assertSee('cal-day--payment-pending', false)
            ->assertSee('Pagamento in attesa');

        $response = $this->get('/api/calendar/export.ics?t=calendar-secret')->assertOk();
        $calendar = Reader::read($response->getContent());
        $holdEvent = collect($calendar->select('VEVENT'))
            ->first(fn ($event): bool => str_contains((string) $event->UID, "payment-hold-{$blockId}@"));

        $this->assertNotNull($holdEvent);
        $this->assertSame('20300710', (string) $holdEvent->DTSTART);
        $this->assertSame('20300713', (string) $holdEvent->DTEND);
    }

    public function test_expired_hold_is_released_from_calendars_without_changing_other_bookings(): void
    {
        $offer = $this->createOffer();
        $blockId = $offer->availability_block_id;
        $booking = $this->createUnrelatedBooking();
        $paymentHoldUid = "payment-hold-{$blockId}@lacaracolaandora.com";
        $bookingUid = "booking-{$booking->id}@lacaracolaandora.com";

        Carbon::setTestNow($offer->hold_expires_at->copy()->addSecond());
        $this->assertTrue(app(PaymentOfferService::class)->releaseExpiredDirectHold($offer->id, true));
        $this->assertDatabaseMissing('availability_blocks', ['id' => $blockId]);

        $this->get(route('it.home'))
            ->assertViewHas('unavailableDates', fn (array $dates): bool => ! in_array('2030-07-10', $dates, true)
                && in_array('2030-07-15', $dates, true));

        $this->actingAs($this->admin)
            ->get(route('admin.calendar', ['month' => '2030-07']))
            ->assertOk()
            ->assertViewHas('paymentHoldDays', fn (array $days): bool => $days === [])
            ->assertViewHas('blocks', fn ($blocks): bool => $blocks->where('reason', 'pending_payment')->isEmpty())
            ->assertDontSee('event-item__bar--payment-pending', false)
            ->assertSee('Other Guest');

        $calendarResponse = $this->get('/api/calendar/export.ics?t=calendar-secret')->assertOk();
        $calendar = Reader::read($calendarResponse->getContent());
        $uids = collect($calendar->select('VEVENT'))->map(fn ($event): string => (string) $event->UID);

        $this->assertNotContains($paymentHoldUid, $uids);
        $this->assertContains($bookingUid, $uids);
        $this->assertSame('2030-07-15', $booking->fresh()->checkin->toDateString());
    }

    public function test_google_push_removes_released_hold_and_keeps_unrelated_booking(): void
    {
        $offer = $this->createOffer();
        $blockId = $offer->availability_block_id;
        $booking = $this->createUnrelatedBooking();
        $domain = parse_url((string) config('app.url'), PHP_URL_HOST);
        $paymentHoldUid = "payment-hold-{$blockId}@{$domain}";
        $bookingUid = "booking-{$booking->id}@{$domain}";

        $emptyPage = new GoogleEvents;
        $emptyPage->setItems([]);
        $existingPage = new GoogleEvents;
        $existingPage->setItems([
            $this->googleEvent('google-booking-event', $bookingUid),
            $this->googleEvent('google-payment-hold-event', $paymentHoldUid),
        ]);

        $api = new class([$emptyPage, $existingPage])
        {
            /** @var list<GoogleEvents> */
            private array $pages;

            /** @var list<string> */
            public array $importedUids = [];

            /** @var list<string> */
            public array $deletedIds = [];

            /** @param list<GoogleEvents> $pages */
            public function __construct(array $pages)
            {
                $this->pages = $pages;
            }

            public function listEvents(string $calendarId, array $parameters): GoogleEvents
            {
                return array_shift($this->pages);
            }

            public function import(string $calendarId, GoogleEvent $event): GoogleEvent
            {
                $this->importedUids[] = $event->getICalUID();

                return $event;
            }

            public function delete(string $calendarId, string $eventId): void
            {
                $this->deletedIds[] = $eventId;
            }
        };

        $googleCalendar = new GoogleCalendarService(new GoogleClient);
        $googleCalendar->events = $api;
        $pushService = new class($googleCalendar) extends GoogleCalendarPushService
        {
            public function __construct(private readonly GoogleCalendarService $calendar) {}

            protected function buildClient(): GoogleCalendarService
            {
                return $this->calendar;
            }
        };

        $firstSync = $pushService->sync();
        Carbon::setTestNow($offer->hold_expires_at->copy()->addSecond());
        $this->assertTrue(app(PaymentOfferService::class)->releaseExpiredDirectHold($offer->id, true));
        $secondSync = $pushService->sync();

        $this->assertSame(2, $firstSync['created']);
        $this->assertSame(1, $secondSync['updated']);
        $this->assertSame(1, $secondSync['deleted']);
        $this->assertSame(['google-payment-hold-event'], $api->deletedIds);
        $this->assertContains($bookingUid, $api->importedUids);
        $this->assertDatabaseHas('bookings', ['id' => $booking->id]);
    }

    public function test_pending_payment_hold_cannot_be_changed_or_deleted_as_a_manual_block(): void
    {
        $offer = $this->createOffer();
        $block = AvailabilityBlock::findOrFail($offer->availability_block_id);

        $this->actingAs($this->admin)
            ->get(route('admin.bookings.show-block', $block))
            ->assertOk()
            ->assertSee('Pagamento in attesa')
            ->assertDontSee('Modifica')
            ->assertDontSee('Elimina');

        $this->get(route('admin.bookings.edit-block', $block))->assertForbidden();
        $this->put(route('admin.bookings.update-block', $block), [
            'start_date' => '2030-07-10',
            'end_date' => '2030-07-13',
            'reason' => 'maintenance',
        ])->assertForbidden();
        $this->delete(route('admin.bookings.destroy-block', $block))->assertForbidden();
        $this->delete(route('admin.calendar.block.destroy', $block))->assertForbidden();

        $this->assertDatabaseHas('availability_blocks', ['id' => $block->id, 'reason' => 'pending_payment']);
    }

    private function createOffer(): PaymentOffer
    {
        PricingRule::create([
            'start_month' => 7,
            'start_day' => 10,
            'end_month' => 7,
            'end_day' => 12,
            'price_per_night' => 10000,
        ]);

        return app(PaymentOfferService::class)->createDirectOffer([
            'checkin' => '2030-07-10',
            'checkout' => '2030-07-13',
            'adults' => 2,
            'children' => 0,
            'babies' => 0,
            'pets' => 0,
            'first_name' => 'Mario',
            'last_name' => 'Rossi',
            'email' => 'mario@example.test',
            'phone' => '333 1234567',
            'phone_prefix' => '+39',
            'accepted_terms' => '1',
            'parking_requested' => '0',
            'newsletter' => '0',
        ], '203.0.113.12', 'Calendar integration test')['offer'];
    }

    private function createUnrelatedBooking(): Booking
    {
        $person = Person::create([
            'first_name' => 'Other',
            'last_name' => 'Guest',
            'email' => 'other@example.test',
        ]);

        return Booking::create([
            'person_id' => $person->id,
            'checkin' => '2030-07-15',
            'checkout' => '2030-07-17',
            'adults' => 2,
            'source' => 'direct',
        ]);
    }

    private function googleEvent(string $id, string $uid): GoogleEvent
    {
        $event = new GoogleEvent;
        $event->setId($id);
        $event->setICalUID($uid);

        return $event;
    }
}
