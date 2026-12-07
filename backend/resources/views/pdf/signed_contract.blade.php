<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>{{ $title ?? 'Contrat signé' }}</title>
    <style>
        @page { margin: 22mm 18mm 20mm 18mm; }
        * { box-sizing: border-box; }
        body { font-family: DejaVu Sans, sans-serif; color: #1f2937; font-size: 11px; line-height: 1.5; }
        h1 { font-size: 20px; color: #111827; margin: 0 0 2px 0; }
        h2 { font-size: 13px; color: #111827; margin: 18px 0 6px 0; letter-spacing: 0.5px; text-transform: uppercase; }
        .header { border-bottom: 2px solid #047857; padding-bottom: 10px; margin-bottom: 16px; }
        .brand { font-size: 16px; font-weight: 800; color: #047857; }
        .muted { color: #6b7280; }
        table { width: 100%; border-collapse: collapse; margin-top: 6px; }
        th, td { padding: 6px 8px; border-bottom: 1px solid #e5e7eb; text-align: left; vertical-align: top; }
        th { width: 38%; background: #f9fafb; font-weight: 700; color: #374151; }
        .cols { display: table; width: 100%; }
        .cols .c { display: table-cell; width: 50%; vertical-align: top; padding: 0 8px; }
        .badge { display: inline-block; padding: 3px 10px; background: #ecfdf5; color: #047857; border-radius: 6px; font-size: 11px; font-weight: 800; }
        .sigbox { margin-top: 12px; border: 1px solid #065f46; border-radius: 8px; padding: 14px; width: 100%; background: #f0fdf4; }
        .sigbox img { max-height: 110px; max-width: 320px; }
        .mono { font-family: DejaVu Sans Mono, monospace; font-size: 10px; color: #374151; }
        .footer-legal { margin-top: 18px; padding: 10px; background: #f3f4f6; border-radius: 6px; font-size: 9.5px; color: #4b5563; }
        .footer { position: fixed; bottom: -12mm; left: 0; right: 0; text-align: center; color: #9ca3af; font-size: 9px; }
    </style>
</head>
<body>
    <div class="header">
        <div class="brand">DriveFlow</div>
        <h1>Contrat signé électroniquement</h1>
        <div class="muted">
            Référence : {{ $contract->contract_number ?? $contract->id }} · Généré le {{ now()->format('d/m/Y H:i') }}
            · <span class="badge">SIGNÉ</span>
        </div>
    </div>

    <h2>Parties</h2>
    <div class="cols">
        <div class="c">
            <table>
                <tr><th colspan="2">Locataire</th></tr>
                <tr><td><strong>{{ $signerName }}</strong></td></tr>
                @if ($customer)
                    @if (($customer->individual_profile->cin ?? null) || ($customer->company_profile->ice ?? null))
                        <tr><td class="muted">
                            {{ $customer->individual_profile->cin ?? $customer->company_profile->ice ?? '' }}
                        </td></tr>
                    @endif
                @endif
            </table>
        </div>
        <div class="c">
            <table>
                <tr><th colspan="2">Agence</th></tr>
                <tr><td><strong>Malysia Car Pro</strong></td></tr>
                <tr><td class="muted">Agence de location — Maroc</td></tr>
            </table>
        </div>
    </div>

    <h2>Véhicule</h2>
    <table>
        <tr>
            <th>Marque / Modèle</th>
            <td>{{ trim(($vehicle->brand_name ?? '').' '.($vehicle->model_name ?? '')) ?: ($vehicle->label ?? '—') }}</td>
        </tr>
        <tr>
            <th>Immatriculation</th>
            <td>{{ $vehicle->registration_number ?? '—' }}</td>
        </tr>
    </table>

    <h2>Conditions</h2>
    <table>
        <tr>
            <th>Type de contrat</th>
            <td>{{ $contract->contract_type }}</td>
        </tr>
        <tr>
            <th>Période</th>
            <td>
                Du {{ optional($contract->start_date)->format('d/m/Y') ?? '—' }}
                au {{ optional($contract->end_date)->format('d/m/Y') ?? '—' }}
                @if ($contract->duration_months)
                    ({{ $contract->duration_months }} mois)
                @endif
            </td>
        </tr>
        <tr>
            <th>Loyer / Montant</th>
            <td>
                @if ($contract->monthly_payment)
                    {{ number_format((float) $contract->monthly_payment, 2, ',', ' ') }} MAD / mois
                @elseif ($contract->base_amount)
                    {{ number_format((float) $contract->base_amount, 2, ',', ' ') }} MAD
                @else
                    —
                @endif
            </td>
        </tr>
        <tr>
            <th>Franchise d'assurance</th>
            <td>{{ $contract->deposit_amount ? number_format((float) $contract->deposit_amount, 2, ',', ' ').' MAD' : '—' }}</td>
        </tr>
    </table>

    <h2>Signature</h2>
    <div class="sigbox">
        <table style="margin:0">
            <tr>
                <td style="width:60%; border: none; vertical-align: top;">
                    <div class="muted">Signé par</div>
                    <div style="font-weight: 800; font-size: 13px; color: #065f46;">{{ $signerName }}</div>
                    <div class="muted" style="margin-top: 10px;">Signé le</div>
                    <div style="font-weight: 700;">{{ $signedAt->format('d/m/Y') }} à {{ $signedAt->format('H:i') }}</div>
                </td>
                <td style="border: none; vertical-align: top; text-align: right;">
                    @if (!empty($signatureDataUri))
                        <img src="{{ $signatureDataUri }}" alt="Signature">
                    @endif
                </td>
            </tr>
        </table>
    </div>

    <div class="footer-legal">
        <strong>Valeur probante.</strong> Ce document a été signé à distance via le lien sécurisé transmis
        au signataire. Un code OTP à usage unique a été requis avant signature lorsque les coordonnées
        du signataire étaient connues. Les éléments de preuve suivants ont été enregistrés :
        <div class="mono" style="margin-top: 6px;">
            Référence jeton : {{ $tokenHint ?? '—' }}<br>
            Horodatage (UTC) : {{ $signedAt->toIso8601String() }}<br>
            Adresse IP : {{ $ip ?? '—' }}<br>
            Agent utilisateur : {{ $userAgent ?? '—' }}
        </div>
    </div>

    <div class="footer">
        DriveFlow — {{ $documentRef ?? ($contract->contract_number ?? '') }} · Page <span class="pagenum"></span>
    </div>
</body>
</html>
