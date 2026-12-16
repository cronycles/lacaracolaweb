@extends('layouts.admin')

@section('title', 'Prenotazione — ' . $booking->person->full_name)

@section('content')
    @php
        $guestEmail = $booking->person->email ?: 'nessun indirizzo email';
        $apartmentEmail = config('apartment.email');
        $hostKeeperSummary = $hostKeeperEmails !== [] ? implode(', ', $hostKeeperEmails) : 'nessun host keeper';
        $telegramSummary = $telegramRecipients !== [] ? implode(', ', $telegramRecipients) : 'nessun destinatario abilitato';
        $stripeApprovedRequest = $stripeApprovedPaymentEnabled
            && ($booking->bookingRequest?->stripe_payment_eligible ?? false)
            && $booking->source === 'direct'
            && !$booking->isCanceled()
            && !$booking->income_paid
            && ($approvedPaymentOffer !== null || $booking->confirmation_sent_at === null);
        $approvedPaymentResendBlocked = $approvedPaymentAttemptInFlight
            || ($approvedPaymentOffer !== null && in_array($approvedPaymentOffer->state, [
                \App\Models\PaymentOffer::STATE_PROCESSING,
                \App\Models\PaymentOffer::STATE_PAID,
                \App\Models\PaymentOffer::STATE_CONFLICT,
            ], true));
        $stripeApprovedAmountReady = is_numeric($booking->income_amount)
            && (float) $booking->income_amount > 0;
        $approvedPaymentOverdue = $approvedPaymentOffer?->sent_at !== null
            && $approvedPaymentOffer->state === \App\Models\PaymentOffer::STATE_OPEN
            && $approvedPaymentOffer->indicative_deadline_at?->isPast();
        $alloggiatiWebReported = $booking->guestReports->contains(fn ($report) => $report->mode === 'send' && $report->status === 'success');
        $guestReviewAvailable = $booking->hasActiveReviewWindow();
        $lateStripePaymentNeedsRefund = auth()->user()->hasPermission('view_accounting')
            && $booking->canceled_at !== null
            && $booking->paymentOffers->contains(fn ($offer) => $offer->state === \App\Models\PaymentOffer::STATE_CONFLICT
                && $offer->revoked_at !== null
                && $offer->attempts->contains(fn ($attempt) => $attempt->provider === 'stripe'
                    && $attempt->state === \App\Models\PaymentAttempt::STATE_PAID
                    && $attempt->refunds->where('state', 'succeeded')->sum('amount_cents') < $attempt->amount_cents));
    @endphp
    <div class="booking-page">
        @if ($lateStripePaymentNeedsRefund)
            <div class="flash flash--warning" role="alert">
                <strong>Pagamento Stripe ricevuto dopo la cancellazione.</strong>
                La prenotazione resta cancellata e non è stata confermata. Verifica l’incasso in Stripe e avvia manualmente il rimborso; non inviare all’ospite una conferma di prenotazione.
            </div>
        @endif
        <div class="booking-header">
            <a href="{{ route('admin.bookings.index') }}" class="btn btn--outline btn--sm">← Prenotazioni</a>
            @if(auth()->user()->hasPermission('manage_bookings'))
                <a href="{{ route('admin.bookings.edit', $booking) }}" class="btn btn--primary btn--sm">Modifica</a>
                <form method="POST" action="{{ route('admin.bookings.destroy', $booking) }}"
                      onsubmit="return confirm('Eliminare questa prenotazione?')" class="booking-header__danger">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn--danger btn--sm">Elimina</button>
                </form>
            @endif
        </div>

        @if(auth()->user()->hasPermission('manage_bookings') || auth()->user()->hasPermission('manage_reviews'))
            <section class="booking-workflow" aria-labelledby="booking-workflow-title">
                <h2 class="booking-workflow__title" id="booking-workflow-title">Stato e prossime azioni</h2>

            @if(auth()->user()->hasPermission('manage_bookings'))
                <div class="booking-step">
                    <span class="booking-step__number{{ $booking->confirmation_sent_at ? ' booking-step__number--completed' : '' }}" title="{{ $booking->confirmation_sent_at ? 'Conferma prenotazione inviata' : 'Conferma prenotazione non ancora inviata' }}">1</span>
                    <div>
                        <div class="booking-step__label">{{ $stripeApprovedRequest || $approvedPaymentOffer ? 'Pagamento Stripe' : 'Conferma prenotazione' }}</div>
                        <div class="booking-step__status">
                            @if ($approvedPaymentOverdue)
                                Periodo indicativo scaduto il {{ $approvedPaymentOffer->indicative_deadline_at->format('d/m/Y H:i') }}; prenotazione attiva e date ancora bloccate.
                            @elseif ($approvedPaymentOffer !== null && $approvedPaymentOffer->sent_at === null)
                                Link preparato ma invio non confermato; non è pagabile.
                            @elseif ($approvedPaymentOffer?->sent_at)
                                Link inviato il {{ $approvedPaymentOffer->sent_at->format('d/m/Y H:i') }} ·
                                @switch($approvedPaymentOffer->state)
                                    @case(\App\Models\PaymentOffer::STATE_PAID) Pagamento verificato @break
                                    @case(\App\Models\PaymentOffer::STATE_PROCESSING) Pagamento in corso @break
                                    @case(\App\Models\PaymentOffer::STATE_CANCELLED) Link revocato @break
                                    @case(\App\Models\PaymentOffer::STATE_CONFLICT) Richiede intervento @break
                                    @case(\App\Models\PaymentOffer::STATE_EXPIRED) Link scaduto @break
                                    @default In attesa di pagamento
                                @endswitch
                                @if ($approvedPaymentOffer->indicative_deadline_at)
                                    · termine indicativo {{ $approvedPaymentOffer->indicative_deadline_at->format('d/m/Y H:i') }}
                                @endif
                            @else
                                {{ $booking->confirmation_sent_at ? 'Ultimo invio: '.$booking->confirmation_sent_at->format('d/m/Y H:i') : 'Non ancora inviata' }}
                            @endif
                        </div>
                    </div>
                    <div class="booking-step__action">
                    @if ($stripeApprovedRequest)
                        @if ($errors->has('payment_offer'))
                            <p class="form-error" role="alert">{{ $errors->first('payment_offer') }}</p>
                        @endif
                        @if ($approvedPaymentResendBlocked)
                            <p class="form-hint">Il reinvio è sospeso finché il pagamento esistente non è stato riconciliato. Non verrà creato un secondo link pagabile.</p>
                        @elseif (!$stripeApprovedAmountReady)
                            <p class="form-hint">Inserisci un importo maggiore di zero in <a href="{{ route('admin.bookings.edit', $booking) }}">Modifica prenotazione</a> prima di inviare il link.</p>
                        @else
                            <p class="form-hint">Verifica l’importo in <a href="{{ route('admin.bookings.edit', $booking) }}">Modifica prenotazione</a> prima di inviare. Importo salvato: € {{ number_format((float) $booking->income_amount, 2, ',', '.') }}. @if ($approvedPaymentOffer?->sent_at)Il link attuale sarà revocato e il nuovo periodo indicativo inizierà dopo l’invio riuscito.@elseif ($approvedPaymentOffer !== null)Il tentativo di invio precedente non è stato confermato; questo link non è pagabile.@endif</p>
                            <form method="POST" action="{{ route('admin.bookings.send-confirmation', $booking) }}" class="js-confirm-send-mail"
                                  data-confirm-message="{{ $approvedPaymentOffer?->sent_at ? 'Reinviare il link Stripe privato all’ospite?' : ($approvedPaymentOffer !== null ? 'Riprovare l’invio del link Stripe privato?' : 'Inviare il link Stripe privato all’ospite?') }} Il link precedente sarà revocato, il nuovo periodo indicativo partirà dopo l’invio riuscito e la prenotazione resterà in attesa di pagamento senza cancellazione automatica. Destinatari: ospite {{ $guestEmail }}; BCC {{ $apartmentEmail }}.">
                                @csrf
                                <label class="payment-table__check">
                                    <input type="checkbox" name="confirm_amount_reviewed" value="1" class="form-checkbox" required>
                                    <span>Confermo di aver verificato l’importo concordato</span>
                                </label>
                                <button type="submit" class="btn btn--primary btn--sm">{{ $approvedPaymentOffer?->sent_at ? 'Reinvia link di pagamento' : ($approvedPaymentOffer !== null ? 'Riprova invio' : 'Invia link di pagamento') }}</button>
                                <span class="booking-step__recipients">A: {{ $guestEmail }} · BCC: {{ $apartmentEmail }}</span>
                            </form>
                        @endif
                    @elseif (!$approvedPaymentOffer)
                        <form method="POST" action="{{ route('admin.bookings.send-confirmation', $booking) }}" class="js-confirm-send-mail"
                              data-confirm-message="{{ $booking->confirmation_sent_at ? 'Email già inviata il '.$booking->confirmation_sent_at->format('d/m/Y H:i').'. Inviare di nuovo?' : 'Inviare l\'email di conferma prenotazione con le istruzioni di pagamento?' }} Destinatari: ospite {{ $guestEmail }}; BCC {{ $apartmentEmail }}; email operativa separata agli host keeper: {{ $hostKeeperSummary }}.">
                            @csrf
                            <button type="submit" class="btn btn--outline btn--sm">{{ $booking->confirmation_sent_at ? 'Invia di nuovo' : 'Conferma prenotazione' }}</button>
                            <span class="booking-step__recipients">A: {{ $guestEmail }} · BCC: {{ $apartmentEmail }} · Host keeper: {{ $hostKeeperSummary }}</span>
                        </form>
                        <div class="booking-step__previews">
                            <a href="{{ route('admin.bookings.email-preview', [$booking, 'confirmation']) }}" target="_blank" rel="noopener" class="booking-preview-link">Anteprima cliente</a>
                            <a href="{{ route('admin.bookings.email-preview', [$booking, 'host-keeper']) }}" target="_blank" rel="noopener" class="booking-preview-link">Anteprima host keeper</a>
                        </div>
                    @endif
                    </div>
                </div>

                <div class="booking-step">
                    <span class="booking-step__number{{ $booking->payment_received_sent_at ? ' booking-step__number--completed' : '' }}" title="{{ $booking->payment_received_sent_at ? 'Conferma pagamento ricevuto inviata' : 'Conferma pagamento ricevuto non ancora inviata' }}">2</span>
                    <div>
                        <div class="booking-step__label">Pagamento ricevuto</div>
                        <div class="booking-step__status">
                            @if($booking->income_paid)
                                Incassato{{ $booking->income_paid_at ? ' il '.$booking->income_paid_at->format('d/m/Y') : '' }}
                            @else
                                Non ancora segnato come incassato
                            @endif
                            @if($booking->payment_received_sent_at)
                                · Ultimo invio: {{ $booking->payment_received_sent_at->format('d/m/Y H:i') }}
                            @endif
                        </div>
                    </div>
                    <div class="booking-step__action">
                    <form method="POST" action="{{ route('admin.bookings.send-payment-received', $booking) }}" class="js-confirm-send-mail"
                                                    data-confirm-message="{{ $booking->payment_received_sent_at ? 'Conferma pagamento già inviata il '.$booking->payment_received_sent_at->format('d/m/Y H:i').'. Il pagamento risulta incassato. Inviare di nuovo?' : 'Segnare il pagamento come incassato e inviare la conferma all\'ospite?' }} Destinatari: ospite {{ $guestEmail }}; BCC {{ $apartmentEmail }}.">
                        @csrf
                        <button type="submit" class="btn btn--primary btn--sm">{{ $booking->payment_received_sent_at ? 'Invia di nuovo' : 'Segna incassato e conferma' }}</button>
                                                <span class="booking-step__recipients">A: {{ $guestEmail }} · BCC: {{ $apartmentEmail }}</span>
                    </form>
                    <div class="booking-step__previews">
                        <a href="{{ route('admin.bookings.email-preview', [$booking, 'payment-received']) }}" target="_blank" rel="noopener" class="booking-preview-link">Anteprima email</a>
                    </div>
                    </div>
                </div>

                <div class="booking-step">
                    <span class="booking-step__number{{ $booking->checkin_completed_at ? ' booking-step__number--completed' : '' }}" title="{{ $booking->checkin_completed_at ? 'Check-in online completato' : 'Check-in online non ancora completato' }}">3</span>
                    <div>
                        <div class="booking-step__label">Check-in online</div>
                        <div class="booking-step__status">
                            {{ $booking->checkin_completed_at ? 'Completato il '.$booking->checkin_completed_at->format('d/m/Y H:i') : 'Non ancora completato' }}
                            · {{ $booking->checkin_reminder_sent_at ? 'Ultimo promemoria: '.$booking->checkin_reminder_sent_at->format('d/m/Y H:i') : 'Promemoria non inviato' }}
                            · {{ $booking->checkin_reminder_enabled ? 'Invio automatico attivo' : 'Invio automatico disattivato' }}
                        </div>
                    </div>
                    <div class="booking-step__action">
                    <form method="POST" action="{{ route('admin.bookings.send-checkin-reminder', $booking) }}" class="js-confirm-send-mail"
                                                    data-confirm-message="{{ $booking->checkin_reminder_sent_at ? 'Promemoria già inviato il '.$booking->checkin_reminder_sent_at->format('d/m/Y H:i').'. Inviare di nuovo?' : 'Inviare il promemoria check-in online?' }} Destinatari: ospite {{ $guestEmail }}; BCC {{ $apartmentEmail }}.">
                        @csrf
                        <button type="submit" class="btn btn--outline btn--sm">{{ $booking->checkin_reminder_sent_at ? 'Invia di nuovo' : 'Invia promemoria check-in' }}</button>
                                                <span class="booking-step__recipients">A: {{ $guestEmail }} · BCC: {{ $apartmentEmail }}</span>
                    </form>
                    <div class="booking-step__previews">
                        <a href="{{ route('admin.bookings.email-preview', [$booking, 'checkin-reminder']) }}" target="_blank" rel="noopener" class="booking-preview-link">Anteprima email</a>
                        <a href="{{ route('admin.bookings.email-preview', [$booking, 'checkin-completed']) }}" target="_blank" rel="noopener" class="booking-preview-link">Anteprima check-in completato</a>
                        <a href="{{ route('checkin.show', $booking->checkin_token) }}" target="_blank" rel="noopener" class="booking-preview-link">Apri form check-in</a>
                    </div>
                    </div>
                </div>

                <div class="booking-step">
                    <span class="booking-step__number{{ $alloggiatiWebReported ? ' booking-step__number--completed' : '' }}" title="{{ $alloggiatiWebReported ? 'Ospiti segnalati ad Alloggiati Web' : 'Ospiti non ancora segnalati ad Alloggiati Web' }}">4</span>
                    <div>
                        <div class="booking-step__label">Ospiti e Alloggiati Web</div>
                        <div class="booking-step__status">Disponibile anche se il check-in online non è stato completato</div>
                    </div>
                    <a href="{{ route('admin.guest-reporting.show', $booking) }}" class="booking-step__action btn btn--outline btn--sm">Segnala ospiti</a>
                </div>
                @endif

                @if(auth()->user()->hasPermission('manage_reviews'))
                <div class="booking-step">
                    <span class="booking-step__number{{ $booking->review ? ' booking-step__number--completed' : '' }}" title="{{ $booking->review ? 'Recensione presente' : 'Recensione non ancora inserita' }}">5</span>
                    <div>
                        <div class="booking-step__label">Recensione</div>
                        <div class="booking-step__status">
                            @if($booking->review)
                                Inserita · {{ $booking->review->rating }} / 10{{ $booking->review->is_active ? '' : ' · Nascosta' }}
                            @else
                                Non ancora inserita
                            @endif
                            · {{ $booking->review_request_sent_at ? 'Ultimo invio: '.$booking->review_request_sent_at->format('d/m/Y H:i') : 'Email non inviata' }}
                        </div>
                    </div>
                    <div class="booking-step__action">
                        @if($guestReviewAvailable)
                            <form method="POST" action="{{ route('admin.bookings.send-review-request', $booking) }}" class="js-confirm-send-mail"
                                  data-confirm-message="{{ $booking->review_request_sent_at ? 'Email recensione già inviata il '.$booking->review_request_sent_at->format('d/m/Y H:i').'. Inviare di nuovo?' : 'Inviare all\'ospite il link per compilare la recensione?' }} Destinatari: ospite {{ $guestEmail }}; BCC {{ $apartmentEmail }}.">
                                @csrf
                                <button type="submit" class="btn btn--primary btn--sm">{{ $booking->review_request_sent_at ? 'Invia di nuovo' : 'Invia recensione' }}</button>
                                <span class="booking-step__recipients">A: {{ $guestEmail }} · BCC: {{ $apartmentEmail }}</span>
                            </form>
                        @else
                            <span class="booking-step__status">Finestra per l'ospite scaduta</span>
                        @endif
                        <div class="booking-step__previews">
                            @if($guestReviewAvailable)
                                <a href="{{ route('admin.bookings.email-preview', [$booking, 'review-request']) }}" target="_blank" rel="noopener" class="booking-preview-link">Anteprima email</a>
                                <a href="{{ route('review.show', $booking->review_token) }}" target="_blank" rel="noopener" class="booking-preview-link">Apri form recensione</a>
                            @endif
                            @if($booking->review)
                                <a href="{{ route('admin.reviews.edit', $booking->review) }}" class="booking-preview-link">Modifica recensione</a>
                            @else
                                <a href="{{ route('admin.reviews.create', $booking) }}" class="booking-preview-link">Aggiungi recensione</a>
                            @endif
                        </div>
                    </div>
                </div>
                @endif
            </section>

            <section class="booking-tools" aria-labelledby="booking-tools-title">
                <h2 class="booking-tools__title" id="booking-tools-title">Strumenti opzionali</h2>
                <div class="booking-tools__actions">
                    <button type="button" class="btn btn--outline btn--sm" id="btn-telegram-notify"
                            data-url="{{ route('admin.bookings.notify-telegram', $booking) }}"
                            title="Invia il riepilogo della prenotazione e degli ospiti ai destinatari configurati: {{ $telegramSummary }}">
                        Invia riepilogo Telegram
                    </button>
                    <span class="booking-step__recipients">Destinatari: {{ $telegramSummary }}</span>
                    @if($booking->telegram_notified_at)
                        <span class="booking-step__status">Ultimo invio: {{ $booking->telegram_notified_at->format('d/m/Y H:i') }}</span>
                    @endif
                </div>
            </section>
        @endif

        <div id="telegram-toast" style="display:none;margin-bottom:.75rem"></div>

        <div class="a-card">
            <div class="a-card__title">Dati prenotazione</div>
            <table class="a-table">
                <tbody>
                    <tr>
                        <th style="width:160px">Ospite</th>
                        <td>
                            <a href="{{ route('admin.people.show', $booking->person) }}"
                               style="color:#30596C;font-weight:600;text-decoration:none">
                                {{ $booking->person->full_name }}
                            </a>
                        </td>
                    </tr>
                    <tr>
                        <th>Stato</th>
                        <td>
                            @if($booking->isCanceled())
                                <span class="badge badge--canceled">Cancellata</span>
                                @if($booking->canceled_at)
                                    <span style="font-size:.8rem;color:#6b7f89;margin-left:.45rem">il {{ $booking->canceled_at->format('d/m/Y H:i') }}</span>
                                @endif
                            @else
                                <span class="badge badge--booked">Attiva</span>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <th>Check-in</th>
                        <td>{{ $booking->checkin->format('d/m/Y') }}</td>
                    </tr>
                    <tr>
                        <th>Check-out</th>
                        <td>{{ $booking->checkout->format('d/m/Y') }}</td>
                    </tr>
                    <tr>
                        <th>Notti</th>
                        <td>{{ $booking->nights }}</td>
                    </tr>
                    <tr>
                        <th>Posti letto usati</th>
                        <td>{{ $booking->total_guests }}
                            (adulti: {{ $booking->adults }},
                             bambini: {{ $booking->children ?? 0 }})
                        </td>
                    </tr>
                    <tr>
                        <th>Neonati</th>
                        <td>{{ $booking->babies ?? 0 }}</td>
                    </tr>
                    <tr>
                        <th>Animali</th>
                        <td>{{ $booking->pets ?? 0 }}</td>
                    </tr>
                    <tr>
                        <th>Origine</th>
                        <td><span class="badge badge--{{ $booking->source }}">{{ $booking->source }}</span></td>
                    </tr>
                    @if ($booking->external_ref)
                        <tr>
                            <th>Rif. esterno</th>
                            <td>{{ $booking->external_ref }}</td>
                        </tr>
                    @endif
                    @if ($booking->notes)
                        <tr>
                            <th>Note interne</th>
                            <td style="white-space:pre-line">{{ $booking->notes }}</td>
                        </tr>
                    @endif
                    <tr>
                        <th>Creata il</th>
                        <td>{{ $booking->created_at->format('d/m/Y H:i') }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        @if ($booking->bookingRequest)
            <div class="a-card" style="margin-top:1.25rem">
                <div class="a-card__title">Richiesta originale</div>
                <table class="a-table">
                    <tbody>
                        <tr>
                            <th style="width:160px">Inviata il</th>
                            <td>{{ $booking->bookingRequest->created_at->format('d/m/Y H:i') }}</td>
                        </tr>
                        @if ($booking->bookingRequest->message)
                            <tr>
                                <th>Messaggio</th>
                                <td style="white-space:pre-line">{{ $booking->bookingRequest->message }}</td>
                            </tr>
                        @endif
                    </tbody>
                </table>
            </div>
        @endif

        {{-- Additional guests (booking_person pivot) --}}
        <div class="a-card" style="margin-top:1.25rem">
            <div class="a-card__title" style="display:flex;align-items:center;justify-content:space-between">
                <span>Ospiti della prenotazione</span>
            </div>

            {{-- Primary guest (read-only) --}}
            <div style="display:flex;align-items:center;justify-content:space-between;padding:.5rem 0;border-bottom:1px solid #e8edf0">
                <div>
                    <a href="{{ route('admin.people.show', $booking->person) }}"
                       style="color:#30596C;font-weight:600;text-decoration:none">
                        {{ $booking->person->full_name }}
                    </a>
                    <span class="badge badge--outline" style="font-size:.7rem;margin-left:.5rem">Capogruppo</span>
                </div>
            </div>

            {{-- Additional guests --}}
            @foreach ($booking->additionalGuests as $guest)
                <div style="display:flex;align-items:center;justify-content:space-between;padding:.5rem 0;border-bottom:1px solid #e8edf0">
                    <a href="{{ route('admin.people.show', $guest) }}"
                       style="color:#30596C;font-weight:600;text-decoration:none">
                        {{ $guest->full_name }}
                    </a>
                    @if(auth()->user()->hasPermission('manage_bookings'))
                        <form method="POST"
                              action="{{ route('admin.bookings.guests.destroy', [$booking, $guest]) }}"
                              onsubmit="return confirm('Rimuovere {{ $guest->full_name }} dalla prenotazione?')">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn--danger btn--sm">Rimuovi</button>
                        </form>
                    @endif
                </div>
            @endforeach

            {{-- Add guest form --}}
            @if(auth()->user()->hasPermission('manage_bookings'))
                <div style="margin-top:.75rem">
                    @error('person_id')
                        <div class="alert alert--error" style="margin-bottom:.5rem;font-size:.85rem">{{ $message }}</div>
                    @enderror
                    @if((1 + $booking->additionalGuests->count()) < $booking->total_guests)
                        <form method="POST" action="{{ route('admin.bookings.guests.store', $booking) }}"
                              style="display:flex;gap:.5rem;align-items:flex-end;flex-wrap:wrap">
                            @csrf
                            <div class="form-group" style="flex:1;min-width:200px;margin:0">
                                <label class="form-label" for="guest-person-add" style="font-size:.8rem">Aggiungi ospite esistente</label>
                                <select id="guest-person-add" name="person_id" class="form-input" style="font-size:.875rem" required>
                                    <option value="">— seleziona —</option>
                                    @foreach ($selectablePeople as $p)
                                        @unless ($booking->additionalGuests->contains('id', $p->id))
                                            <option value="{{ $p->id }}">{{ $p->full_name }}</option>
                                        @endunless
                                    @endforeach
                                </select>
                            </div>
                            <button type="submit" class="btn btn--outline btn--sm" style="white-space:nowrap">+ Aggiungi</button>
                        </form>
                        <div style="margin-top:.5rem;font-size:.85rem">
                            <a href="{{ route('admin.people.create', ['attach_booking_id' => $booking->id]) }}"
                               style="color:#30596C">
                                + Crea nuovo ospite e aggiungilo a questa prenotazione
                            </a>
                        </div>
                    @else
                        <p style="font-size:.85rem;color:#666;margin:0">Numero massimo di ospiti raggiunto ({{ $booking->total_guests }} persone).</p>
                    @endif
                </div>
            @endif
        </div>

        {{-- Financial summary --}}
        <div class="a-card" style="margin-top:1.25rem">
            <div class="a-card__title">Dati economici</div>
            <table class="a-table booking-financial-table">
                <tbody>
                    @if(auth()->user()->hasPermission('view_accounting'))
                    <tr>
                        <th style="width:160px">Importo prenotazione</th>
                        <td>
                            @if ($booking->income_amount !== null)
                                <span class="badge badge--{{ $booking->income_paid ? 'paid' : 'unpaid' }}"
                                      title="{{ $booking->income_paid ? 'Incassato' : 'Da incassare' }}">
                                    € {{ number_format((float)$booking->income_amount, 2, ',', '.') }}
                                </span>
                                <span style="font-size:.8rem;color:#6b7f89;margin-left:.35rem">
                                    {{ $booking->income_paid ? 'Incassato' : 'Da incassare' }}
                                </span>
                            @else
                                <span style="color:#6b7f89">—</span>
                            @endif
                        </td>
                    </tr>
                    @foreach ($booking->paymentOffers as $paymentOffer)
                        @foreach ($paymentOffer->attempts->where('provider', 'stripe') as $paymentAttempt)
                            @php
                                $financialChecked = is_string($paymentAttempt->provider_snapshot['financial_checked_at'] ?? null);
                                $refundedCents = $paymentAttempt->refunds->where('state', 'succeeded')->sum('amount_cents');
                            @endphp
                            <tr>
                                <th>{{ $paymentAttempt->paid_at ? 'Incasso lordo Stripe' : 'Pagamento Stripe' }}</th>
                                <td>
                                    € {{ number_format($paymentAttempt->amount_cents / 100, 2, ',', '.') }}
                                    @if ($paymentAttempt->paid_at)
                                        <span style="font-size:.8rem;color:#6b7f89;margin-left:.35rem">
                                            Incassato il {{ $paymentAttempt->paid_at->timezone(config('app.timezone'))->format('d/m/Y') }}
                                        </span>
                                    @else
                                        <span style="font-size:.8rem;color:#6b7f89;margin-left:.35rem">
                                            {{ $paymentAttempt->state }}
                                        </span>
                                    @endif
                                </td>
                            </tr>
                            <tr>
                                <th>Commissione Stripe</th>
                                <td>
                                    @if ($paymentAttempt->fee_cents !== null)
                                        € {{ number_format($paymentAttempt->fee_cents / 100, 2, ',', '.') }}
                                    @else
                                        <span style="color:#6b7f89">
                                            {{ $financialChecked ? 'In attesa dei dati commissione Stripe' : 'In attesa di sincronizzazione Stripe' }}
                                        </span>
                                    @endif
                                </td>
                            </tr>
                            <tr>
                                <th>Netto Stripe</th>
                                <td>
                                    @if ($paymentAttempt->net_cents !== null)
                                        € {{ number_format($paymentAttempt->net_cents / 100, 2, ',', '.') }}
                                    @else
                                        <span style="color:#6b7f89">
                                            {{ $financialChecked ? 'In attesa dei dati di liquidazione Stripe' : 'In attesa di sincronizzazione Stripe' }}
                                        </span>
                                    @endif
                                </td>
                            </tr>
                            <tr>
                                <th>Rimborsi Stripe</th>
                                <td>
                                    @if ($financialChecked)
                                        € {{ number_format($refundedCents / 100, 2, ',', '.') }}
                                        @foreach ($paymentAttempt->refunds as $paymentRefund)
                                            <div style="font-size:.8rem;color:#6b7f89">
                                                {{ ucfirst($paymentRefund->state) }}:
                                                € {{ number_format($paymentRefund->amount_cents / 100, 2, ',', '.') }}
                                                @if ($paymentRefund->refunded_at)
                                                    — {{ $paymentRefund->refunded_at->format('d/m/Y') }}
                                                @endif
                                            </div>
                                        @endforeach
                                    @else
                                        <span style="color:#6b7f89">In attesa di sincronizzazione Stripe</span>
                                    @endif
                                </td>
                            </tr>
                            <tr>
                                <th>Dispute Stripe</th>
                                <td>
                                    @if (! $financialChecked)
                                        <span style="color:#6b7f89">In attesa di sincronizzazione Stripe</span>
                                    @elseif ($paymentAttempt->disputes->isEmpty())
                                        Nessuna
                                    @else
                                        @foreach ($paymentAttempt->disputes as $paymentDispute)
                                            <div>
                                                {{ ucfirst(str_replace('_', ' ', $paymentDispute->state)) }}:
                                                € {{ number_format($paymentDispute->amount_cents / 100, 2, ',', '.') }}
                                                @if ($paymentDispute->opened_at)
                                                    — {{ $paymentDispute->opened_at->format('d/m/Y') }}
                                                @endif
                                            </div>
                                        @endforeach
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    @endforeach
                    @endif
                    <tr>
                        <th style="width:160px">Pulizie</th>
                        <td>
                            @if ($booking->cleaning_amount !== null)
                                <span class="badge badge--{{ $booking->cleaning_paid ? 'paid' : 'unpaid' }}"
                                      title="{{ $booking->cleaning_paid ? 'Pagate' : 'Da pagare' }}">
                                    € {{ number_format((float)$booking->cleaning_amount, 2, ',', '.') }}
                                </span>
                                <span style="font-size:.8rem;color:#6b7f89;margin-left:.35rem">
                                    {{ $booking->cleaning_paid ? 'Pagate' : 'Da pagare' }}
                                </span>
                            @else
                                <span style="color:#6b7f89">—</span>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <th>Biancheria</th>
                        <td>
                            @if ($booking->linen_amount !== null)
                                <span class="badge badge--{{ $booking->linen_paid ? 'paid' : 'unpaid' }}"
                                      title="{{ $booking->linen_paid ? 'Pagata' : 'Da pagare' }}">
                                    € {{ number_format((float)$booking->linen_amount, 2, ',', '.') }}
                                </span>
                                <span style="font-size:.8rem;color:#6b7f89;margin-left:.35rem">
                                    {{ $booking->linen_paid ? 'Pagata' : 'Da pagare' }}
                                </span>
                            @else
                                <span style="color:#6b7f89">—</span>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <th>Posto auto</th>
                        <td>
                            @if ($booking->parking_amount !== null)
                                <span class="badge badge--{{ $booking->parking_paid ? 'paid' : 'unpaid' }}"
                                      title="{{ $booking->parking_paid ? 'Incassato' : 'Da incassare' }}">
                                    € {{ number_format((float)$booking->parking_amount, 2, ',', '.') }}
                                </span>
                                <span style="font-size:.8rem;color:#6b7f89;margin-left:.35rem">
                                    {{ $booking->parking_paid ? 'Incassato' : 'Da incassare' }}
                                </span>
                            @else
                                <span style="color:#6b7f89">—</span>
                            @endif
                        </td>
                    </tr>
                    @if(auth()->user()->hasPermission('view_accounting'))
                        <tr>
                            <th>Ingresso netto prenotazione</th>
                            <td>
                                @if ($booking->indicative_net === null)
                                    <span>Non calcolabile</span>
                                @else
                                    <strong style="color:{{ $booking->indicative_net >= 0 ? '#2e7d32' : '#c62828' }}">
                                        € {{ number_format($booking->indicative_net, 2, ',', '.') }}
                                    </strong>
                                @endif
                            </td>
                        </tr>
                    @endif
                </tbody>
            </table>

        </div>

        {{-- Tax declaration section --}}
        @if(auth()->user()->hasPermission('view_accounting'))
            @php
                $hasTaxItems = $booking->income_amount !== null
                    || $booking->cleaning_amount !== null
                    || $booking->linen_amount !== null
                    || $booking->parking_amount !== null;
            @endphp
            @if($hasTaxItems)
                <div class="a-card" style="margin-top:1.25rem">
                    <div class="a-card__title">Dichiarazione dei redditi</div>
                    <p style="font-size:.8rem;color:#6b7f89;margin-bottom:.75rem">
                        Le voci marcate compariranno nella
                        <a href="{{ route('admin.tax-declaration.index') }}" style="color:#30596C">dichiarazione dei redditi</a>
                        se il relativo pagamento è già incassato/pagato e ha una data.
                        Per modificare i flag usa
                        @if(auth()->user()->hasPermission('manage_bookings'))
                            <a href="{{ route('admin.bookings.edit', $booking) }}" style="color:#30596C">Modifica prenotazione</a>.
                        @else
                            la pagina di modifica prenotazione.
                        @endif
                    </p>
                    <div style="display:flex;flex-wrap:wrap;gap:.5rem 1.5rem">
                        @if($booking->income_amount !== null)
                            <span style="display:flex;align-items:center;gap:.35rem;font-size:.875rem">
                                @if($booking->income_tax)
                                    <span style="color:#2e7d32;font-size:1rem">✓</span>
                                @else
                                    <span style="color:#9e9e9e;font-size:1rem">✗</span>
                                @endif
                                Ingresso ricevuto
                                <span style="font-size:.75rem;color:#6b7f89">(€&nbsp;{{ number_format((float)$booking->income_amount, 2, ',', '.') }})</span>
                            </span>
                        @endif
                        @if($booking->cleaning_amount !== null)
                            <span style="display:flex;align-items:center;gap:.35rem;font-size:.875rem">
                                @if($booking->cleaning_tax)
                                    <span style="color:#2e7d32;font-size:1rem">✓</span>
                                @else
                                    <span style="color:#9e9e9e;font-size:1rem">✗</span>
                                @endif
                                Pulizie
                                <span style="font-size:.75rem;color:#6b7f89">(€&nbsp;{{ number_format((float)$booking->cleaning_amount, 2, ',', '.') }})</span>
                            </span>
                        @endif
                        @if($booking->linen_amount !== null)
                            <span style="display:flex;align-items:center;gap:.35rem;font-size:.875rem">
                                @if($booking->linen_tax)
                                    <span style="color:#2e7d32;font-size:1rem">✓</span>
                                @else
                                    <span style="color:#9e9e9e;font-size:1rem">✗</span>
                                @endif
                                Biancheria
                                <span style="font-size:.75rem;color:#6b7f89">(€&nbsp;{{ number_format((float)$booking->linen_amount, 2, ',', '.') }})</span>
                            </span>
                        @endif
                        @if($booking->parking_amount !== null)
                            <span style="display:flex;align-items:center;gap:.35rem;font-size:.875rem">
                                @if($booking->parking_tax)
                                    <span style="color:#2e7d32;font-size:1rem">✓</span>
                                @else
                                    <span style="color:#9e9e9e;font-size:1rem">✗</span>
                                @endif
                                Posto auto
                                <span style="font-size:.75rem;color:#6b7f89">(€&nbsp;{{ number_format((float)$booking->parking_amount, 2, ',', '.') }})</span>
                            </span>
                        @endif
                    </div>
                </div>
            @endif
        @endif

    </div>

@endsection

@push('scripts')
<script>
(function () {
    document.querySelectorAll('.js-confirm-send-mail').forEach(function (form) {
        form.addEventListener('submit', function (e) {
            const message = form.dataset.confirmMessage;
            if (message && !window.confirm(message)) {
                e.preventDefault();
            }
        });
    });
})();
</script>
<script>
(function () {
    const btn = document.getElementById('btn-telegram-notify');
    if (!btn) return;

    const toast = document.getElementById('telegram-toast');

    function showToast(message, success) {
        toast.textContent = message;
        toast.style.display = 'block';
        toast.style.padding = '.6rem 1rem';
        toast.style.borderRadius = '6px';
        toast.style.fontSize = '.875rem';
        toast.style.background = success ? '#d1fae5' : '#fee2e2';
        toast.style.color = success ? '#065f46' : '#991b1b';
        toast.style.border = '1px solid ' + (success ? '#6ee7b7' : '#fca5a5');
        setTimeout(() => { toast.style.display = 'none'; }, 5000);
    }

    btn.addEventListener('click', function () {
        if (!window.confirm('Inviare la notifica Telegram della prenotazione a tutti i destinatari configurati?')) {
            return;
        }

        btn.disabled = true;

        fetch(btn.dataset.url, {
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                'Accept': 'application/json',
            },
        })
        .then(r => r.json())
        .then(data => {
            if (data.sent) {
                showToast('✓ Notifica Telegram inviata.', true);
                setTimeout(() => window.location.reload(), 700);
            } else if (data.reason === 'no_recipients') {
                showToast('Nessun destinatario configurato. Aggiungi un Telegram Chat ID negli utenti.', false);
            } else {
                showToast('Invio completato (controlla i log per dettagli).', true);
            }
        })
        .catch(() => {
            showToast('Errore di rete durante l\'invio.', false);
        })
        .finally(() => {
            btn.disabled = false;
        });
    });
})();
</script>
@endpush
