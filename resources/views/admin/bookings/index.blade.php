@extends('layouts.admin')

@section('title', 'Prenotazioni')

@section('content')
    <div class="page-header-row" style="display:flex;justify-content:space-between;align-items:flex-start;gap:.75rem;flex-wrap:wrap;margin-bottom:1rem">
        <div>
            <h1 style="font-size:1.1rem;font-weight:700">Prenotazioni</h1>
            @if(auth()->user()->hasPermission('manage_bookings'))
                <a href="{{ route('admin.guest-reporting.index') }}" class="btn btn--outline btn--sm" style="margin-top:.5rem">Storico segnalazioni ospiti</a>
            @endif
        </div>
        <div style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap">
            @if(auth()->user()->hasPermission('import_pdf'))
                <a href="{{ route('admin.bookings.import-pdf') }}" class="btn btn--outline">Import PDF</a>
            @endif
            @if(auth()->user()->hasPermission('manage_bookings'))
                <a href="{{ route('admin.bookings.create') }}" class="btn btn--primary">+ Nuova prenotazione</a>
            @endif
        </div>
    </div>

    <div class="a-card">
        @if ($items->isEmpty())
            <p style="color:#6b7f89;font-size:.875rem">Nessuna prenotazione registrata.</p>
        @else
            <div class="a-table-wrap">
            <table class="a-table a-table--responsive-cards">
                <thead>
                    <tr>
                        <th>Ospite / Tipo</th>
                        <th>Stato</th>
                        <th>Check-in</th>
                        <th>Check-out</th>
                        <th>Notti</th>
                        <th>Ospiti</th>
                        <th>Origine</th>
                        <th>Pulizie</th>
                        <th>Biancheria</th>
                        <th>Posto auto</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @php $today = \Carbon\Carbon::today(); @endphp
                    @foreach ($items as $item)
                        @if ($item->_type === 'booking')
                            @php
                                $isToday = !$item->isCanceled() && $item->checkin->lte($today) && $item->checkout->gt($today);
                                $isPast  = $item->checkout->lte($today);
                            @endphp
                            <tr class="{{ $isToday ? 'row--today' : ($isPast ? 'row--past' : '') }}" @if($item->isCanceled()) style="opacity:.72" @endif>
                                <td data-label="Ospite / Tipo">
                                    <a href="{{ route('admin.bookings.show', $item) }}"
                                       style="color:#30596C;font-weight:600;text-decoration:none">
                                        {{ $item->person->full_name }}
                                    </a>
                                </td>
                                <td data-label="Stato">
                                    @if($item->isCanceled())
                                        <span class="badge badge--canceled">cancellata</span>
                                    @else
                                        <span class="badge badge--booked">attiva</span>
                                    @endif
                                </td>
                                <td data-label="Check-in">{{ $item->checkin->format('d/m/Y') }}</td>
                                <td data-label="Check-out">{{ $item->checkout->format('d/m/Y') }}</td>
                                <td data-label="Notti">{{ $item->nights }}</td>
                                <td data-label="Ospiti">
                                    {{ $item->total_guests }}
                                    @if (($item->babies ?? 0) > 0)
                                        <span title="{{ $item->babies }} neonato/i" aria-label="{{ $item->babies }} neonato/i" style="font-size:.85em">👶</span>
                                    @endif
                                    @if ($item->pets > 0)
                                        <span title="{{ $item->pets }} animale/i" aria-label="{{ $item->pets }} animale/i" style="font-size:.85em">🐾</span>
                                    @endif
                                </td>
                                <td data-label="Origine"><span class="badge badge--{{ $item->source }}">{{ $item->source }}</span></td>
                                <td data-label="Pulizie">
                                    @if($item->cleaning_amount)
                                        <span class="badge badge--{{ $item->cleaning_paid ? 'paid' : 'unpaid' }}"
                                              title="{{ $item->cleaning_paid ? 'Pagate' : 'Da pagare' }}">
                                            € {{ number_format($item->cleaning_amount, 2, ',', '.') }}
                                        </span>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td data-label="Biancheria">
                                    @if($item->linen_amount)
                                        <span class="badge badge--{{ $item->linen_paid ? 'paid' : 'unpaid' }}"
                                              title="{{ $item->linen_paid ? 'Pagata' : 'Da pagare' }}">
                                            € {{ number_format($item->linen_amount, 2, ',', '.') }}
                                        </span>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td data-label="Posto auto">
                                    @if($item->parking_amount)
                                        <span class="badge badge--{{ $item->parking_paid ? 'paid' : 'unpaid' }}"
                                              title="{{ $item->parking_paid ? 'Incassato' : 'Da incassare' }}">
                                            € {{ number_format($item->parking_amount, 2, ',', '.') }}
                                        </span>
                                    @else
                                        &mdash;
                                    @endif
                                </td>
                                <td data-label="Azioni">
                                    <a href="{{ route('admin.bookings.show', $item) }}" class="btn btn--outline btn--sm">Vedi</a>
                                </td>
                            </tr>
                        @else
                            {{-- Personal block (owner/maintenance) --}}
                            @php
                                $isToday = $item->start_date->lte($today) && $item->end_date->gt($today);
                                $isPast  = $item->end_date->lte($today);
                            @endphp
                            <tr class="{{ $isToday ? 'row--today' : ($isPast ? 'row--past' : '') }}">
                                <td data-label="Ospite / Tipo" style="color:#6b7f89">
                                    <strong>{{ $item->reason === 'pending_payment' ? 'Pagamento in attesa' : ucfirst($item->reason) }}</strong>
                                    @if ($item->notes)
                                        <div style="font-size:.85rem;color:#999">{{ $item->notes }}</div>
                                    @endif
                                </td>
                                <td data-label="Stato">
                                    <span class="badge badge--{{ $item->reason === 'owner' ? 'owner' : ($item->reason === 'pending_payment' ? 'payment-pending' : 'maintenance') }}">
                                        {{ $item->reason === 'owner' ? 'Proprietario' : ($item->reason === 'pending_payment' ? 'Pagamento in attesa' : 'Chiusa') }}
                                    </span>
                                </td>
                                <td data-label="Check-in">{{ $item->start_date->format('d/m/Y') }}</td>
                                <td data-label="Check-out">{{ $item->end_date->format('d/m/Y') }}</td>
                                <td data-label="Notti">{{ $item->start_date->diffInDays($item->end_date) }}</td>
                                <td data-label="Ospiti">—</td>
                                <td data-label="Origine">—</td>
                                <td data-label="Pulizie">—</td>
                                <td data-label="Biancheria">—</td>
                                <td data-label="Posto auto">—</td>
                                <td data-label="Azioni">
                                    <a href="{{ route('admin.bookings.show-block', $item) }}" class="btn btn--outline btn--sm">Vedi</a>
                                </td>
                            </tr>
                        @endif
                    @endforeach
                </tbody>
            </table>
            </div>{{-- /a-table-wrap --}}

            <div class="pagination-wrap">
                {{ $items->links() }}
            </div>
            <div style="margin-top:.75rem;font-size:.75rem;color:#6b7f89;display:flex;gap:1rem;align-items:center;flex-wrap:wrap">
                <strong style="color:#444">Legenda:</strong>
                <span class="badge badge--paid">€ X,XX</span> pagato / incassato
                <span class="badge badge--unpaid">€ X,XX</span> da pagare / da incassare
            </div>
        @endif
    </div>
@endsection
