<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\AccidentPdfService;
use App\Services\AuditLogger;
use App\Services\PdfService;
use App\Services\SinistreReportService;
use App\Support\CompanyDefaults;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Rapports Sinistres (spec §4.4) :
 *   GET /v1/reports/sinistres/monthly?month=YYYY-MM&format=json|pdf|csv
 *   GET /v1/reports/sinistres/by-vehicle?from=&to=&format=json|csv
 *   GET /v1/reports/sinistres/by-driver?from=&to=&format=json|csv  (reports.sensitive)
 */
class SinistreReportController extends Controller
{
    private const MONEY_COLS = [
        'estimated' => 'Coût estimé',
        'final' => 'Coût final',
        'deductible' => 'Franchise retenue',
        'reimbursement' => 'Indemnité assureur',
        'recovery_ht' => 'Recouvrement tiers HT',
        'net_cost' => 'Coût net',
    ];

    public function __construct(
        private readonly SinistreReportService $reports,
        private readonly PdfService $pdf,
    ) {}

    public function monthly(Request $request): JsonResponse|StreamedResponse
    {
        $v = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'format' => ['nullable', 'in:json,pdf,csv'],
        ]);
        $month = $v['month'] ?? now()->format('Y-m');
        $format = $v['format'] ?? 'json';
        $report = $this->reports->monthly($request->user(), $month);

        if ($format === 'csv') {
            $this->audit($request, 'monthly', 'csv', ['month' => $month]);
            $columns = [
                'reference' => 'Référence', 'accident_date' => 'Date', 'registration' => 'Immatriculation',
                'model' => 'Modèle', 'contract_number' => 'Contrat', 'customer' => 'Client',
                'location' => 'Lieu', 'severity' => 'Gravité', 'responsible_party' => 'Responsabilité',
                'status' => 'Statut', 'insurance_claim_number' => 'N° dossier assureur',
            ] + self::MONEY_COLS;

            return $this->csv("sinistres-{$month}.csv", $columns, $this->labelled($report['rows']));
        }

        if ($format === 'pdf') {
            $companyId = $request->user()?->company_id;
            $brand = trim((string) CompanyDefaults::get($companyId, 'branding.company_display_name', ''));
            $doc = $this->pdf->render(
                view: 'pdf.sinistres_monthly',
                data: [
                    'report' => $report,
                    'labels' => [
                        'status' => AccidentPdfService::STATUS_LABELS,
                        'severity' => AccidentPdfService::SEVERITY_LABELS,
                        'responsibility' => AccidentPdfService::RESPONSIBILITY_LABELS,
                    ],
                    'brandName' => $brand ?: 'DriveFlow',
                    'title' => 'Rapport sinistres — '.$report['period']['label'],
                    'documentRef' => 'RPT-SIN-'.$month,
                ],
                documentType: 'report_sinistres_monthly',
                title: 'Rapport sinistres '.$month,
                user: $request->user(),
                metadata: ['month' => $month],
            );
            $this->audit($request, 'monthly', 'pdf', ['month' => $month, 'document_id' => $doc->id]);
            $disk = Storage::disk($doc->disk);

            return response()->streamDownload(function () use ($disk, $doc) {
                echo $disk->get($doc->storage_path);
            }, "rapport-sinistres-{$month}.pdf", [
                'Content-Type' => 'application/pdf',
                'X-Document-Id' => (string) $doc->id,
            ]);
        }

        return ApiResponse::success($report);
    }

    public function byVehicle(Request $request): JsonResponse|StreamedResponse
    {
        [$from, $to, $format] = $this->period($request);
        $report = $this->reports->byVehicle($request->user(), $from, $to);

        if ($format === 'csv') {
            $this->audit($request, 'by_vehicle', 'csv', ['from' => $from->toDateString(), 'to' => $to->toDateString()]);

            return $this->csv(
                "sinistralite-vehicules-{$from->toDateString()}-{$to->toDateString()}.csv",
                ['registration' => 'Immatriculation', 'model' => 'Modèle', 'count' => 'Sinistres',
                    'major_count' => 'Majeurs / perte totale', 'last_date' => 'Dernier sinistre'] + self::MONEY_COLS,
                $report['rows'],
            );
        }

        return ApiResponse::success($report + ['period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()]]);
    }

    public function byDriver(Request $request): JsonResponse|StreamedResponse
    {
        [$from, $to, $format] = $this->period($request);
        $report = $this->reports->byDriver($request->user(), $from, $to);

        // Données personnelles : chaque consultation est tracée, pas seulement l'export.
        $this->audit($request, 'by_driver', $format, ['from' => $from->toDateString(), 'to' => $to->toDateString()], legal: true);

        if ($format === 'csv') {
            return $this->csv(
                "sinistralite-conducteurs-{$from->toDateString()}-{$to->toDateString()}.csv",
                ['driver_name' => 'Conducteur', 'driver_id_number' => 'CIN / ICE', 'source' => 'Source',
                    'count' => 'Sinistres', 'client_responsible_count' => 'Responsabilité client',
                    'last_date' => 'Dernier sinistre'] + self::MONEY_COLS,
                $report['rows'],
            );
        }

        return ApiResponse::success($report + ['period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()]]);
    }

    /** @return array{0: Carbon, 1: Carbon, 2: string} */
    private function period(Request $request): array
    {
        $v = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'format' => ['nullable', 'in:json,csv'],
        ]);
        $to = isset($v['to']) ? Carbon::parse($v['to'])->endOfDay() : now()->endOfDay();
        $from = isset($v['from']) ? Carbon::parse($v['from'])->startOfDay() : $to->copy()->subMonths(12)->startOfDay();

        return [$from, $to, $v['format'] ?? 'json'];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function labelled(array $rows): array
    {
        return array_map(function (array $r) {
            $r['severity'] = AccidentPdfService::SEVERITY_LABELS[$r['severity']] ?? $r['severity'];
            $r['status'] = AccidentPdfService::STATUS_LABELS[$r['status']] ?? $r['status'];
            $r['responsible_party'] = AccidentPdfService::RESPONSIBILITY_LABELS[$r['responsible_party'] ?? ''] ?? $r['responsible_party'];
            $r['accident_date'] = $r['accident_date'] ? Carbon::parse($r['accident_date'])->format('d/m/Y') : '';

            return $r;
        }, $rows);
    }

    /**
     * CSV Excel-FR : BOM UTF-8, séparateur « ; », décimales à la virgule.
     *
     * @param  array<string, string>  $columns
     * @param  list<array<string, mixed>>  $rows
     */
    private function csv(string $filename, array $columns, array $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($columns, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_values($columns), ';');
            foreach ($rows as $r) {
                $line = [];
                foreach (array_keys($columns) as $k) {
                    $val = $r[$k] ?? '';
                    if (isset(self::MONEY_COLS[$k])) {
                        $val = number_format((float) $val, 2, ',', '');
                    } elseif ($k === 'last_date' && $val) {
                        $val = Carbon::parse($val)->format('d/m/Y');
                    }
                    $line[] = $val;
                }
                fputcsv($out, $line, ';');
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function audit(Request $request, string $report, string $format, array $params, bool $legal = false): void
    {
        AuditLogger::record(
            action: 'report_exported',
            user: $request->user(),
            entityType: 'report',
            entityId: 'sinistres.'.$report,
            after: ['format' => $format] + $params,
            module: 'accidents',
            legal: $legal,
            request: $request,
            label: 'Rapport sinistres exporté',
        );
    }
}
