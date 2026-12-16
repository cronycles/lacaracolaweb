<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\BookingConfirmedMail;
use App\Mail\BookingHostKeeperMail;
use App\Mail\BookingPaymentReceivedMail;
use App\Mail\CheckinReminderMail;
use App\Models\Booking;
use App\Models\Person;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class BookingConfirmationEmailTest extends TestCase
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

        $superAdminRole = Role::where('name', 'super_admin')->first();
        $this->admin = User::factory()->create(['role_id' => $superAdminRole->id]);

        $hostOwnerRole = Role::where('name', 'host_owner')->first();
        User::factory()->create([
            'name' => 'Marco Crosetti',
            'role_id' => $hostOwnerRole->id,
            'payment_beneficiary' => 'Marco Crosetti',
            'payment_iban' => 'IT81A0301503200000005220710',
            'payment_bic' => 'FEBIITM2',
            'tax_code' => 'CRSMRC60D24D969K',
            'address_street' => 'Via Lavagnino 1/1',
            'address_zip' => '16152',
            'address_city' => 'Genova',
            'payment_enabled' => true,
        ]);
    }

    private function createBooking(array $overrides = []): Booking
    {
        $personEmail = $overrides['person_email'] ?? 'anna.verdi@example.com';
        unset($overrides['person_email']);
        $person = Person::create([
            'first_name' => 'Anna',
            'last_name' => 'Verdi',
            'email' => $personEmail,
        ]);

        return Booking::create(array_merge([
            'person_id' => $person->id,
            'checkin' => now()->addDays(20)->format('Y-m-d'),
            'checkout' => now()->addDays(25)->format('Y-m-d'),
            'adults' => 2,
        ], $overrides));
    }

    public function test_sending_confirmation_email_sets_timestamp_and_bccs_owner_and_host_keeper(): void
    {
        Mail::fake();

        $hostKeeperRole = Role::where('name', 'host_keeper')->first();
        User::factory()->create([
            'role_id' => $hostKeeperRole->id,
            'email' => 'keeper@example.com',
        ]);

        $booking = $this->createBooking();

        $this->actingAs($this->admin)
            ->post(route('admin.bookings.send-confirmation', $booking))
            ->assertRedirect();

        $booking->refresh();
        $this->assertNotNull($booking->confirmation_sent_at);

        Mail::assertSent(BookingConfirmedMail::class, function (BookingConfirmedMail $mail) use ($booking) {
            return $mail->hasTo('anna.verdi@example.com')
                && $mail->hasBcc(config('apartment.email'))
                && $mail->booking->is($booking);
        });

        Mail::assertSent(BookingHostKeeperMail::class, function (BookingHostKeeperMail $mail) use ($booking) {
            return $mail->hasTo('keeper@example.com')
                && $mail->hasBcc(config('apartment.email'))
                && $mail->booking->is($booking);
        });
    }

    public function test_admin_can_manually_send_checkin_reminder_email_and_sets_timestamp(): void
    {
        Mail::fake();

        $booking = $this->createBooking();

        $this->actingAs($this->admin)
            ->post(route('admin.bookings.send-checkin-reminder', $booking))
            ->assertRedirect();

        $this->assertNotNull($booking->fresh()->checkin_reminder_sent_at);

        Mail::assertSent(CheckinReminderMail::class, function (CheckinReminderMail $mail) use ($booking) {
            return $mail->hasTo('anna.verdi@example.com')
                && $mail->hasBcc(config('apartment.email'))
                && $mail->booking->is($booking);
        });
    }

    public function test_admin_can_send_payment_received_email_and_marks_payment_received(): void
    {
        Mail::fake();

        $hostKeeperRole = Role::where('name', 'host_keeper')->first();
        User::factory()->create([
            'name' => 'Host Keeper',
            'role_id' => $hostKeeperRole->id,
            'email' => 'keeper@example.com',
            'phone' => '+39 333 1234567',
        ]);

        $booking = $this->createBooking([
            'children' => 1,
            'income_amount' => 500,
            'cleaning_amount' => 50,
            'linen_amount' => 20,
            'parking_amount' => 30,
            'income_paid' => false,
            'income_paid_at' => now()->subDays(3),
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.bookings.send-payment-received', $booking))
            ->assertRedirect();

        $booking->refresh();
        $booking->refresh();
        $this->assertTrue($booking->income_paid);
        $this->assertSame(now()->toDateString(), $booking->income_paid_at->toDateString());
        $this->assertNotNull($booking->payment_received_sent_at);

        $originalPaidAt = $booking->income_paid_at;
        $this->actingAs($this->admin)
            ->post(route('admin.bookings.send-payment-received', $booking))
            ->assertRedirect();

        $this->assertSame($originalPaidAt->toDateString(), $booking->fresh()->income_paid_at->toDateString());

        Mail::assertSent(BookingPaymentReceivedMail::class, function (BookingPaymentReceivedMail $mail) use ($booking) {
            return $mail->hasTo('anna.verdi@example.com')
                && $mail->hasBcc(config('apartment.email'))
                && $mail->booking->is($booking);
        });
    }

    public function test_payment_received_email_contains_checkin_address_maps_and_total(): void
    {
        $hostKeeperRole = Role::where('name', 'host_keeper')->first();
        User::factory()->create([
            'name' => 'Host Keeper',
            'role_id' => $hostKeeperRole->id,
            'email' => 'keeper@example.com',
            'phone' => '+39 333 1234567',
        ]);

        $booking = $this->createBooking([
            'children' => 1,
            'income_amount' => 500,
            'cleaning_amount' => 50,
            'linen_amount' => 20,
            'parking_amount' => 30,
        ]);

        $html = (new BookingPaymentReceivedMail($booking))->render();

        $this->assertStringContainsString(__('app.booking_payment_received_mail_title'), $html);
        $this->assertStringContainsString('500,00', $html);
        $this->assertStringNotContainsString('570,00', $html);
        $this->assertStringContainsString('30,00', $html);
        $this->assertStringContainsString(__('app.booking_confirmed_mail_checkin_button'), $html);
        $this->assertStringContainsString('keeper@example.com', $html);
        $this->assertStringContainsString('+39 333 1234567', $html);
        $this->assertStringContainsString('Via Aurelia 64', $html);
        $this->assertStringContainsString('google.com/maps', $html);
        $this->assertStringContainsString('maps.apple.com', $html);
        $this->assertStringContainsString('openstreetmap.org', $html);
    }

    public function test_legacy_payment_emails_are_localized_and_distinguish_pending_from_paid(): void
    {
        $formattedAmounts = [
            'it' => '1.234,50',
            'en' => '1,234.50',
            'fr' => '1 234,50',
            'de' => '1.234,50',
        ];
        $formattedParkingAmounts = [
            'it' => '30,00',
            'en' => '30.00',
            'fr' => '30,00',
            'de' => '30,00',
        ];
        $bankTransferCopy = [
            'it' => 'bonifico bancario',
            'en' => 'bank transfer',
            'fr' => 'virement bancaire',
            'de' => 'Banküberweisung',
        ];

        foreach ($formattedAmounts as $locale => $formattedAmount) {
            $booking = $this->createBooking([
                'locale' => $locale,
                'person_email' => 'anna-'.$locale.'@example.com',
                'income_amount' => '1234.50',
                'parking_amount' => '30.00',
                'income_includes_parking' => false,
                'parking_paid' => false,
            ]);

            $pendingMail = new BookingConfirmedMail($booking);
            $pendingHtml = $pendingMail->render();
            $this->assertSame($locale, $pendingMail->locale);
            $this->assertStringContainsString(__('app.booking_confirmed_mail_title', [], $locale), $pendingHtml);
            $this->assertStringContainsString($bankTransferCopy[$locale], $pendingHtml);
            $this->assertStringContainsString($formattedAmount, $pendingHtml);
            $this->assertStringContainsString($formattedParkingAmounts[$locale], $pendingHtml);
            $this->assertStringContainsString($pendingMail->checkinUrl, $pendingHtml);
            $this->assertStringContainsString('IT81A0301503200000005220710', $pendingHtml);
            $this->assertStringContainsString(__('app.booking_confirmed_mail_reference', [], $locale), $pendingHtml);
            $deadline = $pendingMail->paymentDeadline->copy()->locale($locale)->translatedFormat('d F Y \\a\\l\\l\\e H:i');
            $this->assertStringContainsString(__('app.booking_confirmed_mail_deadline', [
                'deadline' => $deadline,
            ], $locale), $pendingHtml);
            $this->assertStringContainsString(__('app.booking_confirmed_mail_parking', [], $locale), $pendingHtml);

            $paidMail = new BookingPaymentReceivedMail($booking);
            $paidHtml = $paidMail->render();
            $this->assertSame($locale, $paidMail->locale);
            $this->assertStringContainsString(__('app.booking_payment_received_mail_title', [], $locale), $paidHtml);
            $this->assertStringContainsString(__('app.booking_payment_received_mail_google_maps', [], $locale), $paidHtml);
            $this->assertStringContainsString(__('app.booking_payment_received_mail_apple_maps', [], $locale), $paidHtml);
            $this->assertStringContainsString(__('app.booking_payment_received_mail_openstreetmap', [], $locale), $paidHtml);
            $this->assertStringNotContainsString($bankTransferCopy[$locale], $paidHtml);
            $this->assertStringContainsString($formattedAmount, $paidHtml);
        }
    }

    public function test_manual_checkin_reminder_fails_gracefully_without_guest_email(): void
    {
        Mail::fake();

        $person = Person::create(['first_name' => 'No', 'last_name' => 'Email']);
        $booking = Booking::create([
            'person_id' => $person->id,
            'checkin' => now()->addDays(20)->format('Y-m-d'),
            'checkout' => now()->addDays(25)->format('Y-m-d'),
            'adults' => 1,
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.bookings.send-checkin-reminder', $booking))
            ->assertRedirect();

        Mail::assertNothingSent();
    }

    public function test_cancellation_deadline_is_omitted_when_checkin_is_too_soon(): void
    {
        Mail::fake();

        $booking = $this->createBooking([
            'checkin' => now()->addDays(5)->format('Y-m-d'),
            'checkout' => now()->addDays(8)->format('Y-m-d'),
        ]);

        $mail = new BookingConfirmedMail($booking);

        $this->assertFalse($mail->cancellationStillFree);
    }

    public function test_cancellation_deadline_is_present_when_checkin_is_far_enough(): void
    {
        $booking = $this->createBooking([
            'checkin' => now()->addDays(30)->format('Y-m-d'),
            'checkout' => now()->addDays(35)->format('Y-m-d'),
        ]);

        $mail = new BookingConfirmedMail($booking);

        $this->assertTrue($mail->cancellationStillFree);
    }

    public function test_confirmed_mail_includes_checkin_link_and_generates_token_if_missing(): void
    {
        $booking = $this->createBooking();
        $this->assertNull($booking->checkin_token);

        $mail = new BookingConfirmedMail($booking);

        $booking->refresh();
        $this->assertNotNull($booking->checkin_token);
        $this->assertStringContainsString('/check-in/', $mail->checkinUrl);
        $this->assertStringContainsString($booking->checkin_token, $mail->checkinUrl);
    }

    public function test_rendered_mail_includes_guest_counts_and_total_price_when_present(): void
    {
        $booking = $this->createBooking([
            'adults' => 2,
            'children' => 1,
            'babies' => 1,
            'pets' => 2,
            'income_amount' => 500,
            'cleaning_amount' => 50,
            'linen_amount' => 20,
            'parking_amount' => 30,
        ]);

        $html = (new BookingConfirmedMail($booking))->render();

        $this->assertStringContainsString('500,00', $html);
        $this->assertStringNotContainsString('570,00', $html);
        $this->assertStringContainsString('30,00', $html);
        // Adults count (2), children (1), babies (1) and pets (2) all appear as table cell values.
        $this->assertMatchesRegularExpression('/<td>\s*2\s*<\/td>/', $html);
        $this->assertMatchesRegularExpression('/<td>\s*1\s*<\/td>/', $html);
    }

    public function test_host_keeper_mail_contains_operational_costs_without_guest_price(): void
    {
        $booking = $this->createBooking([
            'cleaning_amount' => 50,
            'linen_amount' => 20,
            'parking_amount' => 30,
            'income_amount' => 500,
        ]);
        $booking->person->update([
            'phone' => '3331234567',
            'phone_prefix' => '+39',
        ]);

        $html = (new BookingHostKeeperMail($booking))->render();

        $this->assertStringContainsString('3331234567', $html);
        $this->assertStringContainsString('anna.verdi@example.com', $html);
        $this->assertStringContainsString('Costo totale servizio', $html);
        $this->assertStringContainsString('70,00', $html);
        $this->assertStringContainsString('50,00', $html);
        $this->assertStringContainsString('20,00', $html);
        $this->assertStringContainsString('30,00', $html);
        $this->assertStringNotContainsString('500,00', $html);
    }

    public function test_confirmation_and_host_keeper_mails_use_enabled_host_owner_details(): void
    {
        $booking = $this->createBooking();

        $confirmationHtml = (new BookingConfirmedMail($booking))->render();
        $hostKeeperHtml = (new BookingHostKeeperMail($booking))->render();

        $this->assertStringContainsString('Marco Crosetti', $confirmationHtml);
        $this->assertStringContainsString('IT81A0301503200000005220710', $confirmationHtml);
        $this->assertStringContainsString('FEBIITM2', $confirmationHtml);
        $this->assertStringContainsString('CRSMRC60D24D969K', $hostKeeperHtml);
        $this->assertStringContainsString('Nome e Cognome:</strong> Marco Crosetti', $hostKeeperHtml);
        $this->assertStringContainsString('Via Lavagnino 1/1, 16152 Genova', $hostKeeperHtml);
        $this->assertSame(2, substr_count($hostKeeperHtml, 'class="payment-section"'));
    }

    public function test_booking_email_preview_links_render_the_expected_mails(): void
    {
        $booking = $this->createBooking();

        foreach (['confirmation', 'host-keeper', 'payment-received', 'checkin-reminder'] as $emailType) {
            $this->actingAs($this->admin)
                ->get(route('admin.bookings.email-preview', [$booking, $emailType]))
                ->assertOk()
                ->assertHeader('content-type', 'text/html; charset=UTF-8');
        }
    }

    public function test_rendered_mail_omits_children_babies_pets_rows_and_total_when_zero_or_unknown(): void
    {
        $booking = $this->createBooking([
            'adults' => 2,
            'children' => 0,
            'babies' => 0,
            'pets' => 0,
        ]);

        $html = (new BookingConfirmedMail($booking))->render();

        $this->assertStringNotContainsString(__('app.booking_children'), $html);
        $this->assertStringNotContainsString(__('app.booking_babies'), $html);
        $this->assertStringNotContainsString(__('app.booking_pets'), $html);
        $this->assertStringNotContainsString(__('app.booking_confirmed_mail_summary_total'), $html);
    }
}
