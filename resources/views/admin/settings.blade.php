@extends('layouts.admin')

@section('title', 'Impostazioni')

@section('content')
    <div class="admin-settings-page">

        {{-- Quick links card --}}
        <div style="background:#f3f4f6;border-radius:8px;padding:1rem;margin-bottom:1.5rem;display:flex;gap:1rem;flex-wrap:wrap">
            <a href="{{ route('admin.account-security') }}" class="btn btn--outline">
                🔐 Cambia Password
            </a>
        </div>

        <div class="a-card" style="margin-bottom:1.5rem">
            <div class="a-card__title">Runtime PHP del sito</div>
            <dl style="display:grid;grid-template-columns:auto 1fr;gap:.4rem .75rem;font-size:.875rem;color:#4b6470;margin:.75rem 0 0">
                <dt>Versione</dt><dd>{{ $phpRuntime['version'] }}</dd>
                <dt>SAPI</dt><dd>{{ $phpRuntime['sapi'] }}</dd>
            </dl>
            <p style="font-size:.78rem;color:#6b7f89;margin:.75rem 0 0">
                Valori della richiesta web corrente; possono differire dal PHP usato da CLI e cron.
            </p>
        </div>

        {{-- Booking mode card --}}
        <div class="a-card">
            <div class="a-card__title">Modalità Prenotazione</div>

            <p style="font-size:.875rem;color:#6b7f89;margin-bottom:1.25rem">
                Scegli come i visitatori possono prenotare l'appartamento.
            </p>

            <form method="POST" action="{{ route('admin.settings.update') }}">
                @csrf
                @method('PUT')

                {{-- Mode selector --}}
                <div class="form-group">
                    <label style="display:flex;align-items:flex-start;gap:.75rem;padding:.85rem 1rem;border:2px solid {{ old('booking_mode', $bookingMode) === 'form' ? '#30596C' : '#dde3e8' }};border-radius:8px;cursor:pointer;margin-bottom:.75rem"
                           id="lbl-form">
                        <input type="radio" name="booking_mode" value="form"
                               {{ old('booking_mode', $bookingMode) === 'form' ? 'checked' : '' }}
                               style="margin-top:3px;accent-color:#30596C"
                               onchange="syncMode(this)">
                        <span>
                            <strong style="display:block;font-size:.9rem">Modulo di richiesta disponibilità</strong>
                            <span style="font-size:.8rem;color:#6b7f89">I visitatori compilano il form sul sito e ricevi una notifica email.</span>
                        </span>
                    </label>

                    <label style="display:flex;align-items:flex-start;gap:.75rem;padding:.85rem 1rem;border:2px solid {{ old('booking_mode', $bookingMode) === 'external' ? '#30596C' : '#dde3e8' }};border-radius:8px;cursor:pointer;margin-bottom:.75rem"
                           id="lbl-external">
                        <input type="radio" name="booking_mode" value="external"
                               {{ old('booking_mode', $bookingMode) === 'external' ? 'checked' : '' }}
                               style="margin-top:3px;accent-color:#30596C"
                               onchange="syncMode(this)">
                        <span>
                            <strong style="display:block;font-size:.9rem">Link esterno (Airbnb / Booking / Interhome)</strong>
                            <span style="font-size:.8rem;color:#6b7f89">I visitatori vengono indirizzati a una piattaforma esterna per prenotare.</span>
                        </span>
                    </label>

                    <label style="display:flex;align-items:flex-start;gap:.75rem;padding:.85rem 1rem;border:2px solid {{ old('booking_mode', $bookingMode) === 'direct' ? '#30596C' : '#dde3e8' }};border-radius:8px;cursor:{{ $directBookingModeReady ? 'pointer' : 'not-allowed' }}"
                           id="lbl-direct">
                        <input type="radio" name="booking_mode" value="direct"
                               {{ old('booking_mode', $bookingMode) === 'direct' ? 'checked' : '' }}
                               @disabled(! $directBookingModeReady)
                               style="margin-top:3px;accent-color:#30596C"
                               onchange="syncMode(this)">
                        <span>
                            <strong style="display:block;font-size:.9rem">Prenotazione diretta con Stripe</strong>
                            <span style="font-size:.8rem;color:#6b7f89">
                                {{ $directBookingModeReady ? 'I visitatori pagano online e la prenotazione viene confermata dopo la verifica del pagamento.' : 'Disponibile solo con Stripe attivo e configurazione server pronta.' }}
                            </span>
                        </span>
                    </label>
                </div>

                {{-- External URL field (shown only when mode = external) --}}
                <div id="external-url-group" class="form-group"
                     style="{{ old('booking_mode', $bookingMode) === 'external' ? '' : 'display:none' }}">
                    <label class="form-label" for="booking_external_url">URL della piattaforma esterna</label>
                    <input type="url" id="booking_external_url" name="booking_external_url"
                           class="form-input {{ $errors->has('booking_external_url') ? 'is-invalid' : '' }}"
                           value="{{ old('booking_external_url', $bookingExternalUrl) }}"
                           placeholder="https://www.airbnb.it/rooms/..." maxlength="500">
                    @error('booking_external_url')
                        <div class="form-error">{{ $message }}</div>
                    @enderror
                    <div style="font-size:.78rem;color:#6b7f89;margin-top:.35rem">
                        Incolla il link diretto all'annuncio su Airbnb, Booking.com, Interhome o altro.
                    </div>
                </div>

                @error('booking_mode')
                    <div class="form-error" style="margin-bottom:.75rem">{{ $message }}</div>
                @enderror

                <button type="submit" class="btn btn--primary">Salva impostazioni</button>
            </form>
        </div>

        {{-- Stripe payment policy card --}}
        <div class="a-card settings-payment-policy" style="margin-top:1.5rem">
            <div class="a-card__title">Pagamenti Stripe</div>

            <p style="font-size:.875rem;color:#6b7f89;margin-bottom:1rem">
                I pagamenti sono disattivati per impostazione predefinita. Le chiavi Stripe non vengono salvate né mostrate qui:
                configurale nell'ambiente del server.
            </p>

            <p style="font-size:.85rem;margin-bottom:1rem" role="status">
                Configurazione base:
                <strong>{{ $stripeCredentialsReady ? 'chiavi e HTTPS presenti' : 'non pronta: verifica chiavi, webhook e HTTPS' }}</strong>
            </p>

            <form method="POST" action="{{ route('admin.settings.payments.update') }}">
                @csrf
                @method('PUT')

                <label style="display:flex;align-items:flex-start;gap:.65rem;margin-bottom:1rem">
                    <input type="hidden" name="stripe_enabled" value="0">
                    <input type="checkbox" name="stripe_enabled" value="1"
                           {{ (bool) old('stripe_enabled', $paymentSettings['enabled']) ? 'checked' : '' }}>
                    <span>
                        <strong>Abilita pagamenti Stripe</strong>
                        <span style="display:block;font-size:.8rem;color:#6b7f89">
                            L'attivazione è esplicita e richiede credenziali coerenti e URL HTTPS.
                        </span>
                    </span>
                </label>
                @error('stripe_enabled')
                    <div class="form-error" style="margin-bottom:.75rem">{{ $message }}</div>
                @enderror

                <div class="form-group">
                    <label class="form-label" for="stripe_approved_payment_period_hours">Periodo indicativo di pagamento (ore)</label>
                    <input type="number" id="stripe_approved_payment_period_hours" name="stripe_approved_payment_period_hours"
                           class="form-input" min="1" max="720" step="1"
                           value="{{ old('stripe_approved_payment_period_hours', $paymentSettings['approved_payment_period_hours']) }}">
                    @error('stripe_approved_payment_period_hours')
                        <div class="form-error">{{ $message }}</div>
                    @enderror
                    <div style="font-size:.78rem;color:#6b7f89;margin-top:.35rem">
                        È solo un'indicazione: il link e il blocco restano validi finché il proprietario non interviene.
                        Non annulla automaticamente la prenotazione.
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="stripe_direct_hold_minutes">Blocco temporaneo per checkout diretto (minuti)</label>
                    <input type="number" id="stripe_direct_hold_minutes" name="stripe_direct_hold_minutes"
                           class="form-input" min="30" max="1440" step="1"
                           value="{{ old('stripe_direct_hold_minutes', $paymentSettings['direct_hold_minutes']) }}">
                    @error('stripe_direct_hold_minutes')
                        <div class="form-error">{{ $message }}</div>
                    @enderror
                </div>

                <div class="form-group">
                    <label class="form-label" for="stripe_processing_alert_minutes">Avviso pagamento in elaborazione dopo (minuti)</label>
                    <input type="number" id="stripe_processing_alert_minutes" name="stripe_processing_alert_minutes"
                           class="form-input" min="1" max="1440" step="1"
                           value="{{ old('stripe_processing_alert_minutes', $paymentSettings['processing_alert_minutes']) }}">
                    @error('stripe_processing_alert_minutes')
                        <div class="form-error">{{ $message }}</div>
                    @enderror
                </div>

                <div class="form-group">
                    <label class="form-label" for="stripe_free_cancellation_days">Giorni di cancellazione gratuita</label>
                    <input type="number" id="stripe_free_cancellation_days" name="stripe_free_cancellation_days"
                           class="form-input" min="0" max="365" step="1"
                           value="{{ old('stripe_free_cancellation_days', $paymentSettings['free_cancellation_days']) }}">
                    @error('stripe_free_cancellation_days')
                        <div class="form-error">{{ $message }}</div>
                    @enderror
                </div>

                <button type="submit" class="btn btn--primary">Salva impostazioni pagamenti</button>
            </form>
        </div>

        {{-- Fiscalità e prezzi card --}}
        <div class="a-card" style="margin-top:1.5rem">
            <div class="a-card__title">Fiscalità e prezzi</div>

            <p style="font-size:.875rem;color:#6b7f89;margin-bottom:1.25rem">
                Aliquota fiscale sui costi accessori, commissioni dei portali e sconti soggiorno
                applicati al prezzo reale delle prenotazioni dirette.
            </p>

            <form method="POST" action="{{ route('admin.settings.pricing.update') }}">
                @csrf
                @method('PUT')

                <div class="form-group">
                    <label class="form-label" for="pricing_tax_rate">Aliquota fiscale (%)</label>
                    <input type="number" id="pricing_tax_rate" name="pricing_tax_rate" class="form-input"
                           min="0" max="100" step="0.01"
                           value="{{ old('pricing_tax_rate', $pricingSettings['tax_rate'] * 100) }}">
                    @error('pricing_tax_rate')
                        <div class="form-error">{{ $message }}</div>
                    @enderror
                </div>

                <div class="form-group">
                    <label class="form-label">Costi soggetti a maggiorazione fiscale</label>
                    @php($grossUpItems = old('pricing_tax_gross_up_items', $pricingSettings['tax_gross_up_items']))
                    <label style="display:flex;align-items:center;gap:.5rem;font-size:.9rem;margin-bottom:.35rem">
                        <input type="checkbox" name="pricing_tax_gross_up_items[]" value="cleaning" {{ in_array('cleaning', $grossUpItems, true) ? 'checked' : '' }}>
                        Pulizie
                    </label>
                    <label style="display:flex;align-items:center;gap:.5rem;font-size:.9rem;margin-bottom:.35rem">
                        <input type="checkbox" name="pricing_tax_gross_up_items[]" value="linen" {{ in_array('linen', $grossUpItems, true) ? 'checked' : '' }}>
                        Biancheria
                    </label>
                    <label style="display:flex;align-items:center;gap:.5rem;font-size:.9rem">
                        <input type="checkbox" name="pricing_tax_gross_up_items[]" value="parking" {{ in_array('parking', $grossUpItems, true) ? 'checked' : '' }}>
                        Parcheggio
                    </label>
                    <div style="font-size:.78rem;color:#6b7f89;margin-top:.35rem">
                        Il parcheggio è pagato in loco in contanti: questa casella non ha ancora effetto sul totale.
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label">Commissioni portali (%)</label>
                    <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:.75rem">
                        <div>
                            <label class="form-label" for="pricing_commission_airbnb" style="font-size:.8rem">Airbnb</label>
                            <input type="number" id="pricing_commission_airbnb" name="pricing_commission_airbnb" class="form-input"
                                   min="0" max="100" step="0.01"
                                   value="{{ old('pricing_commission_airbnb', $pricingSettings['commission_airbnb'] * 100) }}">
                        </div>
                        <div>
                            <label class="form-label" for="pricing_commission_booking" style="font-size:.8rem">Booking.com</label>
                            <input type="number" id="pricing_commission_booking" name="pricing_commission_booking" class="form-input"
                                   min="0" max="100" step="0.01"
                                   value="{{ old('pricing_commission_booking', $pricingSettings['commission_booking'] * 100) }}">
                        </div>
                        <div>
                            <label class="form-label" for="pricing_commission_hometogo" style="font-size:.8rem">HomeToGo</label>
                            <input type="number" id="pricing_commission_hometogo" name="pricing_commission_hometogo" class="form-input"
                                   min="0" max="100" step="0.01"
                                   value="{{ old('pricing_commission_hometogo', $pricingSettings['commission_hometogo'] * 100) }}">
                        </div>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label">Sconto soggiorno (%)</label>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:.75rem">
                        <div>
                            <label class="form-label" for="pricing_weekly_discount_percent" style="font-size:.8rem">Settimanale (7+ notti)</label>
                            <input type="number" id="pricing_weekly_discount_percent" name="pricing_weekly_discount_percent" class="form-input"
                                   min="0" max="100" step="0.01"
                                   value="{{ old('pricing_weekly_discount_percent', $pricingSettings['weekly_discount_percent'] * 100) }}">
                        </div>
                        <div>
                            <label class="form-label" for="pricing_monthly_discount_percent" style="font-size:.8rem">Mensile (28+ notti)</label>
                            <input type="number" id="pricing_monthly_discount_percent" name="pricing_monthly_discount_percent" class="form-input"
                                   min="0" max="100" step="0.01"
                                   value="{{ old('pricing_monthly_discount_percent', $pricingSettings['monthly_discount_percent'] * 100) }}">
                        </div>
                    </div>
                    <div style="font-size:.78rem;color:#6b7f89;margin-top:.35rem">
                        Lo sconto mensile sostituisce, non si somma, a quello settimanale.
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label">Costi fissi per soggiorno</label>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:.75rem">
                        <div>
                            <label class="form-label" for="pricing_cleaning_fee" style="font-size:.8rem">Pulizie (€/soggiorno)</label>
                            <input type="number" id="pricing_cleaning_fee" name="pricing_cleaning_fee" class="form-input"
                                   min="0" step="1"
                                   value="{{ old('pricing_cleaning_fee', $pricingSettings['cleaning_fee']) }}">
                            @error('pricing_cleaning_fee')
                                <div class="form-error">{{ $message }}</div>
                            @enderror
                        </div>
                        <div>
                            <label class="form-label" for="pricing_linen_fee_per_person" style="font-size:.8rem">Biancheria (€/ospite)</label>
                            <input type="number" id="pricing_linen_fee_per_person" name="pricing_linen_fee_per_person" class="form-input"
                                   min="0" step="1"
                                   value="{{ old('pricing_linen_fee_per_person', $pricingSettings['linen_fee_per_person']) }}">
                            @error('pricing_linen_fee_per_person')
                                <div class="form-error">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>
                    <div style="font-size:.78rem;color:#6b7f89;margin-top:.35rem">
                        Usati nel prezzo del sito diretto. Per i portali usa le impostazioni OTA qui sotto.
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="pricing_min_nights">Soggiorno minimo (notti)</label>
                    <input type="number" id="pricing_min_nights" name="pricing_min_nights" class="form-input" style="max-width:160px"
                           min="1" step="1"
                           value="{{ old('pricing_min_nights', $pricingSettings['min_nights']) }}">
                    @error('pricing_min_nights')
                        <div class="form-error">{{ $message }}</div>
                    @enderror
                    <div style="font-size:.78rem;color:#6b7f89;margin-top:.35rem">
                        Attenzione: cambia anche la durata minima prenotabile sul sito diretto (form di prenotazione),
                        non solo il calcolo della tabella prezzi portali.
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label">Impostazioni prezzi portali</label>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:.75rem">
                        <div>
                            <label class="form-label" for="pricing_portal_cleaning_fee" style="font-size:.8rem">Pulizie portali (€/soggiorno)</label>
                            <input type="number" id="pricing_portal_cleaning_fee" name="pricing_portal_cleaning_fee" class="form-input"
                                   min="0" step="1"
                                   value="{{ old('pricing_portal_cleaning_fee', $pricingSettings['portal_cleaning_fee']) }}">
                            @error('pricing_portal_cleaning_fee')
                                <div class="form-error">{{ $message }}</div>
                            @enderror
                        </div>
                        <div>
                            <label class="form-label" for="pricing_portal_amortization_nights" style="font-size:.8rem">Ammortamento costi (notti)</label>
                            <input type="number" id="pricing_portal_amortization_nights" name="pricing_portal_amortization_nights" class="form-input"
                                   min="1" step="1"
                                   value="{{ old('pricing_portal_amortization_nights', $pricingSettings['portal_amortization_nights']) }}">
                            @error('pricing_portal_amortization_nights')
                                <div class="form-error">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>
                    <div style="font-size:.78rem;color:#6b7f89;margin-top:.35rem">
                        Valori usati solo per i prezzi OTA. Non modificano il prezzo diretto né il soggiorno minimo del sito.
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="pricing_extra_guest_fee">Supplemento ospite extra (portali)</label>
                    <input type="number" id="pricing_extra_guest_fee" name="pricing_extra_guest_fee" class="form-input" style="max-width:160px"
                           min="0" step="1"
                           value="{{ old('pricing_extra_guest_fee', $pricingSettings['extra_guest_fee']) }}">
                    @error('pricing_extra_guest_fee')
                        <div class="form-error">{{ $message }}</div>
                    @enderror
                    <div style="font-size:.78rem;color:#6b7f89;margin-top:.35rem">
                        €/notte/ospite dal 3° ospite in poi, applicato identicamente su Airbnb, Booking.com e HomeToGo.
                        Vedi la <a href="{{ route('admin.pricing.portal-prices') }}" style="color:var(--admin-accent)">tabella prezzi portali</a> per la legenda completa.
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="pricing_portal_extra_margin_percent">Margine extra prezzi portali (%)</label>
                    <input type="number" id="pricing_portal_extra_margin_percent" name="pricing_portal_extra_margin_percent" class="form-input" style="max-width:160px"
                           min="0" max="100" step="0.01"
                           value="{{ old('pricing_portal_extra_margin_percent', $pricingSettings['portal_extra_margin_percent'] * 100) }}">
                    @error('pricing_portal_extra_margin_percent')
                        <div class="form-error">{{ $message }}</div>
                    @enderror
                    <div style="font-size:.78rem;color:#6b7f89;margin-top:.35rem">
                        Maggiorazione commerciale (non fiscale) applicata sopra il calcolo a commissione, per allargare
                        il distacco tra prezzo portali e prezzo diretto anche a 1-2 ospiti. Non modifica le pulizie
                        né il supplemento ospite extra, che restano gli importi flat da copiare tali e quali sui portali.
                    </div>
                </div>

                <button type="submit" class="btn btn--primary">Salva fiscalità e prezzi</button>
            </form>
        </div>

        <div style="margin-top:1.5rem">
            <h2 style="font-size:1.1rem;margin:0 0 .75rem">Calendari esterni</h2>

            <div class="a-card" style="margin-bottom:1rem">
                <div class="a-card__title">Feed del sito da copiare nei portali</div>
                <p style="font-size:.875rem;color:#6b7f89;margin:.5rem 0 1rem">
                    Inserisci questo URL nei calendari iCal di Airbnb, Booking.com, HomeToGo o Google Calendar per comunicare le indisponibilita del sito.
                </p>
                <div style="display:flex;gap:.5rem;align-items:stretch">
                    <input id="calendar-export-url" type="text" class="form-input" value="{{ $calendarExportUrl }}" readonly style="flex:1;min-width:0">
                    <button type="button" class="btn btn--outline" onclick="copyCalendarExportUrl(this)">Copia</button>
                </div>
                <div id="calendar-export-copy-status" style="font-size:.78rem;color:#287a4d;margin-top:.4rem" role="status" aria-live="polite"></div>
            </div>

            @foreach($calendarProviders as $provider)
                @php($providerName = config("apartment.calendar.providers.{$provider->key}", $provider->key))
                <div class="a-card" style="margin-bottom:1rem">
                    <div style="display:flex;justify-content:space-between;gap:1rem;align-items:start;margin-bottom:1rem">
                        <div>
                            <div class="a-card__title">{{ $providerName }}</div>
                            <div style="font-size:.8rem;color:#6b7f89;margin-top:.25rem">
                                Stato: <strong>{{ $provider->sync_status === 'never_synced' ? 'Mai sincronizzato' : ucfirst($provider->sync_status) }}</strong>
                            </div>
                        </div>
                        <form method="POST" action="{{ route('admin.settings.calendar-providers.sync', $provider) }}">
                            @csrf
                            <button type="submit" class="btn btn--outline" {{ ! $provider->enabled || ! $provider->url ? 'disabled' : '' }}>Sincronizza</button>
                        </form>
                    </div>

                    <form method="POST" action="{{ route('admin.settings.calendar-providers.update', $provider) }}">
                        @csrf
                        @method('PUT')
                        <div class="form-group">
                            <label class="form-label" for="calendar-url-{{ $provider->id }}">URL iCalendar</label>
                            <input type="url" id="calendar-url-{{ $provider->id }}" name="url" class="form-input" value="{{ old('url', $provider->url) }}" placeholder="https://.../calendar.ics" maxlength="500">
                            @error('url')
                                <div class="form-error">{{ $message }}</div>
                            @enderror
                        </div>
                        <label style="display:flex;align-items:center;gap:.5rem;font-size:.9rem;margin-bottom:1rem">
                            <input type="hidden" name="enabled" value="0">
                            <input type="checkbox" name="enabled" value="1" {{ old('url') === null ? ($provider->enabled ? 'checked' : '') : (old('enabled') ? 'checked' : '') }}>
                            Attivo per sincronizzazione e disponibilità
                        </label>
                        <button type="submit" class="btn btn--primary">Salva calendario</button>
                    </form>

                    <dl style="display:grid;grid-template-columns:auto 1fr;gap:.4rem .75rem;font-size:.8rem;color:#4b6470;margin:1rem 0 0">
                        <dt>Ultimo tentativo</dt><dd>{{ $provider->last_sync_attempt_at?->format('d/m/Y H:i') ?? 'Mai' }}</dd>
                        <dt>Ultimo successo</dt><dd>{{ $provider->last_successful_sync_at?->format('d/m/Y H:i') ?? 'Mai' }}</dd>
                        <dt>Eventi importati</dt><dd>{{ $provider->imported_event_count }}</dd>
                        @if($provider->latest_error)
                            <dt>Errore</dt><dd style="color:#b42318">{{ $provider->latest_error }}</dd>
                        @endif
                    </dl>
                </div>
            @endforeach
        </div>

    </div>

    <script>
        function syncMode(radio) {
            const isExternal = radio.value === 'external';
            document.getElementById('external-url-group').style.display = isExternal ? '' : 'none';
            for (const mode of ['form', 'external', 'direct']) {
                document.getElementById(`lbl-${mode}`).style.borderColor = radio.value === mode ? '#30596C' : '#dde3e8';
            }
        }

        function copyCalendarExportUrl(button) {
            const input = document.getElementById('calendar-export-url');
            const status = document.getElementById('calendar-export-copy-status');

            navigator.clipboard.writeText(input.value).then(() => {
                status.textContent = 'URL copiato.';
                button.textContent = 'Copiato';
                setTimeout(() => { button.textContent = 'Copia'; }, 1500);
            }).catch(() => {
                input.select();
                status.textContent = 'Seleziona e copia l\'URL manualmente.';
            });
        }
    </script>
@endsection
