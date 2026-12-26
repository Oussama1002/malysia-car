@extends('pdf.layout')

{{--
    Déclaration de sinistre à transmettre à l'assureur (spec §10.1).
    Données préparées par App\Services\AccidentPdfService.
--}}
@php
    $d = fn ($v) => ($v === null || $v === '') ? '—' : $v;
    $vehicleLabel = trim(($vehicle?->brand?->name ?? '').' '.($vehicle?->model?->name ?? ''));
@endphp

@section('content')
    <h1>Déclaration de sinistre</h1>
    <span class="badge">{{ $reference }}</span>
    <span class="muted" style="margin-left:6px">
        Statut : {{ $labels['status'][$accident->status] ?? $accident->status }}
        — Gravité : {{ $labels['severity'][$accident->severity] ?? $d($accident->severity) }}
    </span>

    <h2>Déclarant</h2>
    <table>
        <tr><th style="width:30%">Agence</th><td>{{ $d($company['name']) }}</td></tr>
        @if($company['ice'] || $company['rc'])
            <tr><th>ICE / RC</th><td>{{ $d($company['ice']) }} / {{ $d($company['rc']) }}</td></tr>
        @endif
        <tr><th>Date de la déclaration</th><td>{{ now()->format('d/m/Y') }}</td></tr>
    </table>

    <h2>Véhicule assuré</h2>
    <table>
        <tr><th style="width:30%">Immatriculation</th><td>{{ $d($vehicle?->registration_number) }}</td></tr>
        <tr><th>Marque / modèle</th><td>{{ $d($vehicleLabel) }}</td></tr>
        <tr><th>N° de châssis (VIN)</th><td>{{ $d($vehicle?->vin ?: $vehicle?->chassis_number) }}</td></tr>
        <tr>
            <th>Police d'assurance</th>
            <td>
                @if($policy)
                    {{ $d($policy->insurer_name) }} — police n° {{ $d($policy->policy_number) }}
                    <br><span class="muted">
                        Validité : {{ optional($policy->start_date)->format('d/m/Y') ?? '—' }}
                        au {{ optional($policy->end_date)->format('d/m/Y') ?? '—' }}
                        @if($accident->contractual_deductible_mad !== null)
                            — franchise contractuelle {{ number_format((float) $accident->contractual_deductible_mad, 2, ',', ' ') }} MAD
                        @endif
                    </span>
                @else
                    <span class="muted">Aucune police active enregistrée à la date du sinistre.</span>
                @endif
            </td>
        </tr>
    </table>

    <h2>Conducteur</h2>
    <table>
        @if($driver)
            <tr><th style="width:30%">Nom</th><td>{{ $d($driver['name']) }}</td></tr>
            <tr><th>CIN / passeport</th><td>{{ $d($driver['cin']) }}</td></tr>
            <tr>
                <th>Permis de conduire</th>
                <td>{{ $d($driver['license']) }}@if($driver['license_expiry']) <span class="muted">(valable jusqu'au {{ $driver['license_expiry'] }})</span>@endif</td>
            </tr>
            <tr><th>Téléphone</th><td>{{ $d($driver['phone']) }}</td></tr>
        @else
            <tr><td class="muted">Conducteur non renseigné.</td></tr>
        @endif
        @if($customer)
            <tr>
                <th style="width:30%">Locataire</th>
                <td>
                    {{ $customer['name'] }} ({{ $customer['type'] }})
                    @if($customer['id_number'])<br><span class="muted">{{ $customer['id_label'] }} : {{ $customer['id_number'] }}</span>@endif
                </td>
            </tr>
        @endif
        @if($contract)
            <tr><th>Contrat de location</th><td>{{ $contract->contract_number ?? $contract->id }}</td></tr>
        @endif
    </table>

    <h2>Circonstances</h2>
    <table>
        <tr><th style="width:30%">Date</th><td>{{ optional($accident->accident_date)->format('d/m/Y') ?? '—' }}</td></tr>
        <tr>
            <th>Lieu</th>
            <td>
                {{ $d($accident->location) }}
                @if($accident->location_lat !== null && $accident->location_lng !== null)
                    <br><span class="muted">GPS : {{ $accident->location_lat }}, {{ $accident->location_lng }}</span>
                @endif
            </td>
        </tr>
        <tr><th>Responsabilité</th><td>{{ $labels['responsibility'][$accident->responsible_party] ?? $d($accident->responsible_party) }}</td></tr>
        <tr><th>N° procès-verbal</th><td>{{ $d($accident->police_report_number) }}</td></tr>
        <tr><th>N° de dossier assureur</th><td>{{ $d($accident->insurance_claim_number) }}</td></tr>
        <tr><th>Description</th><td style="white-space:pre-line">{{ $d($accident->description) }}</td></tr>
    </table>

    <h2>Tiers impliqué</h2>
    @if($accident->third_party_name || $accident->third_party_license_plate || $accident->third_party_insurer)
        <table>
            <tr><th style="width:30%">Nom</th><td>{{ $d($accident->third_party_name) }}</td></tr>
            <tr><th>CIN</th><td>{{ $d($accident->third_party_cin) }}</td></tr>
            <tr><th>Immatriculation</th><td>{{ $d($accident->third_party_license_plate) }}</td></tr>
            <tr><th>Assureur</th><td>{{ $d($accident->third_party_insurer) }}</td></tr>
            <tr><th>N° de police</th><td>{{ $d($accident->third_party_policy_number) }}</td></tr>
        </table>
    @else
        <p class="muted">Aucun tiers déclaré.</p>
    @endif

    <h2>Pièces jointes au dossier</h2>
    @if(count($documentCounts))
        <table>
            <thead><tr><th>Type de pièce</th><th style="width:20%">Nombre</th></tr></thead>
            <tbody>
                @foreach($documentCounts as $label => $count)
                    <tr><td>{{ $label }}</td><td>{{ $count }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @else
        <p class="muted">Aucune pièce jointe à ce jour.</p>
    @endif

    <table style="margin-top:28px">
        <tr>
            <td style="width:50%; border:none; vertical-align:top">
                <strong>Fait le {{ now()->format('d/m/Y') }}</strong><br>
                <span class="muted">Signature et cachet de l'agence</span>
            </td>
            <td style="width:50%; border:none; vertical-align:top">
                <strong>Signature du conducteur</strong>
            </td>
        </tr>
        <tr><td style="height:60px; border:none"></td><td style="border:none"></td></tr>
    </table>
@endsection
