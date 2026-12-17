@extends('layouts.admin')

@section('title', 'Avvisi pagamenti')

@section('content')
    <div style="margin-bottom:1rem">
        <h1 style="font-size:1.1rem;font-weight:700">Avvisi pagamenti</h1>
        <p style="color:#6b7f89;font-size:.875rem;margin-top:.35rem">
            Le elaborazioni ancora aperte vengono segnalate dopo {{ $processingThreshold }} minuti. Gli avvisi non sostituiscono la verifica nel provider.
        </p>
    </div>

    @if (session('success'))
        <div class="a-card" role="status" style="border-left:4px solid #43866f;margin-bottom:1rem">{{ session('success') }}</div>
    @endif
    @if (session('error'))
        <div class="a-card" role="alert" style="border-left:4px solid #b45b55;margin-bottom:1rem">{{ session('error') }}</div>
    @endif

    <section class="a-card" style="margin-bottom:1rem">
        <h2 style="font-size:1rem;font-weight:700;margin-bottom:.75rem">Pagamenti da verificare</h2>
        @forelse ($processingAttempts as $attempt)
            @php($booking = $attempt->offer?->booking)
            <div style="padding:.65rem 0;border-top:1px solid #e8edef">
                <strong>Pagamento #{{ $attempt->id }}</strong>
                <span class="badge badge--unpaid">{{ $attempt->state }}</span>
                @if($booking)
                    — <a href="{{ route('admin.bookings.show', $booking) }}">Prenotazione #{{ $booking->id }}</a>
                @endif
                @if($attempt->offer?->revoked_at && ($attempt->offer->cancellation_snapshot['risk_remains'] ?? false))
                    <p style="margin:.35rem 0 0;color:#9a4f36">Pagamento ancora a rischio dopo la cancellazione: verificare e gestire manualmente un eventuale incasso.</p>
                @elseif($attempt->state === 'uncertain')
                    <p style="margin:.35rem 0 0;color:#6b7f89">L’esito del provider non è definitivo. Verificare prima di intervenire sulla prenotazione.</p>
                @else
                    <p style="margin:.35rem 0 0;color:#6b7f89">In elaborazione da {{ $attempt->processing_at?->diffForHumans() ?? $attempt->created_at?->diffForHumans() }}.</p>
                @endif
            </div>
        @empty
            <p style="color:#6b7f89;font-size:.875rem">Nessun pagamento in attesa oltre soglia o con esito incerto.</p>
        @endforelse
    </section>

    <section class="a-card" style="margin-bottom:1rem">
        <h2 style="font-size:1rem;font-weight:700;margin-bottom:.75rem">Conflitti di pagamento</h2>
        @forelse ($conflictedOffers as $offer)
            <div style="padding:.65rem 0;border-top:1px solid #e8edef">
                <strong>Offerta #{{ $offer->id }}</strong>
                @if($offer->booking)
                    — <a href="{{ route('admin.bookings.show', $offer->booking) }}">Prenotazione #{{ $offer->booking->id }}</a>
                @endif
                <span style="color:#6b7f89">Aggiornata {{ $offer->updated_at?->diffForHumans() }}</span>
                @if($offer->booking?->canceled_at)
                    <p style="margin:.35rem 0 0;color:#9a4f36">Verificare il pagamento tardivo e, se necessario, gestire manualmente il rimborso.</p>
                @else
                    <p style="margin:.35rem 0 0;color:#6b7f89">Verificare la disponibilità e lo stato del pagamento prima di confermare o rimborsare.</p>
                @endif
            </div>
        @empty
            <p style="color:#6b7f89;font-size:.875rem">Nessun conflitto di prenotazione aperto.</p>
        @endforelse
    </section>

    <section class="a-card" id="external-calendar-conflicts" style="margin-bottom:1rem">
        <h2 style="font-size:1rem;font-weight:700;margin-bottom:.75rem">Conflitti con calendari esterni</h2>
        <p style="color:#6b7f89;font-size:.875rem;margin-bottom:.75rem">
            Le sovrapposizioni richiedono una verifica manuale. Segnare un conflitto come risolto registra la decisione, ma non cancella prenotazioni né avvia rimborsi.
        </p>
        @forelse ($externalConflicts as $conflict)
            <div style="padding:.65rem 0;border-top:1px solid #e8edef">
                <strong>Conflitto #{{ $conflict->id }}</strong>
                <span class="badge badge--unpaid">{{ $conflict->provider?->key ?? 'Calendario rimosso' }}</span>
                @if($conflict->booking)
                    — <a href="{{ route('admin.bookings.show', $conflict->booking) }}">Prenotazione #{{ $conflict->booking->id }}</a>
                @elseif($conflict->offer)
                    — Offerta #{{ $conflict->offer->id }}
                @endif
                <p style="margin:.35rem 0;color:#6b7f89">
                    Evento {{ $conflict->external_event_uid }} · {{ $conflict->external_start_date->format('d/m/Y') }}–{{ $conflict->external_end_date->format('d/m/Y') }} · rilevato {{ $conflict->detected_at->diffForHumans() }}
                </p>
                <form method="POST" action="{{ route('admin.payment-alerts.external-conflicts.resolve', $conflict) }}">
                    @csrf
                    <label for="resolution-note-{{ $conflict->id }}" style="display:block;font-size:.85rem;margin-bottom:.3rem">Azione intrapresa / nota di risoluzione</label>
                    <textarea id="resolution-note-{{ $conflict->id }}" name="resolution_note" rows="2" minlength="5" maxlength="2000" required style="width:100%;margin-bottom:.5rem">{{ old('resolution_note') }}</textarea>
                    @error('resolution_note')
                        <span role="alert" style="display:block;color:#9a4f36;margin-bottom:.5rem">{{ $message }}</span>
                    @enderror
                    <button class="btn btn--outline btn--sm" type="submit">Segna come risolto</button>
                </form>
            </div>
        @empty
            <p style="color:#6b7f89;font-size:.875rem">Nessun conflitto con calendari esterni aperto.</p>
        @endforelse
    </section>

    <section class="a-card" style="margin-bottom:1rem">
        <h2 style="font-size:1rem;font-weight:700;margin-bottom:.75rem">Eventi e riconciliazioni bloccati</h2>
        @forelse ($inboxIssues as $event)
            @php($booking = $event->attempt?->offer?->booking)
            <div style="padding:.65rem 0;border-top:1px solid #e8edef">
                <strong>Evento #{{ $event->id }}</strong>
                <span class="badge badge--unpaid">{{ $event->state }}</span>
                @if($booking)
                    — <a href="{{ route('admin.bookings.show', $booking) }}">Prenotazione #{{ $booking->id }}</a>
                @endif
                <p style="margin:.35rem 0 0;color:#6b7f89">
                    {{ $event->last_error ? 'Codice: '.$event->last_error : 'Ricevuto '.$event->received_at?->diffForHumans() }}
                </p>
            </div>
        @empty
        @endforelse
        @foreach($reconciliationErrors as $attempt)
            @php($booking = $attempt->offer?->booking)
            <div style="padding:.65rem 0;border-top:1px solid #e8edef">
                <strong>Pagamento #{{ $attempt->id }}</strong>
                @if($booking)
                    — <a href="{{ route('admin.bookings.show', $booking) }}">Prenotazione #{{ $booking->id }}</a>
                @endif
                @if(data_get($attempt->provider_snapshot, 'reconciliation_error.code'))
                    <span style="color:#9a4f36">Riconciliazione: {{ data_get($attempt->provider_snapshot, 'reconciliation_error.code') }}</span>
                @endif
                @if(data_get($attempt->provider_snapshot, 'financial_reconciliation_error.code'))
                    <span style="color:#9a4f36">Sincronizzazione finanziaria: {{ data_get($attempt->provider_snapshot, 'financial_reconciliation_error.code') }}</span>
                @endif
            </div>
        @endforeach
        @if($inboxIssues->isEmpty() && $reconciliationErrors->isEmpty())
            <p style="color:#6b7f89;font-size:.875rem">Nessun evento o errore di riconciliazione da revisionare.</p>
        @endif
    </section>

    <section class="a-card" style="margin-bottom:1rem">
        <h2 style="font-size:1rem;font-weight:700;margin-bottom:.75rem">Rimborsi e contestazioni</h2>
        @forelse ($failedRefunds as $refund)
            @php($booking = $refund->attempt?->offer?->booking)
            <div style="padding:.65rem 0;border-top:1px solid #e8edef">
                Rimborso #{{ $refund->id }} non riuscito
                @if($booking)
                    — <a href="{{ route('admin.bookings.show', $booking) }}">Prenotazione #{{ $booking->id }}</a>
                @endif
            </div>
        @empty
            @if($openDisputes->isEmpty())
                <p style="color:#6b7f89;font-size:.875rem">Nessun rimborso non riuscito o contestazione aperta.</p>
            @endif
        @endforelse
        @foreach($openDisputes as $dispute)
            @php($booking = $dispute->attempt?->offer?->booking)
            <div style="padding:.65rem 0;border-top:1px solid #e8edef">
                Contestazione #{{ $dispute->id }} — {{ $dispute->state }}
                @if($booking)
                    — <a href="{{ route('admin.bookings.show', $booking) }}">Prenotazione #{{ $booking->id }}</a>
                @endif
            </div>
        @endforeach
    </section>

    <section class="a-card">
        <h2 style="font-size:1rem;font-weight:700;margin-bottom:.75rem">Consegne notifiche da controllare</h2>
        @forelse ($failedNotifications as $notification)
            <div style="padding:.65rem 0;border-top:1px solid #e8edef;display:flex;justify-content:space-between;align-items:flex-start;gap:1rem;flex-wrap:wrap">
                <div>
                    <strong>{{ $notification->notification_type }}</strong>
                    <span class="badge badge--unpaid">{{ $notification->state }}</span>
                    <div style="color:#6b7f89;font-size:.85rem">
                        {{ $notification->channel }} · {{ $notification->recipient ?: 'destinatario non configurato' }} · tentativi: {{ $notification->delivery_attempts }}
                    </div>
                    @if($notification->last_error)
                        <div style="color:#9a4f36;font-size:.85rem">Errore: {{ $notification->last_error }}</div>
                    @endif
                    @if($notification->booking)
                        <a href="{{ route('admin.bookings.show', $notification->booking) }}">Prenotazione #{{ $notification->booking->id }}</a>
                    @endif
                </div>
                @if($notification->state === 'failed')
                    <form method="POST" action="{{ route('admin.payment-alerts.retry', $notification) }}">
                        @csrf
                        <button class="btn btn--outline btn--sm" type="submit">Riprova consegna</button>
                    </form>
                @endif
            </div>
        @empty
            <p style="color:#6b7f89;font-size:.875rem">Nessuna consegna in errore o bloccata.</p>
        @endforelse
        <div style="margin-top:.75rem">{{ $failedNotifications->links() }}</div>
    </section>
@endsection
