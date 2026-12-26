@extends('pdf.layout')

{{-- Rapport mensuel des sinistres (spec §4.4). Données : SinistreReportService::monthly(). --}}
@php
    $mad = fn ($v) => number_format((float) $v, 2, ',', ' ');
    $t = $report['totals'];
@endphp

@section('content')
    <style>
        .small td, .small th { font-size: 9px; padding: 4px 5px; }
        .num { text-align: right; white-space: nowrap; }
        .kpi { display: inline-block; width: 21%; margin-right: 1%; padding: 6px 8px; background: #f3f4f6; border-radius: 4px; vertical-align: top; }
        .kpi .v { font-size: 14px; font-weight: bold; color: #111827; }
    </style>

    <h1>Rapport sinistres — {{ $report['period']['label'] }}</h1>
    <p class="muted">
        Sinistres survenus du {{ \Illuminate\Support\Carbon::parse($report['period']['from'])->format('d/m/Y') }}
        au {{ \Illuminate\Support\Carbon::parse($report['period']['to'])->format('d/m/Y') }}.
    </p>

    <div style="margin-top:8px">
        <div class="kpi"><div class="muted">Sinistres</div><div class="v">{{ $t['count'] }}</div></div>
        <div class="kpi"><div class="muted">Coût final</div><div class="v">{{ $mad($t['final']) }}</div></div>
        <div class="kpi"><div class="muted">Récupéré</div><div class="v">{{ $mad($t['deductible'] + $t['reimbursement'] + $t['recovery_ht']) }}</div></div>
        <div class="kpi"><div class="muted">Coût net agence</div><div class="v">{{ $mad($t['net_cost']) }}</div></div>
    </div>
    <p class="muted" style="font-size:9px">Montants en MAD. Récupéré = franchise d'assurance retenue + indemnité assureur + recouvrement tiers HT.</p>

    <h2>Répartition</h2>
    <table class="small" style="width:60%">
        <tr>
            <th>Gravité</th>
            @foreach($labels['severity'] as $k => $l)<td>{{ $l }} : {{ $report['by_severity'][$k] ?? 0 }}</td>@endforeach
        </tr>
        <tr>
            <th>Statut</th>
            <td colspan="3">
                @forelse($report['by_status'] as $k => $n)
                    {{ $labels['status'][$k] ?? $k }} : {{ $n }}@if(! $loop->last) · @endif
                @empty — @endforelse
            </td>
        </tr>
    </table>

    <h2>Détail</h2>
    @if(count($report['rows']))
        <table class="small">
            <thead>
                <tr>
                    <th>Date</th><th>Réf.</th><th>Véhicule</th><th>Client</th><th>Gravité</th>
                    <th>Resp.</th><th>Statut</th><th class="num">Coût final</th><th class="num">Récupéré</th><th class="num">Net</th>
                </tr>
            </thead>
            <tbody>
                @foreach($report['rows'] as $r)
                    <tr>
                        <td>{{ \Illuminate\Support\Carbon::parse($r['accident_date'])->format('d/m/Y') }}</td>
                        <td>{{ $r['reference'] }}</td>
                        <td>{{ $r['registration'] ?? '—' }}@if($r['model'])<br><span class="muted">{{ $r['model'] }}</span>@endif</td>
                        <td>{{ $r['customer'] ?? '—' }}</td>
                        <td>{{ $labels['severity'][$r['severity']] ?? $r['severity'] }}</td>
                        <td>{{ $labels['responsibility'][$r['responsible_party'] ?? ''] ?? '—' }}</td>
                        <td>{{ $labels['status'][$r['status']] ?? $r['status'] }}</td>
                        <td class="num">{{ $mad($r['final']) }}</td>
                        <td class="num">{{ $mad($r['deductible'] + $r['reimbursement'] + $r['recovery_ht']) }}</td>
                        <td class="num">{{ $mad($r['net_cost']) }}</td>
                    </tr>
                @endforeach
                <tr style="font-weight:bold">
                    <td colspan="7">Total</td>
                    <td class="num">{{ $mad($t['final']) }}</td>
                    <td class="num">{{ $mad($t['deductible'] + $t['reimbursement'] + $t['recovery_ht']) }}</td>
                    <td class="num">{{ $mad($t['net_cost']) }}</td>
                </tr>
            </tbody>
        </table>
    @else
        <p class="muted">Aucun sinistre ce mois-ci.</p>
    @endif
@endsection
