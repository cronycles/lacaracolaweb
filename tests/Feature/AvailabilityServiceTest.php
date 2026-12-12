<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AvailabilityBlock;
use App\Models\Booking;
use App\Models\BookingRequest;
use App\Models\Person;
use App\Services\AvailabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AvailabilityServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_booking_and_pending_request_intervals_allow_checkout_day_reuse(): void
    {
        $person = Person::create(['first_name' => 'Test', 'last_name' => 'Guest']);
        Booking::create([
            'person_id' => $person->id,
            'checkin' => '2030-09-10',
            'checkout' => '2030-09-14',
            'adults' => 2,
            'source' => 'direct',
        ]);

        $request = BookingRequest::create([
            'first_name' => 'Pending',
            'last_name' => 'Guest',
            'email' => 'pending@example.test',
            'checkin' => '2030-09-14',
            'checkout' => '2030-09-17',
            'adults' => 2,
            'terms_accepted_at' => now(),
        ]);
        AvailabilityBlock::create([
            'start_date' => $request->checkin,
            'end_date' => $request->checkout,
            'reason' => 'pending',
            'booking_request_id' => $request->id,
        ]);

        $availability = app(AvailabilityService::class);

        $this->assertFalse($availability->isAvailable('2030-09-13', '2030-09-14'));
        $this->assertFalse($availability->isAvailable('2030-09-14', '2030-09-15'));
        $this->assertTrue($availability->isAvailable('2030-09-17', '2030-09-19'));
        $this->assertTrue($availability->isAvailable(
            '2030-09-14',
            '2030-09-17',
            ignoreBookingRequestId: $request->id,
        ));
    }

    public function test_manual_single_day_blocks_and_half_open_end_dates_are_consistent(): void
    {
        AvailabilityBlock::create([
            'start_date' => '2030-10-10',
            'end_date' => '2030-10-10',
            'reason' => 'owner',
        ]);
        AvailabilityBlock::create([
            'start_date' => '2030-10-12',
            'end_date' => '2030-10-15',
            'reason' => 'maintenance',
        ]);

        $availability = app(AvailabilityService::class);

        $this->assertFalse($availability->isAvailable('2030-10-10', '2030-10-11'));
        $this->assertTrue($availability->isAvailable('2030-10-11', '2030-10-12'));
        $this->assertFalse($availability->isAvailable('2030-10-14', '2030-10-15'));
        $this->assertTrue($availability->isAvailable('2030-10-15', '2030-10-17'));
        $this->assertTrue($availability->isAvailableForManualBlock('2030-10-20', '2030-10-20'));
    }

    public function test_pending_payment_holds_block_dates_but_can_be_excluded_by_their_owner(): void
    {
        $block = AvailabilityBlock::create([
            'start_date' => '2030-11-10',
            'end_date' => '2030-11-13',
            'reason' => 'pending_payment',
        ]);
        $availability = app(AvailabilityService::class);

        $this->assertFalse($availability->isAvailable('2030-11-10', '2030-11-13'));
        $this->assertTrue($availability->isAvailable(
            '2030-11-10',
            '2030-11-13',
            ignoreBlockId: $block->id,
        ));
    }
}
