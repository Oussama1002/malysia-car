<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Fleet\StoreVehicleRequest;
use App\Http\Requests\Api\V1\Fleet\UpdateVehicleRequest;
use App\Http\Resources\VehicleResource;
use App\Http\Responses\ApiResponse;
use App\Models\ComplianceAlert;
use App\Models\Vehicle;
use App\Models\VehicleStatusHistory;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class VehicleController extends Controller
{
    private function statusHistoryActorId(): ?int
    {
        $id = auth()->id();
        if ($id === null) {
            return null;
        }

        $idStr = (string) $id;
        if (! ctype_digit($idStr)) {
            return null;
        }

        return (int) $idStr;
    }

    public function index(Request $request): JsonResponse
    {
        $q = Vehicle::query()->with(['brand', 'model']);

        if ($status = $request->query('status')) {
            $q->where('status', $status);
        }
        if ($search = $request->query('search')) {
            $q->where(function ($w) use ($search) {
                $w->where('registration_number', 'like', "%{$search}%")
                    ->orWhere('vin', 'like', "%{$search}%")
                    ->orWhere('vehicle_code', 'like', "%{$search}%");
            });
        }
        if ($compliance = $request->query('compliance')) {
            $q->where(function ($b) use ($compliance) {
                if ($compliance === 'insurance_expired') {
                    $b->whereDate('insurance_expiry', '<', now()->toDateString());
                } elseif ($compliance === 'technical_expired') {
                    $b->whereDate('tech_control_expiry', '<', now()->toDateString());
                } elseif ($compliance === 'compliance_ok') {
                    // Matches list badge: no open compliance rows for this vehicle.
                    $b->whereDoesntHave('complianceAlerts', function ($w): void {
                        $w->where('status', 'open');
                    });
                }
            });
        }

        $per = min(500, max(1, (int) $request->query('per_page', 200)));
        $page = $q->orderByDesc('updated_at')->paginate($per);

        // Disponibilité temps réel : on calcule une seule fois par page
        // quels véhicules ont un contrat actif ou une réservation bloquante,
        // puis on écrase la colonne stockée `availability_status` (parfois
        // à la traîne) comme le fait déjà `show()`. Même règle de priorité :
        // contrat actif → rented, réservation bloquante → reserved, sinon
        // on garde la colonne (maintenance/repair/unavailable/…) ou on
        // retombe à `available`.
        $ids = collect($page->items())->pluck('id')->all();
        $activeContractIds = [];
        $blockingReservationIds = [];
        if (! empty($ids)) {
            $activeContractIds = \App\Models\Contract::query()
                ->whereIn('vehicle_id', $ids)
                ->whereIn('status', ['active', 'pending_approval'])
                ->pluck('vehicle_id')
                ->unique()
                ->flip()
                ->all();
            $blockingStatuses =
                \App\Services\RentalAvailabilityService::blockingReservationStatuses();
            $blockingReservationIds = \App\Models\Reservation::query()
                ->whereIn('vehicle_id', $ids)
                ->whereIn('status', $blockingStatuses)
                ->pluck('vehicle_id')
                ->unique()
                ->flip()
                ->all();
        }

        $rows = collect(VehicleResource::collection($page->items())->resolve($request))
            ->map(function (array $item) use ($activeContractIds, $blockingReservationIds): array {
                $openAlerts = ComplianceAlert::query()
                    ->where('vehicle_id', $item['id'])
                    ->where('status', 'open')
                    ->pluck('alert_type')
                    ->all();

                $item['complianceStatus'] = empty($openAlerts)
                    ? 'ok'
                    : (collect($openAlerts)->contains(fn ($type) => str_contains((string) $type, 'expired') || str_contains((string) $type, 'missing')) ? 'critical' : 'warning');
                $item['complianceAlerts'] = array_values($openAlerts);

                $hasContract = isset($activeContractIds[$item['id']]);
                $hasReservation = isset($blockingReservationIds[$item['id']]);
                $item['hasActiveContract'] = $hasContract;
                $item['hasActiveReservation'] = $hasReservation;

                $av = strtolower((string) ($item['availabilityStatus'] ?? ''));
                if ($hasContract) {
                    $item['availabilityStatus'] = 'rented';
                } elseif ($hasReservation) {
                    $item['availabilityStatus'] = 'reserved';
                } elseif ($av === '' || in_array($av, ['available', 'rented', 'reserved'], true)) {
                    // La colonne stockée dit rented/reserved alors qu'aucun
                    // document actif ne le justifie ⇒ on la ramène à available.
                    $item['availabilityStatus'] = 'available';
                }

                return $item;
            })
            ->values()
            ->all();

        return ApiResponse::success(
            $rows,
            [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ]
        );
    }

    public function store(StoreVehicleRequest $request): JsonResponse
    {
        $data = $request->validated();

        /** @var Vehicle $v */
        $v = DB::transaction(function () use ($data, $request) {
            $v = new Vehicle;
            $v->id = (string) Str::uuid();
            $v->vehicle_code = $data['vehicle_code'] ?? ('VEH-'.strtoupper(Str::random(8)));
            $v->registration_number = $data['registration'];
            $v->registration_card_number = $data['registration_card_number'] ?? null;
            $v->vin = $data['vin'] ?? null;
            $v->brand_id = $data['brand_id'] ?? null;
            $v->model_id = $data['model_id'] ?? null;
            $v->year = $data['year'] ?? null;
            $v->color = $data['color'] ?? null;
            $v->fuel_type = $data['fuel_type'] ?? null;
            $v->fiscal_power = $data['fiscal_power'] ?? null;
            $v->insurance_expiry = $data['insurance_expiry'] ?? null;
            $v->tech_control_expiry = $data['tech_control_expiry'] ?? null;
            $v->vignette_expiry = $data['vignette_expiry'] ?? null;
            $v->mileage_current = $data['mileage_km'] ?? null;
            $v->status = $data['status'] ?? 'AVAILABLE';
            $v->acquisition_type = $data['acquisition_type'] ?? null;
            $v->acquisition_date = $data['acquisition_date'] ?? null;
            $v->purchase_price = $data['purchase_price'] ?? null;
            $v->residual_value = $data['residual_value'] ?? null;
            $v->book_value = $data['book_value'] ?? null;
            $v->daily_rental_price = $data['daily_rental_price'] ?? null;
            $v->monthly_rental_price = $data['monthly_rental_price'] ?? null;
            $v->gps_enabled = $data['gps_enabled'] ?? false;
            $v->notes = $data['notes'] ?? null;
            $v->branch_id = $data['branch_id'] ?? null;
            $v->company_id = $data['company_id'] ?? $request->user()?->company_id;
            $v->vehicle_type = $data['vehicle_type'] ?? null;
            $v->numero_police = $data['numero_police'] ?? null;
            $v->nombre_cylindres = $data['nombre_cylindres'] ?? null;
            $v->gamme = $data['gamme'] ?? null;
            $v->mise_en_circulation = $data['mise_en_circulation'] ?? null;
            $v->date_immatriculation = $data['date_immatriculation'] ?? null;
            $v->categorie = $data['categorie'] ?? null;
            $v->immat_online = $data['immat_online'] ?? null;
            if (isset($data['chassis'])) {
                $v->chassis_number = $data['chassis'];
            }
            $v->save();

            VehicleStatusHistory::query()->create([
                'vehicle_id' => $v->id,
                'status' => (string) $v->status,
                'started_at' => now(),
                'note' => 'Initial status',
                'set_by' => $this->statusHistoryActorId(),
            ]);

            return $v->fresh(['brand', 'model']);
        });

        AuditLogger::created($v, $request->user(), request: $request);

        return ApiResponse::success((new VehicleResource($v))->resolve($request), null, null, 201);
    }

    public function show(Request $request, Vehicle $vehicle): JsonResponse
    {
        $vehicle->load([
            'brand',
            'model',
            'documents' => fn ($q) => $q->orderByDesc('created_at'),
            'statusHistory' => fn ($q) => $q->orderByDesc('started_at'),
            'maintenanceEvents' => fn ($q) => $q->orderByDesc('performed_at'),
            'odometerReadings' => fn ($q) => $q->orderByDesc('read_at'),
            'costProfile',
            'insurancePolicies' => fn ($q) => $q->orderByDesc('end_date'),
            'technicalInspections' => fn ($q) => $q->orderByDesc('inspection_date'),
            'complianceAlerts' => fn ($q) => $q->where('status', 'open')->orderByDesc('triggered_at'),
            'movements' => fn ($q) => $q->orderByDesc('performed_at')->limit(100),
            'currentReservation',
        ]);

        $currentMileage = $vehicle->odometerReadings->first()?->reading_km ?? $vehicle->mileage_current;
        $currentStatus = $vehicle->statusHistory->first()?->status ?? $vehicle->status;

        $currentReservation = $vehicle->currentReservation
            ?? \App\Models\Reservation::query()
                ->where('vehicle_id', $vehicle->id)
                ->whereIn('status', ['confirmed', 'active', 'handed_over', 'pickup_scheduled', 'reserved'])
                ->orderByDesc('desired_start_at')
                ->first();

        $currentContract = $vehicle->current_contract_id
            ? \App\Models\Contract::query()->find($vehicle->current_contract_id)
            : \App\Models\Contract::query()
                ->where('vehicle_id', $vehicle->id)
                ->whereIn('status', ['active', 'pending_approval', 'draft'])
                ->orderByDesc('created_at')
                ->first();

        $currentCustomer = $vehicle->current_customer_id
            ? \App\Models\Customer::query()->find($vehicle->current_customer_id)
            : ($currentReservation
                ? \App\Models\Customer::query()->find($currentReservation->customer_id)
                : ($currentContract
                    ? \App\Models\Customer::query()->find($currentContract->customer_id)
                    : null));

        // Disponibilité effective : la colonne `vehicles.availability_status`
        // dérive parfois (contrat terminé en coulisses, worker en retard…).
        // On la recompute ici à partir des sources de vérité déjà chargées
        // pour que l'onglet « Identité » du web et le détail mobile montrent
        // la bonne valeur sans attendre un sync. Priorité :
        //   contrat actif → `rented`
        //   réservation bloquante → `reserved`
        //   colonne stockée (maintenance / unavailable / …) → telle quelle
        //   sinon → `available`
        $vehicleResource = (new VehicleResource($vehicle))->resolve($request);
        $effectiveAvailability = $vehicleResource['availabilityStatus'] ?? null;
        $contractActive = $currentContract
            && in_array(strtolower((string) $currentContract->status), ['active', 'pending_approval'], true);
        $reservationBlocking = $currentReservation
            && in_array(
                strtolower((string) $currentReservation->status),
                \App\Services\RentalAvailabilityService::blockingReservationStatuses(),
                true,
            );
        if ($contractActive) {
            $effectiveAvailability = 'rented';
        } elseif ($reservationBlocking) {
            $effectiveAvailability = 'reserved';
        } elseif (! $effectiveAvailability
            || in_array(strtolower((string) $effectiveAvailability), ['', 'available', 'rented', 'reserved'], true)) {
            // La colonne stocke `rented`/`reserved` même sans doc actif ⇒ on
            // la ramène à `available` (plus de contrat/réservation en cours).
            $effectiveAvailability = 'available';
        }
        $vehicleResource['availabilityStatus'] = $effectiveAvailability;

        return ApiResponse::success([
            'vehicle' => $vehicleResource,
            'current' => [
                'status' => $currentStatus,
                'mileageKm' => $currentMileage ? (int) $currentMileage : null,
                'customer' => $currentCustomer,
                'contract' => $currentContract,
                'reservation' => $currentReservation,
            ],
            'documents' => $vehicle->documents,
            'statusHistory' => $vehicle->statusHistory,
            'maintenance' => $vehicle->maintenanceEvents,
            'insurancePolicies' => $vehicle->insurancePolicies,
            'technicalInspections' => $vehicle->technicalInspections,
            'complianceAlerts' => $vehicle->complianceAlerts,
            'odometer' => $vehicle->odometerReadings,
            'costProfile' => $vehicle->costProfile,
            'movements' => $vehicle->movements,
        ]);
    }

    public function update(UpdateVehicleRequest $request, Vehicle $vehicle): JsonResponse
    {
        $data = $request->validated();
        $before = $vehicle->getOriginal();

        /** @var Vehicle $v */
        $v = DB::transaction(function () use ($vehicle, $data) {
            $oldStatus = (string) $vehicle->status;

            if (array_key_exists('registration', $data)) {
                $vehicle->registration_number = $data['registration'];
            }
            if (array_key_exists('vin', $data)) {
                $vehicle->vin = $data['vin'];
            }
            if (array_key_exists('brand_id', $data)) {
                $vehicle->brand_id = $data['brand_id'];
            }
            if (array_key_exists('model_id', $data)) {
                $vehicle->model_id = $data['model_id'];
            }
            if (array_key_exists('year', $data)) {
                $vehicle->year = $data['year'];
            }
            if (array_key_exists('color', $data)) {
                $vehicle->color = $data['color'];
            }
            if (array_key_exists('fuel_type', $data)) {
                $vehicle->fuel_type = $data['fuel_type'];
            }
            if (array_key_exists('fiscal_power', $data)) {
                $vehicle->fiscal_power = $data['fiscal_power'];
            }
            if (array_key_exists('registration_card_number', $data)) {
                $vehicle->registration_card_number = $data['registration_card_number'];
            }
            if (array_key_exists('insurance_expiry', $data)) {
                $vehicle->insurance_expiry = $data['insurance_expiry'];
            }
            if (array_key_exists('tech_control_expiry', $data)) {
                $vehicle->tech_control_expiry = $data['tech_control_expiry'];
            }
            if (array_key_exists('vignette_expiry', $data)) {
                $vehicle->vignette_expiry = $data['vignette_expiry'];
            }
            if (array_key_exists('mileage_km', $data)) {
                $vehicle->mileage_current = $data['mileage_km'];
            }
            if (array_key_exists('chassis', $data)) {
                $vehicle->chassis_number = $data['chassis'];
            }
            if (array_key_exists('status', $data)) {
                $vehicle->status = $data['status'];
            }
            foreach ([
                'acquisition_type',
                'acquisition_date',
                'purchase_price',
                'residual_value',
                'book_value',
                'daily_rental_price',
                'monthly_rental_price',
                'gps_enabled',
                'notes',
                'branch_id',
                'company_id',
                'transmission',
                'chassis_number',
                'ownership_status',
                'physical_status',
                'availability_status',
                'current_location',
                'current_customer_id',
                'current_contract_id',
                'current_reservation_id',
                'unavailability_reason',
                'vehicle_type',
                'numero_police',
                'nombre_cylindres',
                'gamme',
                'mise_en_circulation',
                'date_immatriculation',
                'categorie',
                'immat_online',
            ] as $k) {
                if (array_key_exists($k, $data)) {
                    $vehicle->{$k} = $data[$k];
                }
            }

            $vehicle->save();

            $newStatus = (string) $vehicle->status;
            if ($newStatus !== $oldStatus) {
                VehicleStatusHistory::query()
                    ->where('vehicle_id', $vehicle->id)
                    ->whereNull('ended_at')
                    ->update(['ended_at' => now()]);

                VehicleStatusHistory::query()->create([
                    'vehicle_id' => $vehicle->id,
                    'status' => $newStatus,
                    'started_at' => now(),
                    'note' => $data['status_note'] ?? null,
                    'set_by' => $this->statusHistoryActorId(),
                ]);
            }

            return $vehicle->fresh(['brand', 'model']);
        });

        $oldStatus = (string) ($before['status'] ?? '');
        $newStatus = (string) $v->status;
        if ($oldStatus !== '' && $oldStatus !== $newStatus) {
            AuditLogger::statusChanged(
                subject: $v,
                fromStatus: $oldStatus,
                toStatus: $newStatus,
                user: $request->user(),
                request: $request,
            );
        }
        // Build the diff by hand: array_diff_assoc stringifies each value to
        // compare, which blows up as "Array to string conversion" the moment
        // a cast turns a JSON column into an array. We also skip timestamps,
        // which are noise.
        $after = $v->getAttributes();
        $changed = [];
        foreach ($after as $k => $newValue) {
            if (in_array($k, ['updated_at', 'created_at'], true)) {
                continue;
            }
            $oldValue = $before[$k] ?? null;
            if (is_array($newValue) || is_array($oldValue) || is_object($newValue) || is_object($oldValue)) {
                if (json_encode($oldValue) === json_encode($newValue)) {
                    continue;
                }
            } elseif ((string) $oldValue === (string) $newValue) {
                continue;
            }
            $changed[$k] = $newValue;
        }
        AuditLogger::updated(
            $v,
            $request->user(),
            before: array_intersect_key($before, $changed),
            after: $changed,
            request: $request,
        );

        return ApiResponse::success((new VehicleResource($v))->resolve($request));
    }

    /** GET /v1/vehicles/export.xlsx — honors index() filters. */
    public function destroy(Request $request, Vehicle $vehicle): JsonResponse
    {
        $inUse = \App\Models\Reservation::query()
            ->where('vehicle_id', $vehicle->id)
            ->whereIn('status', ['reserved', 'confirmed', 'pickup_scheduled', 'handed_over', 'active', 'extension_requested'])
            ->exists()
            || \App\Models\Contract::query()
                ->where('vehicle_id', $vehicle->id)
                ->whereIn('status', ['active', 'signed', 'approved', 'pending_approval'])
                ->exists()
            || $vehicle->subRentalContracts()->whereIn('status', ['active', 'draft'])->exists();

        if ($inUse) {
            return ApiResponse::error('Impossible de supprimer ce véhicule : il est lié à une réservation, un contrat ou une sous-location en cours.', 422);
        }

        AuditLogger::deleted($vehicle, $request->user(), request: $request);
        $vehicle->delete();

        return ApiResponse::message('Véhicule supprimé');
    }

    public function export(Request $request)
    {
        $q = Vehicle::query()->with(['brand', 'model']);

        if ($status = $request->query('status')) {
            $q->where('status', $status);
        }
        if ($search = $request->query('search')) {
            $q->where(function ($w) use ($search) {
                $w->where('registration_number', 'like', "%{$search}%")
                    ->orWhere('vin', 'like', "%{$search}%")
                    ->orWhere('vehicle_code', 'like', "%{$search}%");
            });
        }
        if ($compliance = $request->query('compliance')) {
            $q->where(function ($b) use ($compliance) {
                if ($compliance === 'insurance_expired') {
                    $b->whereDate('insurance_expiry', '<', now()->toDateString());
                } elseif ($compliance === 'technical_expired') {
                    $b->whereDate('tech_control_expiry', '<', now()->toDateString());
                } elseif ($compliance === 'compliance_ok') {
                    $b->whereDoesntHave('complianceAlerts', fn ($w) => $w->where('status', 'open'));
                }
            });
        }

        $rows = [];
        $q->orderByDesc('updated_at')->limit(10000)->chunk(500, function ($chunk) use (&$rows) {
            foreach ($chunk as $v) {
                $brand = $v->brand?->name ?? $v->brand_name ?? '';
                $model = $v->model?->model_name ?? $v->model?->name ?? $v->model_name ?? '';
                $rows[] = [
                    $v->vehicle_code ?? '',
                    trim($brand.' '.$model),
                    $v->registration_number ?? '',
                    $v->vin ?? '',
                    $v->status ?? '',
                    $v->availability_status ?? '',
                    (float) ($v->daily_rental_price ?? 0),
                    $v->insurance_expiry?->format('Y-m-d') ?? '',
                    $v->tech_control_expiry?->format('Y-m-d') ?? '',
                    optional($v->created_at)->format('Y-m-d') ?? '',
                ];
            }
        });

        $path = \App\Services\SimpleXlsxWriter::make('Véhicules', [
            'Code',
            'Marque / Modèle',
            'Immatriculation',
            'VIN',
            'Statut',
            'Disponibilité',
            'Tarif/jour (public)',
            'Assurance expire',
            'Visite technique',
            'Ajouté le',
        ], $rows);

        $filename = 'vehicules-'.now()->format('Ymd-His').'.xlsx';

        return response()->download($path, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }
}

