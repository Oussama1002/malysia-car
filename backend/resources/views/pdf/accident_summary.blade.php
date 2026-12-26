@extends('pdf.layout')

{{--
    Dossier interne d'un sinistre : récap financier + historique (spec §10.3).
    Données préparées par App\Services\AccidentPdfService.
--}}
@php
    $d = fn ($v) => ($v === null || $v === '') ? '—' : $v;
    $mad = fn ($v) => number_format((float) $v, 2, ',', ' ').' MAD';
    $vehicleLabel = trim(($vehicle?->brand?->name ?? '').' '.($vehicle?->model?->name ?? ''));
    $decisions = ['pending' => 'En attente', 'approved' => 'Accepté', 'rejected' => 'Refusé', 'partial' => 'Partiel'];
@endphp

@section('content')
    <h1>Dossier sinistre</h1>
    <span class="badge">{{ $reference }}</span>
    <span class="muted" style="margin-left:6px">
        {{ $labels['status'][$accident->status] ?? $accident->status }}
        — {{ $labels['severity'][$accident->severity] ?? $d($accident->severity) }}
    </span>

    <h2>Identification</h2>
    <table>
        <tr><th style="width:30%">Véhicule</th><td>{{ $d($vehicle?->registration_number) }} @if($vehicleLabel)<span class="muted">— {{ $vehicleLabel }}</span>@endif</td></tr>
        <tr><th>Date / lieu</th><td>{{ optional($accident->accident_date)->format('d/m/Y') ?? '—' }} — {{ $d($accident->location) }}</td></tr>
        <tr><th>Conducteur</th><td>{{ $driver['name'] ?? '—' }}</td></tr>
        @if($customer)
            <tr><th>Locataire</th><td>{{ $customer['name'] }} ({{ $customer['type'] }})</td></tr>
        @endif
        @if($contract)
            <tr><th>Contrat</th><td>{{ $contract->contract_number ?? $contract->id }}</td></tr>
        @endif
        <tr><th>Responsabilité</th><td>{{ $labels['responsibility'][$accident->responsible_party] ?? $d($accident->responsible_party) }}</td></tr>
        @if($accident->third_party_name)
            <tr><th>Tiers</th><td>{{ $accident->third_party_name }} @if($accident->third_party_insurer)<span class="muted">— {{ $accident->third_party_insurer }}</span>@endif</td></tr>
        @endif
    </table>

    <h2>Assurance</h2>
    <table>
        <tr><th style="width:30%">Police</th><td>{{ $policy ? ($policy->insurer_name.' — n° '.$policy->policy_number) : '—' }}</td></tr>
        <tr><th>Dossier assureur</th><td>{{ $d($accident->insurance_claim_number) }}</td></tr>
        <tr><th>Déclaré à l'assureur</th><td>{{ optional($accident->declared_to_insurer_at)->format('d/m/Y') ?? '—' }}</td></tr>
        <tr><th>Expert missionné</th><td>{{ optional($accident->expert_appointed_at)->format('d/m/Y') ?? '—' }}</td></tr>
        <tr><th>Rapport d'expertise reçu</th><td>{{ optional($accident->expert_report_received_at)->format('d/m/Y') ?? '—' }}</td></tr>
        <tr><th>Décision assureur</th><td>{{ $decisions[$accident->insurer_decision] ?? $d($accident->insurer_decision) }}</td></tr>
    </table>

    <h2>Récapitulatif financier</h2>
    <table class="totals" style="width:70%">
        <tr><td>Coût estimé</td><td style="text-align:right">{{ $mad($finance['estimated']) }}</td></tr>
        <tr><td>Coût final</td><td style="text-align:right">{{ $mad($finance['final']) }}</td></tr>
        <tr><td>− Franchise d'assurance retenue</td><td style="text-align:right">{{ $mad($finance['deductibleWithheld']) }}</td></tr>
        <tr><td>− Indemnité assureur reçue</td><td style="text-align:right">{{ $mad($finance['reimbursementReceived']) }}</td></tr>
        <tr><td>− Recouvrement tiers encaissé (HT)</td><td style="text-align:right">{{ $mad($finance['thirdPartyRecoveryPaidHt']) }}</td></tr>
        <tr class="grand"><td>Coût net pour l'agence</td><td style="text-align:right">{{ $mad($finance['netCost']) }}</td></tr>
    </table>
    @if($contract)
        <p class="muted" style="margin-top:6px">
            Franchise d'assurance du contrat : encaissée {{ $mad($finance['cautionHeld']) }},
            retenue {{ $mad($finance['cautionWithheld']) }},
            disponible {{ $mad($finance['cautionAvailable']) }}.
        </p>
    @endif

    <h2>Pièces du dossier</h2>
    @if(count($documentCounts))
        <p>
            @foreach($documentCounts as $label => $count)
                {{ $label }} : {{ $count }}@if(! $loop->last) · @endif
            @endforeach
        </p>
    @else
        <p class="muted">Aucune pièce jointe.</p>
    @endif

    <h2>Historique</h2>
    <table>
        <thead>
            <tr><th style="width:18%">Date</th><th style="width:34%">Étape</th><th style="width:20%">Par</th><th>Note</th></tr>
        </thead>
        <tbody>
            @forelse($accident->history as $h)
                <tr>
                    <td>{{ optional($h->at)->format('d/m/Y H:i') ?? '—' }}</td>
                    <td>
                        @if($h->from_status){{ $labels['status'][$h->from_status] ?? $h->from_status }} → @endif
                        {{ $labels['status'][$h->to_status] ?? $h->to_status }}
                    </td>
                    <td>{{ $h->actor ? ($h->actor->name ?? $h->actor->email) : '—' }}</td>
                    <td>{{ $d($h->note) }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="muted">Aucun historique.</td></tr>
            @endforelse
        </tbody>
    </table>
@endsection
