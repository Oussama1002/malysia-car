<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AccidentDocument;
use App\Models\Vehicle;
use App\Models\VehicleAccident;
use App\Services\AccidentFinanceService;
use App\Services\AccidentPdfService;
use App\Services\AccidentService;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class VehicleAccidentController extends Controller
{
    /** Types de documents autorisés (spec §2.3). */
    private const DOC_TYPES = [
        'photo', 'amicable_report', 'police_report', 'expert_report',
        'repair_quote', 'repair_invoice', 'insurer_decision', 'other',
    ];

    public function __construct(
        private AccidentService $svc,
        private readonly NotificationService $notifications,
        private readonly AccidentFinanceService $finance,
        private readonly AccidentPdfService $pdfs,
    ) {}

    /** GET /v1/vehicles/{vehicle}/accidents */
    public function index(Vehicle $vehicle): JsonResponse
    {
        $accidents = VehicleAccident::query()
            ->with(['documents', 'driver'])
            ->where('vehicle_id', $vehicle->id)
            ->orderByDesc('accident_date')
            ->get()
            ->map(fn (VehicleAccident $a) => $this->format($a));

        return ApiResponse::success($accidents);
    }

    /** GET /v1/accidents — liste globale avec filtres. */
    public function listAll(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status'       => ['nullable', 'string'],
            'severity'     => ['nullable', 'in:minor,major,total_loss'],
            'vehicle_id'   => ['nullable', 'string'],
            'customer_id'  => ['nullable', 'string'],
            'contract_id'  => ['nullable', 'string'],
            'from'         => ['nullable', 'date'],
            'to'           => ['nullable', 'date'],
            'per_page'     => ['nullable', 'integer', 'min:1', 'max:200'],
            'mine'         => ['nullable', 'boolean'],
        ]);
        $userId = $request->user()?->getKey();

        // Filtres communs à la liste et aux compteurs (sans le statut).
        $applyFilters = function ($q) use ($filters, $userId) {
            // mine=1 (app mobile, spec §11.4) : sinistres déclarés par l'agent,
            // où il est conducteur, ou rattachés à un contrat qu'il a créé.
            if (! empty($filters['mine']) && $userId) {
                $q->where(function ($w) use ($userId) {
                    $w->where('created_by', $userId)
                        ->orWhere('driver_user_id', $userId)
                        ->orWhereHas('contract', fn ($c) => $c->where('created_by', $userId));
                });
            }
            if (! empty($filters['severity']))    { $q->where('severity', $filters['severity']); }
            if (! empty($filters['vehicle_id']))  { $q->where('vehicle_id', $filters['vehicle_id']); }
            if (! empty($filters['contract_id'])) { $q->where('contract_id', $filters['contract_id']); }
            if (! empty($filters['from']))        { $q->whereDate('accident_date', '>=', $filters['from']); }
            if (! empty($filters['to']))          { $q->whereDate('accident_date', '<=', $filters['to']); }
            if (! empty($filters['customer_id'])) {
                $q->whereHas('contract', fn ($c) => $c->where('customer_id', $filters['customer_id']));
            }

            return $q;
        };

        // Compteurs par statut pour les KPI de la liste et le widget dashboard
        // (spec §9.5) : mêmes filtres, hors filtre de statut.
        $counts = $applyFilters(VehicleAccident::query())
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(fn ($n) => (int) $n)
            ->all();

        $q = $applyFilters(VehicleAccident::query())
            ->with(['documents', 'driver', 'vehicle'])
            ->orderByDesc('accident_date');
        if (! empty($filters['status'])) {
            $q->where('status', $filters['status']);
        }

        $page = $q->paginate($filters['per_page'] ?? 50);

        return ApiResponse::success(
            $page->getCollection()->map(fn (VehicleAccident $a) => $this->format($a))->all(),
            [
                'current_page'  => $page->currentPage(),
                'last_page'     => $page->lastPage(),
                'per_page'      => $page->perPage(),
                'total'         => $page->total(),
                'status_counts' => (object) $counts,
            ],
        );
    }

    /** GET /v1/accidents/{accident} */
    public function show(VehicleAccident $accident): JsonResponse
    {
        $accident->load(['documents', 'driver', 'vehicle', 'history.actor', 'insuranceClaims', 'insurancePolicy']);

        $data = $this->format($accident);
        $data['history'] = $accident->history->map(fn ($h) => [
            'id'         => $h->id,
            'fromStatus' => $h->from_status,
            'toStatus'   => $h->to_status,
            'at'         => $h->at?->toIso8601String(),
            'actor'      => $h->actor ? ($h->actor->name ?? $h->actor->email) : null,
            'note'       => $h->note,
        ])->all();
        $data['insurancePolicy'] = $accident->insurancePolicy ? [
            'id'                         => $accident->insurancePolicy->id,
            'insurerName'                => $accident->insurancePolicy->insurer_name,
            'policyNumber'               => $accident->insurancePolicy->policy_number,
            'contractualDeductibleMad'   => (float) $accident->insurancePolicy->contractual_deductible_mad,
            'endDate'                    => $accident->insurancePolicy->end_date?->toDateString(),
        ] : null;

        return ApiResponse::success($data);
    }

    /** POST /v1/vehicles/{vehicle}/accidents */
    public function store(Request $request, Vehicle $vehicle): JsonResponse
    {
        $data = $request->validate([
            'accident_date'              => ['required', 'date'],
            'location'                   => ['nullable', 'string', 'max:255'],
            'description'                => ['nullable', 'string', 'max:2000'],
            'severity'                   => ['required', 'in:minor,major,total_loss'],
            'responsible_party'          => ['nullable', 'in:client,third_party,company,insurance'],
            'driver_user_id'             => ['nullable', 'string'],
            'contract_id'                => ['nullable', 'string'],
            'police_report_number'       => ['nullable', 'string', 'max:100'],
            'insurance_claim_number'     => ['nullable', 'string', 'max:100'],
            'estimated_damage_cost'      => ['nullable', 'numeric', 'min:0'],
            'final_cost'                 => ['nullable', 'numeric', 'min:0'],
            // Tiers
            'third_party_name'           => ['nullable', 'string', 'max:200'],
            'third_party_cin'            => ['nullable', 'string', 'max:50'],
            'third_party_insurer'        => ['nullable', 'string', 'max:100'],
            'third_party_policy_number'  => ['nullable', 'string', 'max:100'],
            'third_party_license_plate'  => ['nullable', 'string', 'max:30'],
            // Géoloc
            'location_lat'               => ['nullable', 'numeric', 'between:-90,90'],
            'location_lng'               => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $accident = $this->svc->declare($vehicle, $data, $request->user());
        $accident->load(['documents', 'driver']);

        $this->notifications->notifyRoles(
            roleCodes: ['GESTIONNAIRE_FLOTTE', 'DIRECTEUR', 'ADMIN'],
            category: 'fleet.accident_declared',
            title: 'Sinistre déclaré',
            body: "Un sinistre a été déclaré pour le véhicule {$vehicle->registration_number}.",
            module: 'fleet',
            priority: $accident->severity === 'total_loss' ? 'critical' : ($accident->severity === 'major' ? 'high' : 'normal'),
            entity: $accident,
            linkUrl: '/sinistres/'.$accident->id,
        );

        return ApiResponse::success($this->format($accident), null, null, 201);
    }

    /** PATCH /v1/accidents/{accident} — champs non-workflow uniquement. */
    public function update(Request $request, VehicleAccident $accident): JsonResponse
    {
        $data = $request->validate([
            'accident_date'              => ['sometimes', 'date'],
            'location'                   => ['sometimes', 'nullable', 'string', 'max:255'],
            'description'                => ['sometimes', 'nullable', 'string', 'max:2000'],
            'severity'                   => ['sometimes', 'in:minor,major,total_loss'],
            'responsible_party'          => ['sometimes', 'nullable', 'in:client,third_party,company,insurance'],
            'police_report_number'       => ['sometimes', 'nullable', 'string', 'max:100'],
            'insurance_claim_number'     => ['sometimes', 'nullable', 'string', 'max:100'],
            'estimated_damage_cost'      => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'final_cost'                 => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'third_party_name'           => ['sometimes', 'nullable', 'string', 'max:200'],
            'third_party_cin'            => ['sometimes', 'nullable', 'string', 'max:50'],
            'third_party_insurer'        => ['sometimes', 'nullable', 'string', 'max:100'],
            'third_party_policy_number'  => ['sometimes', 'nullable', 'string', 'max:100'],
            'third_party_license_plate'  => ['sometimes', 'nullable', 'string', 'max:30'],
            'declared_to_insurer_at'     => ['sometimes', 'nullable', 'date'],
            'expert_appointed_at'        => ['sometimes', 'nullable', 'date'],
            'expert_report_received_at'  => ['sometimes', 'nullable', 'date'],
            'insurer_decision'           => ['sometimes', 'in:pending,approved,rejected,partial'],
            'location_lat'               => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'location_lng'               => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
        ]);

        $before = $accident->getOriginal();
        $accident->update($data);

        AuditLogger::updated(
            $accident,
            $request->user(),
            before: array_intersect_key($before, $accident->getChanges()),
            after: $accident->getChanges(),
            module: 'fleet',
            request: $request,
        );

        return ApiResponse::success($this->format($accident->fresh(['documents', 'driver'])));
    }

    /** POST /v1/accidents/{accident}/transition */
    public function transition(Request $request, VehicleAccident $accident): JsonResponse
    {
        $data = $request->validate([
            'to_status'              => ['required', 'in:documented,quoted,under_repair,repaired,invoiced_insurer,closed'],
            'note'                   => ['nullable', 'string', 'max:500'],
            'final_cost'             => ['nullable', 'numeric', 'min:0'],
            'insurance_claim_number' => ['nullable', 'string', 'max:100'],
        ]);

        try {
            $accident = $this->svc->transition($accident, $data['to_status'], $data, $request->user());
        } catch (RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }

        return ApiResponse::success($this->format($accident->load(['documents', 'driver'])));
    }

    /** POST /v1/accidents/{accident}/documents */
    public function uploadDocument(Request $request, VehicleAccident $accident): JsonResponse
    {
        $request->validate([
            'file'        => ['required', 'file', 'max:10240', 'mimes:jpg,jpeg,png,pdf,webp,heic'],
            'type'        => ['required', 'string', 'in:'.implode(',', self::DOC_TYPES)],
            'captured_at' => ['nullable', 'date'],
            'latitude'    => ['nullable', 'numeric', 'between:-90,90'],
            'longitude'   => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $doc = $this->svc->attachDocument(
            $accident,
            $request->file('file'),
            $request->input('type'),
            $request->user(),
            $request->filled('captured_at') ? Carbon::parse($request->input('captured_at')) : null,
            $request->input('latitude'),
            $request->input('longitude'),
        );

        return ApiResponse::success($this->formatDocument($doc), null, null, 201);
    }

    /** POST /v1/accidents/{accident}/photos — bulk 10 photos max. */
    public function uploadPhotos(Request $request, VehicleAccident $accident): JsonResponse
    {
        $request->validate([
            'files'   => ['required', 'array', 'min:1', 'max:10'],
            'files.*' => ['file', 'max:10240', 'mimes:jpg,jpeg,png,webp,heic'],
            'latitude'  => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $out = [];
        foreach ($request->file('files') as $file) {
            $doc = $this->svc->attachDocument(
                $accident,
                $file,
                'photo',
                $request->user(),
                now(),
                $request->input('latitude'),
                $request->input('longitude'),
            );
            $out[] = $this->formatDocument($doc);
        }

        return ApiResponse::success($out, ['count' => count($out)], null, 201);
    }

    /** DELETE /v1/accidents/{accident}/documents/{doc} — admin uniquement (perm transition). */
    public function deleteDocument(Request $request, VehicleAccident $accident, AccidentDocument $doc): JsonResponse
    {
        if ($doc->accident_id !== $accident->id) {
            return ApiResponse::error('Document introuvable pour ce sinistre.', 404);
        }

        try {
            Storage::disk($doc->disk ?: 'local')->delete($doc->path);
        } catch (\Throwable) {
            // le disque ne doit pas bloquer la suppression logique
        }

        $doc->delete();

        AuditLogger::record(
            action: 'accident_document_deleted',
            user: $request->user(),
            entityType: $accident->getMorphClass(),
            entityId: (string) $accident->getKey(),
            before: ['document_id' => $doc->id, 'type' => $doc->type, 'filename' => $doc->filename],
            module: 'fleet',
            legal: true,
            label: 'Suppression document sinistre',
            request: $request,
        );

        return ApiResponse::success(['deleted' => true]);
    }

    /** GET /v1/vehicles/{vehicle}/history — combined timeline (inchangé). */
    public function history(Vehicle $vehicle): JsonResponse
    {
        $vehicle->loadMissing([
            'maintenanceEvents',
            'repairs',
            'accidents',
            'statusHistory',
            'odometerReadings',
        ]);

        $items = collect();

        foreach ($vehicle->maintenanceEvents as $e) {
            $items->push([
                'type'  => 'maintenance',
                'at'    => $e->performed_at?->toDateString() ?? $e->created_at->toDateString(),
                'title' => $e->title,
                'meta'  => $e->vendor ?? null,
                'cost'  => $e->cost_mad !== null ? (float) $e->cost_mad : null,
                'tone'  => 'info',
            ]);
        }

        foreach ($vehicle->repairs as $r) {
            $items->push([
                'type'  => 'repair',
                'at'    => $r->reported_at?->toDateString() ?? $r->created_at->toDateString(),
                'title' => $r->description,
                'meta'  => $r->vendor_name ?? $r->repair_type,
                'cost'  => $r->cost_amount !== null ? (float) $r->cost_amount : null,
                'tone'  => $r->status === 'completed' ? 'success' : 'warning',
                'status' => $r->status,
            ]);
        }

        foreach ($vehicle->accidents as $a) {
            $items->push([
                'type'     => 'accident',
                'at'       => $a->accident_date->toDateString(),
                'title'    => "Accident ({$a->severity})",
                'meta'     => $a->location,
                'cost'     => $a->final_cost !== null ? (float) $a->final_cost : null,
                'tone'     => $a->severity === 'total_loss' ? 'danger' : ($a->severity === 'major' ? 'warning' : 'info'),
                'status'   => $a->status,
            ]);
        }

        foreach ($vehicle->statusHistory as $s) {
            $items->push([
                'type'  => 'status_change',
                'at'    => $s->started_at->toDateString(),
                'title' => "Statut → {$s->status}",
                'meta'  => $s->note,
                'tone'  => 'neutral',
            ]);
        }

        return ApiResponse::success($items->sortByDesc('at')->values());
    }

    /** @return array<string, mixed> */
    private function format(VehicleAccident $a): array
    {
        return [
            'id'                      => $a->id,
            'vehicleId'               => $a->vehicle_id,
            'vehicleRegistration'     => $a->vehicle?->registration_number,
            'driverUserId'            => $a->driver_user_id,
            'driverName'              => $a->driver?->name ?? null,
            'contractId'              => $a->contract_id,
            'accidentDate'            => $a->accident_date->toDateString(),
            'location'                => $a->location,
            'description'             => $a->description,
            'severity'                => $a->severity,
            'responsibleParty'        => $a->responsible_party,
            'policeReportNumber'      => $a->police_report_number,
            'insuranceClaimNumber'    => $a->insurance_claim_number,
            'estimatedDamageCost'     => $a->estimated_damage_cost !== null ? (float) $a->estimated_damage_cost : null,
            'finalCost'               => $a->final_cost !== null ? (float) $a->final_cost : null,
            'status'                  => $a->status,
            'thirdPartyName'          => $a->third_party_name,
            'thirdPartyCin'           => $a->third_party_cin,
            'thirdPartyInsurer'       => $a->third_party_insurer,
            'thirdPartyPolicyNumber'  => $a->third_party_policy_number,
            'thirdPartyLicensePlate'  => $a->third_party_license_plate,
            'declaredToInsurerAt'     => $a->declared_to_insurer_at?->toIso8601String(),
            'expertAppointedAt'       => $a->expert_appointed_at?->toIso8601String(),
            'expertReportReceivedAt'  => $a->expert_report_received_at?->toIso8601String(),
            'insurerDecision'         => $a->insurer_decision,
            'deductibleWithheldMad'   => (float) $a->deductible_withheld_mad,
            'reimbursementReceivedMad' => (float) $a->reimbursement_received_mad,
            'contractualDeductibleMad' => $a->contractual_deductible_mad !== null ? (float) $a->contractual_deductible_mad : null,
            'locationLat'             => $a->location_lat !== null ? (float) $a->location_lat : null,
            'locationLng'             => $a->location_lng !== null ? (float) $a->location_lng : null,
            'documents'               => $a->relationLoaded('documents')
                ? $a->documents->map(fn (AccidentDocument $d) => $this->formatDocument($d))->toArray()
                : [],
            'createdAt'               => $a->created_at->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function formatDocument(AccidentDocument $d): array
    {
        return [
            'id'           => $d->id,
            'document_ref' => 'acd-'.$d->id,
            'type'         => $d->type,
            'filename'     => $d->filename,
            'mimeType'     => $d->mime_type,
            'sizeBytes'    => $d->size_bytes,
            'capturedAt'   => $d->captured_at?->toIso8601String(),
            'latitude'     => $d->latitude !== null ? (float) $d->latitude : null,
            'longitude'    => $d->longitude !== null ? (float) $d->longitude : null,
        ];
    }

    /**
     * GET /v1/accidents/{accident}/pdf?layout=declaration|summary
     *
     * Génère le PDF (archivé en GeneratedDocument, entity = sinistre) puis le
     * renvoie directement. L'identifiant du document archivé est exposé dans
     * l'en-tête X-Document-Id pour un re-téléchargement ultérieur.
     */
    public function pdf(Request $request, VehicleAccident $accident): StreamedResponse
    {
        $layout = (string) $request->query('layout', 'declaration');
        if (! in_array($layout, AccidentPdfService::LAYOUTS, true)) {
            abort(422, 'Gabarit inconnu (declaration ou summary).');
        }

        $doc = $this->pdfs->render($accident, $layout, $request->user());

        AuditLogger::record(
            action: 'pdf_generated',
            user: $request->user(),
            entityType: VehicleAccident::class,
            entityId: (string) $accident->id,
            module: 'accidents',
            request: $request,
            label: $layout === 'summary' ? 'Dossier sinistre PDF généré' : 'Déclaration de sinistre PDF générée',
            after: ['document_id' => $doc->id, 'layout' => $layout, 'sha256' => $doc->sha256],
        );

        $filename = sprintf(
            '%s-%s.pdf',
            $layout === 'summary' ? 'dossier-sinistre' : 'declaration-sinistre',
            $this->pdfs->reference($accident),
        );
        $disk = Storage::disk($doc->disk);

        return response()->streamDownload(function () use ($disk, $doc) {
            echo $disk->get($doc->storage_path);
        }, $filename, [
            'Content-Type' => 'application/pdf',
            'X-Document-Id' => (string) $doc->id,
            'X-Document-Sha256' => (string) $doc->sha256,
        ]);
    }

    /** GET /v1/accidents/{accident}/finance-summary */
    public function financeSummary(VehicleAccident $accident): JsonResponse
    {
        return ApiResponse::success($this->finance->summary($accident));
    }

    /** POST /v1/accidents/{accident}/deductible-withholding */
    public function withholdDeductible(Request $request, VehicleAccident $accident): JsonResponse
    {
        $data = $request->validate([
            'amount_mad' => ['required', 'numeric', 'min:0.01'],
            'note'       => ['nullable', 'string', 'max:500'],
            'payment_id' => ['nullable', 'uuid'],
        ]);

        try {
            $payment = $this->finance->withholdDeductible(
                $accident,
                (float) $data['amount_mad'],
                $request->user(),
                $data['note'] ?? null,
                $data['payment_id'] ?? null,
            );
        } catch (RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }

        return ApiResponse::success([
            'payment' => [
                'id'            => $payment->id,
                'paymentNumber' => $payment->payment_number,
                'amount'        => (float) $payment->amount,
                'paymentDate'   => $payment->payment_date?->toDateString(),
            ],
            'summary' => $this->finance->summary($accident->fresh()),
        ], null, null, 201);
    }

    /** POST /v1/accidents/{accident}/insurer-reimbursement */
    public function recordReimbursement(Request $request, VehicleAccident $accident): JsonResponse
    {
        $data = $request->validate([
            'amount_mad'     => ['required', 'numeric', 'min:0.01'],
            'received_on'    => ['required', 'date'],
            'payment_method' => ['required', 'in:cash,bank_transfer,check,card,compensation,wallet'],
            'reference'      => ['nullable', 'string', 'max:160'],
            'note'           => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $payment = $this->finance->recordInsurerReimbursement(
                $accident,
                (float) $data['amount_mad'],
                $data['received_on'],
                $data['payment_method'],
                $request->user(),
                $data['reference'] ?? null,
                $data['note'] ?? null,
            );
        } catch (RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }

        return ApiResponse::success([
            'payment' => [
                'id'            => $payment->id,
                'paymentNumber' => $payment->payment_number,
                'amount'        => (float) $payment->amount,
                'paymentDate'   => $payment->payment_date?->toDateString(),
            ],
            'summary' => $this->finance->summary($accident->fresh()),
        ], null, null, 201);
    }

    /** POST /v1/accidents/{accident}/third-party-recovery */
    public function recordThirdPartyRecovery(Request $request, VehicleAccident $accident): JsonResponse
    {
        $data = $request->validate([
            'amount_mad'     => ['required', 'numeric', 'min:0.01'],
            'received_on'    => ['required', 'date'],
            'payment_method' => ['required', 'in:cash,bank_transfer,check,card,compensation,wallet'],
            'invoice_id'     => ['nullable', 'uuid'],
            'reference'      => ['nullable', 'string', 'max:160'],
            'note'           => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $payment = $this->finance->recordThirdPartyRecovery(
                $accident,
                (float) $data['amount_mad'],
                $data['received_on'],
                $data['payment_method'],
                $request->user(),
                $data['invoice_id'] ?? null,
                $data['reference'] ?? null,
                $data['note'] ?? null,
            );
        } catch (RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }

        return ApiResponse::success([
            'payment' => [
                'id'            => $payment->id,
                'paymentNumber' => $payment->payment_number,
                'amount'        => (float) $payment->amount,
                'paymentDate'   => $payment->payment_date?->toDateString(),
            ],
            'summary' => $this->finance->summary($accident->fresh()),
        ], null, null, 201);
    }

    /** POST /v1/accidents/{accident}/third-party-invoice */
    public function generateRecoveryInvoice(Request $request, VehicleAccident $accident): JsonResponse
    {
        $data = $request->validate([
            'tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'due_date' => ['nullable', 'date'],
        ]);

        try {
            $invoice = $this->finance->generateThirdPartyInvoice(
                $accident,
                $request->user(),
                $data['tax_rate'] ?? null,
                $data['due_date'] ?? null,
            );
        } catch (RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }

        return ApiResponse::success([
            'invoice' => [
                'id'            => $invoice->id,
                'invoiceNumber' => $invoice->invoice_number,
                'totalAmount'   => (float) $invoice->total_amount,
                'issueDate'     => $invoice->issue_date?->toDateString(),
                'dueDate'       => $invoice->due_date?->toDateString(),
                'status'        => $invoice->status,
            ],
            'summary' => $this->finance->summary($accident->fresh()),
        ], null, null, 201);
    }
}
