<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Person;
use App\Services\BookingCreationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Regression test for `BookingCreationService` after extracting the guest
 * matching logic into `findOrCreatePerson()`/`matchExistingPerson()` (see
 * openspec change `booking-request-confirmation`). Behavior must stay
 * identical to before the extraction for the Interhome PDF import flow.
 */
class BookingCreationServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_from_parsed_matches_existing_person_by_email(): void
    {
        config(['finance.tax_declaration_defaults' => [
            'income' => false,
            'cleaning' => false,
            'linen' => false,
            'parking' => true,
        ]]);
        $existing = Person::create([
            'first_name' => 'Anna',
            'last_name' => 'Verdi',
            'email' => 'anna@example.com',
        ]);

        $booking = app(BookingCreationService::class)->createFromParsed([
            'first_name' => 'Anna',
            'last_name' => 'Verdi',
            'email' => 'anna@example.com',
            'phone' => null,
            'checkin' => now()->addDays(5)->format('Y-m-d'),
            'checkout' => now()->addDays(10)->format('Y-m-d'),
            'adults' => 2,
            'children' => 0,
            'babies' => 0,
            'pets' => 0,
            'source' => 'interhome',
            'external_ref' => 'REF123',
            'notes' => null,
        ]);

        $this->assertSame($existing->id, $booking->person_id);
        $this->assertSame(1, Person::count());
        $this->assertNotNull($booking->availabilityBlock);
        $this->assertFalse($booking->fresh()->income_includes_cleaning);
        $this->assertFalse($booking->fresh()->income_includes_linen);
        $this->assertFalse($booking->fresh()->income_includes_parking);
        $this->assertFalse($booking->income_tax);
        $this->assertFalse($booking->cleaning_tax);
        $this->assertFalse($booking->linen_tax);
        $this->assertTrue($booking->parking_tax);
    }

    public function test_create_from_parsed_creates_new_person_when_no_match(): void
    {
        $booking = app(BookingCreationService::class)->createFromParsed([
            'first_name' => 'Luca',
            'last_name' => 'Bianchi',
            'email' => null,
            'phone' => null,
            'checkin' => now()->addDays(5)->format('Y-m-d'),
            'checkout' => now()->addDays(10)->format('Y-m-d'),
            'adults' => 1,
            'children' => 0,
            'babies' => 0,
            'pets' => 0,
            'source' => 'interhome',
            'external_ref' => null,
            'notes' => null,
        ]);

        $this->assertSame('Luca', $booking->person->first_name);
        $this->assertSame('Bianchi', $booking->person->last_name);
    }

    public function test_import_rejects_an_overlapping_booking_without_creating_a_guest(): void
    {
        app(BookingCreationService::class)->createFromParsed([
            'first_name' => 'Luca',
            'last_name' => 'Bianchi',
            'email' => null,
            'phone' => null,
            'checkin' => '2030-09-10',
            'checkout' => '2030-09-14',
            'adults' => 2,
            'children' => 0,
            'babies' => 0,
            'pets' => 0,
            'source' => 'interhome',
            'external_ref' => 'REF123',
            'notes' => null,
        ]);

        try {
            app(BookingCreationService::class)->createFromParsed([
                'first_name' => 'Marco',
                'last_name' => 'Rossi',
                'email' => null,
                'phone' => null,
                'checkin' => '2030-09-13',
                'checkout' => '2030-09-16',
                'adults' => 2,
                'children' => 0,
                'babies' => 0,
                'pets' => 0,
                'source' => 'interhome',
                'external_ref' => 'REF456',
                'notes' => null,
            ]);

            $this->fail('An overlapping booking should have been rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame(__('app.booking_dates_unavailable'), $exception->getMessage());
        }

        $this->assertSame(1, Person::count());
        $this->assertDatabaseCount('bookings', 1);
    }

    public function test_preview_match_does_not_create_or_persist_anything(): void
    {
        $service = app(BookingCreationService::class);

        $match = $service->previewMatch([
            'first_name' => 'Nobody',
            'last_name' => 'Here',
            'email' => null,
            'phone' => null,
        ]);

        $this->assertNull($match);
        $this->assertSame(0, Person::count());
    }

    /**
     * Regression test: `email`/`phone` have plain unique DB constraints that
     * aren't scoped to non-deleted rows, so a soft-deleted `Person` still
     * occupies the email and previously caused a duplicate-entry SQL error
     * when `matchExistingPerson()` (which excluded trashed rows) failed to
     * find it and tried to create a new one instead.
     */
    public function test_find_or_create_person_restores_a_soft_deleted_match_instead_of_duplicating(): void
    {
        $existing = Person::create([
            'first_name' => 'Daniele',
            'last_name' => 'Crosetti',
            'email' => 'cronycles@gmail.com',
        ]);
        $existing->delete();

        $this->assertTrue($existing->fresh()->trashed());

        $person = app(BookingCreationService::class)->findOrCreatePerson([
            'first_name' => 'Daniele',
            'last_name' => 'Crosetti',
            'email' => 'cronycles@gmail.com',
            'phone' => '+39 629919011',
        ]);

        $this->assertSame($existing->id, $person->id);
        $this->assertFalse($person->fresh()->trashed());
        $this->assertSame(1, Person::count());
    }
}
