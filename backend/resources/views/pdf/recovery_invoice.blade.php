@extends('pdf.layout')

{{--
    Facture de recouvrement au tiers responsable d'un sinistre
    (invoice_kind = recovery_third_party). Pas de client : le destinataire
    est le tiers, recopié sur la ligne de facture (metadata.third_party)
    au moment de l'émission par AccidentFinanceService.
--}}
@php
    $mad = fn ($v) => number_format((float) $v, 2, ',', ' ').' MAD';
    $firstLine = collect($lines ?? [])->first();
    $meta = is_array($firstLine?->metadata ?? null) ? $firstLine->metadata : [];
    $tp = $meta['third_party'] ?? [];
    $accident = $accident ?? null;
@endphp

@section('content')
    <h1>Facture de recouvrement {{ $invoice->invoice_number ?? $invoice->id }}</h1>
    <span class="badge">SINISTRE{{ $accident ? ' #'.$accident->id : '' }}</span>

    <table style="margin-top:8px">
        <tr>
            <th style="width:30%">Émetteur</th>
            <td>{{ $company->name ?? 'DriveFlow' }}</td>
        </tr>
        <tr>
            <th>Tiers responsable</th>
            <td>
                {{ $tp['name'] ?? '—' }}
                @if(!empty($tp['cin']))<br><span class="muted">CIN : {{ $tp['cin'] }}</span>@endif
                @if(!empty($tp['license_plate']))<br><span class="muted">Véhicule : {{ $tp['license_plate'] }}</span>@endif
            </td>
        </tr>
        <tr>
            <th>Assureur du tiers</th>
            <td>
                {{ $tp['insurer'] ?? '—' }}
                @if(!empty($tp['policy_number']))<br><span class="muted">Police n° {{ $tp['policy_number'] }}</span>@endif
            </td>
        </tr>
        @if($accident)
            <tr>
                <th>Sinistre</th>
                <td>
                    Survenu le {{ optional($accident->accident_date)->format('d/m/Y') ?? '—' }}
                    — véhicule {{ $accident->vehicle?->registration_number ?? '—' }}
                    @if($accident->location)<br><span class="muted">{{ $accident->location }}</span>@endif
                </td>
            </tr>
        @endif
        <tr>
            <th>Date d'émission</th>
            <td>{{ optional($invoice->issue_date)->format('d/m/Y') ?? '—' }}</td>
        </tr>
        <tr>
            <th>Date d'échéance</th>
            <td>{{ optional($invoice->due_date)->format('d/m/Y') ?? '—' }}</td>
        </tr>
    </table>

    <h2>Détail</h2>
    <table>
        <thead>
            <tr>
                <th>Désignation</th>
                <th style="width:10%">Qté</th>
                <th style="width:18%">PU HT</th>
                <th style="width:10%">TVA</th>
                <th style="width:18%">Total TTC</th>
            </tr>
        </thead>
        <tbody>
            @foreach(($lines ?? []) as $line)
                <tr>
                    <td>{{ $line->description }}</td>
                    <td>{{ number_format((float) $line->quantity, 2, ',', ' ') }}</td>
                    <td>{{ $mad($line->unit_price) }}</td>
                    <td>{{ number_format((float) $line->tax_rate, 1, ',', ' ') }} %</td>
                    <td>{{ $mad($line->line_total) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="totals" style="margin-top:14px; width:50%; float:right">
        <tr><td>Total HT</td><td style="text-align:right">{{ $mad($invoice->subtotal_amount) }}</td></tr>
        <tr><td>TVA</td><td style="text-align:right">{{ $mad($invoice->tax_amount) }}</td></tr>
        <tr class="grand"><td>Total TTC</td><td style="text-align:right">{{ $mad($invoice->total_amount) }}</td></tr>
        @if((float) $invoice->amount_paid > 0)
            <tr><td>Déjà réglé</td><td style="text-align:right">{{ $mad($invoice->amount_paid) }}</td></tr>
            <tr class="grand"><td>Reste dû</td><td style="text-align:right">{{ $mad($invoice->amount_due) }}</td></tr>
        @endif
    </table>

    <div style="clear:both"></div>

    <h2>Objet</h2>
    <p class="muted">
        La présente facture porte sur le remboursement des frais de réparation du véhicule
        endommagé lors du sinistre ci-dessus, dont la responsabilité incombe au tiers désigné.
        Règlement attendu avant la date d'échéance.
    </p>

    @if(!empty($legalFooter))
        <p class="muted" style="margin-top:10px; border-top:1px solid #ddd; padding-top:8px; white-space:pre-line">
            {{ $legalFooter }}
        </p>
    @endif
@endsection
