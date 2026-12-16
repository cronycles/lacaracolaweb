<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\ApprovedBookingPaymentLinkMail;
use App\Mail\BookingConfirmedMail;
use App\Mail\BookingHostKeeperMail;
use App\Mail\BookingPaymentReceivedMail;
use App\Mail\CheckinCompletedMail;
use App\Mail\CheckinReminderMail;
use App\Mail\ReviewRequestMail;
use App\Models\AvailabilityBlock;
use App\Models\Booking;
use App\Models\PaymentAttempt;
use App\Models\PaymentOffer;
use App\Models\Person;
use App\Models\User;
use App\Services\AvailabilityLockService;
use App\Services\AvailabilityService;
use App\Services\Payments\ApprovedBookingCancellationOutcome;
use App\Services\Payments\PaymentOfferService;
use App\Services\Payments\PaymentPolicySettings;
use App\Services\TelegramBookingMessageBuilder;
use App\Services\TelegramService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

class BookingController extends Controller
{
    public function index(Request $request): View
    {
        // Load bookings (guest reservations)
        $bookings = Booking::with('person')
            ->orderByDesc('checkin')
            ->get()
            ->each(function ($booking) {
                $booking->_type = 'booking';
            });

        // Load personal blocks (owner/maintenance blocks not linked to bookings)
        $personalBlocks = AvailabilityBlock::whereNull('booking_id')
            ->orderByDesc('start_date')
            ->get()
            ->each(function ($block) {
                $block->_type = 'block';
            });

        // Merge and sort all items by date (checkin/start_date)
        // Use concat() instead of merge() to avoid key collisions: Eloquent collections
        // are keyed by primary key, so merge() would overwrite a Booking with an
        // AvailabilityBlock that share the same numeric ID.
        $allItems = $bookings
            ->concat($personalBlocks)
            ->sortByDesc(function ($item) {
                return $item->_type === 'booking' ? $item->checkin : $item->start_date;
            })
            ->values();

        $perPage = 20;
        $page = (int) $request->input('page', 1);
        $items = new LengthAwarePaginator(
            $allItems->forPage($page, $perPage),
            $allItems->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        return view('admin.bookings.index', compact('items'));
    }

    public function create(): View
    {
        $people = Person::orderBy('last_name')->orderBy('first_name')->get();

        return view('admin.bookings.form', ['booking' => new Booking, 'people' => $people]);
    }

    public function store(
        Request $request,
        AvailabilityService $availabilityService,
        AvailabilityLockService $availabilityLockService,
    ): RedirectResponse {
        $data = $this->validated($request);
        $person = Person::findOrFail($data['person_id']);

        $booking = $availabilityLockService->synchronize(function () use ($data, $person, $availabilityService): ?Booking {
            if (! $availabilityService->isAvailable($data['checkin'], $data['checkout'])) {
                return null;
            }

            $person->autoSubscribeToNewsletter();

            // Tax flag defaults are applied by Booking::booted(), shared by every creation path.
            $booking = Booking::create($data);

            AvailabilityBlock::create([
                'start_date' => $data['checkin'],
                'end_date' => $data['checkout'],
                'reason' => 'booked',
                'booking_id' => $booking->id,
            ]);

            return $booking;
        });

        if ($booking === null) {
            return back()->withInput()->withErrors(['checkin' => __('app.booking_dates_unavailable')]);
        }

        return redirect()->route('admin.bookings.show', $booking)->with('success', 'Prenotazione aggiunta.');
    }

    public function show(Booking $prenotazioni): View
    {
        $prenotazioni->load('person', 'additionalGuests', 'bookingRequest', 'guestReports', 'review', 'paymentOffers');
        if (auth()->user()->hasPermission('view_accounting')) {
            $prenotazioni->load('paymentOffers.attempts.refunds', 'paymentOffers.attempts.disputes');
        }

        if (! $prenotazioni->review_token) {
            $prenotazioni->generateReviewToken();
        }
        if (! $prenotazioni->checkin_token) {
            $prenotazioni->generateCheckinToken();
        }

        $hostKeeperEmails = User::query()
            ->whereHas('role', fn ($query) => $query->where('name', 'host_keeper'))
            ->whereNotNull('email')
            ->orderBy('name')
            ->pluck('email')
            ->all();

        $telegramRecipients = User::query()
            ->whereNotNull('telegram_chat_id')
            ->where('telegram_notifications_enabled', true)
            ->orderBy('name')
            ->pluck('name')
            ->all();

        // People selectable as additional guests: never in any booking, or previously with this capogruppo
        $selectablePeople = Person::selectableForCapogruppo($prenotazioni->person_id)
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get();
        $approvedPaymentOffer = $prenotazioni->paymentOffers
            ->where('flow', PaymentOffer::FLOW_APPROVED_REQUEST)
            ->sortByDesc('id')
            ->first();
        $approvedPaymentOfferIds = $prenotazioni->paymentOffers
            ->where('flow', PaymentOffer::FLOW_APPROVED_REQUEST)
            ->modelKeys();
        $approvedPaymentAttemptInFlight = $approvedPaymentOfferIds !== [] && PaymentAttempt::query()
            ->whereIn('payment_offer_id', $approvedPaymentOfferIds)
            ->whereIn('state', [
                PaymentAttempt::STATE_CREATED,
                PaymentAttempt::STATE_OPEN,
                PaymentAttempt::STATE_PROCESSING,
                PaymentAttempt::STATE_UNCERTAIN,
                PaymentAttempt::STATE_PAID,
            ])
            ->get(['state', 'provider_checkout_session_id', 'provider_snapshot'])
            ->contains(fn (PaymentAttempt $attempt): bool => $attempt->state !== PaymentAttempt::STATE_CREATED
                || ($attempt->provider_snapshot['checkout_creation_started'] ?? null) !== false
                || $attempt->provider_checkout_session_id !== null);

        return view('admin.bookings.show', [
            'booking' => $prenotazioni,
            'selectablePeople' => $selectablePeople,
            'hostKeeperEmails' => $hostKeeperEmails,
            'telegramRecipients' => $telegramRecipients,
            'approvedPaymentOffer' => $approvedPaymentOffer,
            'approvedPaymentAttemptInFlight' => $approvedPaymentAttemptInFlight,
            'stripeApprovedPaymentEnabled' => app(PaymentPolicySettings::class)->current()['enabled'],
        ]);
    }

    public function previewEmail(Booking $prenotazioni, string $emailType): Response
    {
        $prenotazioni->load('person', 'bookingRequest');

        $mail = match ($emailType) {
            'confirmation' => new BookingConfirmedMail($prenotazioni),
            'host-keeper' => new BookingHostKeeperMail($prenotazioni),
            'payment-received' => new BookingPaymentReceivedMail($prenotazioni),
            'checkin-reminder' => new CheckinReminderMail($prenotazioni),
            'checkin-completed' => new CheckinCompletedMail($prenotazioni),
            'review-request' => new ReviewRequestMail($prenotazioni),
            default => abort(404),
        };

        return response($mail->render())->header('Content-Type', 'text/html; charset=UTF-8');
    }

    public function edit(Booking $prenotazioni): View
    {
        $prenotazioni->loadMissing('bookingRequest');
        $people = Person::orderBy('last_name')->orderBy('first_name')->get();

        return view('admin.bookings.form', [
            'booking' => $prenotazioni,
            'people' => $people,
            'stripeApprovedPaymentReview' => ($prenotazioni->bookingRequest?->stripe_payment_eligible ?? false)
                && app(PaymentPolicySettings::class)->current()['enabled'],
        ]);
    }

    public function update(
        Request $request,
        Booking $prenotazioni,
        AvailabilityService $availabilityService,
        AvailabilityLockService $availabilityLockService,
    ): RedirectResponse {
        $data = $this->validated($request);
        $person = Person::findOrFail($data['person_id']);

        $updated = $availabilityLockService->synchronize(function () use ($data, $person, $prenotazioni, $availabilityService): bool|string {
            $prenotazioni->refresh();

            if ($this->hasPaymentRisk($prenotazioni) && (
                $prenotazioni->checkin->toDateString() !== $data['checkin']
                || $prenotazioni->checkout->toDateString() !== $data['checkout']
                || (array_key_exists('income_amount', $data)
                    && $prenotazioni->income_amount !== ($data['income_amount'] === null
                        ? null : number_format((float) $data['income_amount'], 2, '.', '')))
                || (array_key_exists('income_paid', $data) && (bool) $data['income_paid'] !== (bool) $prenotazioni->income_paid)
                || (array_key_exists('income_paid_at', $data)
                    && $prenotazioni->income_paid_at?->toDateString() !== ($data['income_paid_at'] === null
                        ? null : Carbon::parse($data['income_paid_at'])->toDateString()))
            )) {
                return 'payment';
            }

            if (! $prenotazioni->isCanceled()
                && ! $availabilityService->isAvailable($data['checkin'], $data['checkout'], ignoreBookingId: $prenotazioni->id)) {
                return false;
            }

            $person->autoSubscribeToNewsletter();
            $prenotazioni->update($data);

            if ($prenotazioni->availabilityBlock) {
                $prenotazioni->availabilityBlock->update([
                    'start_date' => $data['checkin'],
                    'end_date' => $data['checkout'],
                ]);
            }

            return true;
        });

        if ($updated === 'payment') {
            return back()->withInput()->withErrors(['checkin' => 'Impossibile modificare date o pagamento: il pagamento Stripe richiede prima una verifica.']);
        }

        if (! $updated) {
            return back()->withInput()->withErrors(['checkin' => __('app.booking_dates_unavailable')]);
        }

        $prenotazioni->loadMissing('bookingRequest');
        if (
            $prenotazioni->bookingRequest?->stripe_payment_eligible
            && app(PaymentPolicySettings::class)->current()['enabled']
        ) {
            return redirect()->route('admin.bookings.show', $prenotazioni)
                ->with('success', 'Importo della richiesta Stripe salvato: verifica il riepilogo prima di inviare il link di pagamento.');
        }

        return redirect()->route('admin.bookings.index')->with('success', 'Prenotazione aggiornata.');
    }

    public function destroy(Booking $prenotazioni, AvailabilityLockService $availabilityLockService): RedirectResponse
    {
        $deleted = $availabilityLockService->synchronize(function () use ($prenotazioni): bool {
            $prenotazioni->refresh();
            if ($this->hasPaymentRisk($prenotazioni)) {
                return false;
            }
            $prenotazioni->availabilityBlock?->delete();
            $prenotazioni->delete();

            return true;
        });

        if (! $deleted) {
            return redirect()->back()->with('error', 'Impossibile eliminare: il pagamento Stripe richiede prima una verifica.');
        }

        return redirect()->route('admin.bookings.index')->with('success', 'Prenotazione eliminata.');
    }

    public function cancel(
        Booking $prenotazioni,
        Request $request,
        PaymentOfferService $paymentOffers,
    ): RedirectResponse {
        $outcome = $paymentOffers->cancelApprovedBooking(
            $prenotazioni->id,
            (int) $request->user()->id,
            $request->boolean('confirm_payment_risk'),
        );

        return match ($outcome) {
            ApprovedBookingCancellationOutcome::CANCELLED => redirect()->back()
                ->with('success', 'Prenotazione segnata come cancellata. Giorni liberati.'),
            ApprovedBookingCancellationOutcome::CANCELLED_WITH_PAYMENT_RISK => redirect()->back()
                ->with('warning', 'Prenotazione cancellata e giorni liberati, ma un pagamento Stripe resta incerto. Verifica Stripe: se l’incasso si completa, effettua manualmente il rimborso.'),
            ApprovedBookingCancellationOutcome::CONFIRMATION_REQUIRED => redirect()->route('admin.bookings.edit', $prenotazioni)
                ->with('error', 'Stripe non può confermare che il pagamento sia terminato. La prenotazione resta attiva; puoi scegliere esplicitamente di assumerti il rischio di cancellare e liberare le date.')
                ->with('confirm_payment_risk_required', true),
            ApprovedBookingCancellationOutcome::PAYMENT_SUCCEEDED => redirect()->back()
                ->with('error', 'Stripe segnala un pagamento riuscito. La prenotazione non è stata cancellata; riconcilia il pagamento prima di procedere.'),
            ApprovedBookingCancellationOutcome::BLOCKED => redirect()->back()
                ->with('error', 'Impossibile cancellare: esiste un pagamento o evento Stripe da riconciliare. Prenotazione e date restano attive.'),
        };
    }

    private function hasPaymentRisk(Booking $booking): bool
    {
        return PaymentOffer::query()->where('booking_id', $booking->id)
            ->where(function ($query): void {
                $query->where(function ($query): void {
                    $query->whereNull('revoked_at')
                        ->where(function ($query): void {
                            $query->where('state', PaymentOffer::STATE_PROCESSING)
                                ->orWhere(function ($query): void {
                                    $query->where('state', PaymentOffer::STATE_OPEN)
                                        ->where(function ($query): void {
                                            $query->where('flow', '!=', PaymentOffer::FLOW_APPROVED_REQUEST)
                                                ->orWhereNotNull('sent_at');
                                        });
                                });
                        });
                })->orWhere('state', PaymentOffer::STATE_CONFLICT)
                    ->orWhereHas('attempts.events', function ($query): void {
                        $query->whereIn('state', ['received', 'review'])
                            ->where('normalized_payload->status', 'succeeded');
                    })->orWhereHas('attempts', function ($query): void {
                        $query->whereIn('state', [
                            PaymentAttempt::STATE_CREATED,
                            PaymentAttempt::STATE_OPEN,
                            PaymentAttempt::STATE_PROCESSING,
                            PaymentAttempt::STATE_UNCERTAIN,
                        ]);
                    });
            })->exists();
    }

    /**
     * Send the approved-request Stripe link or the legacy bank-transfer confirmation.
     */
    public function sendConfirmationEmail(
        Booking $prenotazioni,
        Request $request,
        PaymentOfferService $paymentOffers,
        PaymentPolicySettings $paymentPolicySettings,
    ): RedirectResponse {
        $prenotazioni->load('person', 'bookingRequest');

        if (empty($prenotazioni->person->email)) {
            return redirect()->back()->with('error', "Impossibile inviare: l'ospite non ha un indirizzo email.");
        }

        $approvedOffer = PaymentOffer::query()
            ->where('booking_id', $prenotazioni->id)
            ->where('flow', PaymentOffer::FLOW_APPROVED_REQUEST)
            ->latest('id')
            ->first();

        $isStripeApprovedRequest = $prenotazioni->bookingRequest?->stripe_payment_eligible
            && $prenotazioni->source === 'direct';
        $isEligibleApprovedRequest = $isStripeApprovedRequest
            && ! $prenotazioni->isCanceled()
            && ! $prenotazioni->income_paid;
        $stripeEnabled = $paymentPolicySettings->current()['enabled'];

        if ($approvedOffer !== null && (! $isEligibleApprovedRequest || ! $stripeEnabled)) {
            return redirect()->back()->with('error', 'Il link Stripe esistente non può essere reinviato in questo stato.');
        }

        if (
            $isEligibleApprovedRequest
            && $stripeEnabled
            && ($approvedOffer !== null || $prenotazioni->confirmation_sent_at === null)
        ) {
            if (! $request->boolean('confirm_amount_reviewed')) {
                return redirect()->back()->with('error', 'Conferma di aver verificato l’importo salvato prima di inviare o reinviare il link Stripe.');
            }

            if (! is_numeric($prenotazioni->income_amount) || (int) round((float) $prenotazioni->income_amount * 100) <= 0) {
                return redirect()->route('admin.bookings.edit', $prenotazioni)
                    ->withErrors(['income_amount' => 'Inserisci un importo della prenotazione maggiore di zero prima di inviare il link.']);
            }

            $created = $paymentOffers->createApprovedOffer($prenotazioni);
            $sentAt = now();
            $mail = new ApprovedBookingPaymentLinkMail($created['offer'], $created['token'], $sentAt);

            Mail::to($prenotazioni->person->email)
                ->locale($created['offer']->locale ?? 'it')
                ->send($mail);

            $paymentOffers->markApprovedOfferSent($created['offer']->id, $sentAt);

            return redirect()->back()->with(
                'success',
                'Link Stripe inviato a '.$prenotazioni->person->email.'. Il link precedente è stato revocato; il nuovo periodo indicativo parte da questo invio. La prenotazione resta in attesa di pagamento e non sarà cancellata automaticamente.',
            );
        }

        if ($approvedOffer !== null) {
            return redirect()->back()->with('error', 'Il link Stripe esistente non può essere reinviato in questo stato.');
        }

        if (! User::paymentOwner()) {
            return redirect()->back()->with('error', 'Impossibile inviare: nessun host owner abilitato ai pagamenti.');
        }

        Mail::to($prenotazioni->person->email)->send(new BookingConfirmedMail($prenotazioni));

        $hostKeeperEmails = User::query()
            ->whereHas('role', fn ($query) => $query->where('name', 'host_keeper'))
            ->whereNotNull('email')
            ->pluck('email')
            ->all();

        if ($hostKeeperEmails !== []) {
            Mail::to($hostKeeperEmails)->send(new BookingHostKeeperMail($prenotazioni));
        }

        $prenotazioni->update(['confirmation_sent_at' => now()]);

        return redirect()->back()->with('success', 'Email di conferma prenotazione inviata a '.$prenotazioni->person->email.'.');
    }

    /**
     * Manually (re)send the online check-in reminder email, e.g. for testing or
     * to nudge a guest ahead of the automatic reminder sent by the
     * `checkin:send-reminders` scheduled command (config: reminder_lead_days).
     */
    public function sendCheckinReminderEmail(Booking $prenotazioni): RedirectResponse
    {
        $prenotazioni->load('person');

        if (empty($prenotazioni->person->email)) {
            return redirect()->back()->with('error', "Impossibile inviare: l'ospite non ha un indirizzo email.");
        }

        Mail::to($prenotazioni->person->email)->send(new CheckinReminderMail($prenotazioni));
        $prenotazioni->update(['checkin_reminder_sent_at' => now()]);

        return redirect()->back()->with('success', 'Email di promemoria check-in online inviata a '.$prenotazioni->person->email.'.');
    }

    public function sendReviewRequestEmail(Booking $prenotazioni): RedirectResponse
    {
        $prenotazioni->load('person');

        if (empty($prenotazioni->person->email)) {
            return redirect()->back()->with('error', "Impossibile inviare: l'ospite non ha un indirizzo email.");
        }

        Mail::to($prenotazioni->person->email)->send(new ReviewRequestMail($prenotazioni));
        $prenotazioni->update(['review_request_sent_at' => now()]);

        return redirect()->back()->with('success', 'Email per la recensione inviata a '.$prenotazioni->person->email.'.');
    }

    /**
     * Mark the payment as received and send the corresponding guest email.
     */
    public function sendPaymentReceivedEmail(Booking $prenotazioni): RedirectResponse
    {
        $prenotazioni->load('person');

        if ($this->hasPaymentRisk($prenotazioni)) {
            return redirect()->back()->with('error', 'Impossibile confermare il pagamento: il pagamento Stripe richiede prima una verifica.');
        }

        if (empty($prenotazioni->person->email)) {
            return redirect()->back()->with('error', "Impossibile inviare: l'ospite non ha un indirizzo email.");
        }

        $wasAlreadyPaid = (bool) $prenotazioni->income_paid;

        Mail::to($prenotazioni->person->email)->send(new BookingPaymentReceivedMail($prenotazioni));
        $prenotazioni->update([
            'income_paid' => true,
            'income_paid_at' => $wasAlreadyPaid ? $prenotazioni->income_paid_at : today(),
            'payment_received_sent_at' => now(),
        ]);

        return redirect()->back()->with('success', 'Email di pagamento ricevuto inviata a '.$prenotazioni->person->email.'.');
    }

    public function notifyTelegram(
        Booking $prenotazioni,
        TelegramService $telegram,
        TelegramBookingMessageBuilder $messages,
    ): JsonResponse {
        if ($telegram->countRecipients() === 0) {
            return response()->json(['sent' => false, 'reason' => 'no_recipients']);
        }

        $telegram->sendToAllRecipients($messages->buildBookingSummary($prenotazioni));
        $prenotazioni->update(['telegram_notified_at' => now()]);

        return response()->json(['sent' => true]);
    }

    public function restore(
        Booking $prenotazioni,
        AvailabilityService $availabilityService,
        AvailabilityLockService $availabilityLockService,
    ): RedirectResponse {
        $restored = $availabilityLockService->synchronize(function () use ($prenotazioni, $availabilityService): bool {
            $prenotazioni->refresh();

            if (! $prenotazioni->isCanceled()) {
                return true;
            }

            if (! $availabilityService->isAvailable(
                $prenotazioni->checkin->toDateString(),
                $prenotazioni->checkout->toDateString(),
                ignoreBookingId: $prenotazioni->id,
            )) {
                return false;
            }

            $prenotazioni->update(['canceled_at' => null]);

            return true;
        });

        return $restored
            ? redirect()->back()->with('success', 'Cancellazione rimossa. Prenotazione di nuovo attiva.')
            : redirect()->back()->with('error', 'Ripristino non possibile: il periodo risulta già occupato.');
    }

    // Personal blocks management (owner/maintenance)
    public function showBlock(AvailabilityBlock $block): View
    {
        return view('admin.bookings.show-block', compact('block'));
    }

    public function editBlock(AvailabilityBlock $block): View
    {
        abort_if($block->reason === 'pending_payment', 403);

        return view('admin.bookings.form-block', compact('block'));
    }

    public function updateBlock(
        Request $request,
        AvailabilityBlock $block,
        AvailabilityService $availabilityService,
        AvailabilityLockService $availabilityLockService,
    ): RedirectResponse {
        $data = $this->validatedBlock($request);
        $updated = $availabilityLockService->synchronize(function () use ($data, $block, $availabilityService): bool {
            $block->refresh();
            abort_if($block->reason === 'pending_payment', 403);

            if (! $availabilityService->isAvailableForManualBlock($data['start_date'], $data['end_date'], $block->id)) {
                return false;
            }

            $block->update($data);

            return true;
        });

        if (! $updated) {
            return back()->withInput()->withErrors(['start_date' => __('app.booking_dates_unavailable')]);
        }

        return redirect()->route('admin.bookings.index')->with('success', 'Blocco aggiornato.');
    }

    public function destroyBlock(AvailabilityBlock $block, AvailabilityLockService $availabilityLockService): RedirectResponse
    {
        $availabilityLockService->synchronize(function () use ($block): void {
            $block->refresh();
            abort_if($block->reason === 'pending_payment', 403);
            $block->delete();
        });

        return redirect()->route('admin.bookings.index')->with('success', 'Blocco rimosso.');
    }

    private function validated(Request $request): array
    {
        if ($request->boolean('income_includes_parking')) {
            $request->merge([
                'parking_paid' => $request->boolean('income_paid'),
                'parking_paid_at' => $request->input('income_paid_at'),
            ]);
        }

        $validator = Validator::make($request->all(), [
            'person_id' => ['required', 'exists:people,id'],
            'checkin' => ['required', 'date'],
            'checkout' => ['required', 'date', 'after:checkin'],
            'adults' => ['required', 'integer', 'min:1', 'max:6'],
            'children' => ['nullable', 'integer', 'min:0', 'max:6'],
            'babies' => ['nullable', 'integer', 'min:0', 'max:6'],
            'pets' => ['nullable', 'integer', 'min:0', 'max:4'],
            'source' => ['required', 'in:direct,airbnb,booking,interhome'],
            'external_ref' => ['nullable', 'string', 'max:60'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'checkin_reminder_enabled' => ['required', 'boolean'],
            'income_amount' => ['nullable', 'numeric', 'min:0', 'max:99999.99'],
            'income_paid' => ['nullable', 'boolean'],
            'income_paid_at' => ['nullable', 'date'],
            'income_includes_cleaning' => ['nullable', 'boolean'],
            'income_includes_linen' => ['nullable', 'boolean'],
            'income_includes_parking' => ['nullable', 'boolean'],
            'cleaning_amount' => ['nullable', 'numeric', 'min:0', 'max:99999.99'],
            'cleaning_paid' => ['nullable', 'boolean'],
            'linen_amount' => ['nullable', 'numeric', 'min:0', 'max:99999.99'],
            'linen_paid' => ['nullable', 'boolean'],
            'parking_amount' => ['nullable', 'numeric', 'min:0', 'max:99999.99'],
            'parking_paid' => ['nullable', 'boolean'],
            'parking_paid_at' => ['nullable', 'date'],
            'services_paid_at' => ['nullable', 'date'],
            'income_tax' => ['nullable', 'boolean'],
            'cleaning_tax' => ['nullable', 'boolean'],
            'linen_tax' => ['nullable', 'boolean'],
            'parking_tax' => ['nullable', 'boolean'],
        ]);

        $validator->after(function ($validator) use ($request): void {
            foreach ([
                'income_paid' => 'income_paid_at',
                'cleaning_paid' => 'services_paid_at',
                'linen_paid' => 'services_paid_at',
                'parking_paid' => 'parking_paid_at',
            ] as $status => $date) {
                if ($request->boolean($status) && ! $request->filled($date)) {
                    $validator->errors()->add($date, 'Inserisci la data del pagamento.');
                }
            }

            $included = 0;
            foreach (['cleaning', 'linen', 'parking'] as $service) {
                $amount = $request->input($service.'_amount');
                if ($request->boolean('income_includes_'.$service) && is_numeric($amount)) {
                    $included += (int) round((float) $amount * 100);
                }
            }
            $income = $request->input('income_amount');
            if ($included > 0 && ! is_numeric($income)) {
                $validator->errors()->add('income_amount', "Inserisci l'importo della prenotazione.");
            } elseif (is_numeric($income) && $included > (int) round((float) $income * 100)) {
                $validator->errors()->add('income_amount', "Gli importi inclusi superano l'importo della prenotazione.");
            }
        });

        return $validator->validate();
    }

    private function validatedBlock(Request $request): array
    {
        return $request->validate([
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'reason' => ['required', 'in:owner,maintenance'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
    }
}
