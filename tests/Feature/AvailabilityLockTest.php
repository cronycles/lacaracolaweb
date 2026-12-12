<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Person;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AvailabilityLockTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            PermissionSeeder::class,
            RoleSeeder::class,
        ]);

        $role = Role::where('name', 'super_admin')->firstOrFail();
        $this->admin = User::factory()->create(['role_id' => $role->id]);
    }

    public function test_admin_cannot_create_or_move_a_booking_into_an_occupied_interval(): void
    {
        $existing = $this->createBooking('2030-01-10', '2030-01-13');
        $other = $this->createBooking('2030-01-20', '2030-01-23');

        $this->actingAs($this->admin)
            ->post(route('admin.bookings.store'), $this->bookingPayload($existing->person_id, '2030-01-11', '2030-01-14'))
            ->assertSessionHasErrors('checkin');

        $this->put(route('admin.bookings.update', $other), $this->bookingPayload($other->person_id, '2030-01-12', '2030-01-15'))
            ->assertSessionHasErrors('checkin');

        $this->assertSame(2, Booking::count());
        $this->assertSame('2030-01-20', $other->fresh()->checkin->toDateString());
    }

    public function test_restoring_a_canceled_booking_rechecks_availability(): void
    {
        $this->createBooking('2030-02-10', '2030-02-13');
        $canceled = $this->createBooking('2030-02-12', '2030-02-15', ['canceled_at' => now()]);

        $this->actingAs($this->admin)
            ->patch(route('admin.bookings.restore', $canceled))
            ->assertSessionHas('error');

        $this->assertNotNull($canceled->fresh()->canceled_at);
    }

    public function test_admin_cannot_add_a_manual_block_over_an_existing_booking(): void
    {
        $this->createBooking('2030-03-10', '2030-03-13');

        $this->actingAs($this->admin)
            ->post(route('admin.calendar.block'), [
                'start_date' => '2030-03-12',
                'end_date' => '2030-03-14',
                'reason' => 'owner',
            ])
            ->assertSessionHasErrors('start_date');

        $this->assertDatabaseCount('availability_blocks', 0);
    }

    /** @param array<string, mixed> $overrides */
    private function createBooking(string $checkin, string $checkout, array $overrides = []): Booking
    {
        $person = Person::create([
            'first_name' => 'Test',
            'last_name' => 'Guest',
        ]);

        return Booking::create(array_merge([
            'person_id' => $person->id,
            'checkin' => $checkin,
            'checkout' => $checkout,
            'adults' => 2,
            'source' => 'direct',
        ], $overrides));
    }

    /** @return array<string, string|int> */
    private function bookingPayload(int $personId, string $checkin, string $checkout): array
    {
        return [
            'person_id' => $personId,
            'checkin' => $checkin,
            'checkout' => $checkout,
            'adults' => 2,
            'source' => 'direct',
            'checkin_reminder_enabled' => 1,
        ];
    }
}
