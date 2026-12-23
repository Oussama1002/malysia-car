<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Contract;
use App\Models\ContractDeposit;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Mission;
use App\Models\Payment;
use App\Models\RentalDamageReport;
use App\Models\RentalExtension;
use App\Models\RentalHandoverReport;
use App\Models\Reservation;
use App\Models\ReservationDriver;
use App\Models\CustomerContact;
use App\Models\Vehicle;
use App\Services\AuditLogger;
use App\Services\AuditTrailPresenter;
use App\Services\RentalAvailabilityService;
use App\Services\ReservationInvoiceService;
use App\Support\PaymentMethodNormalizer;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReservationController extends Controller
{
    public function __construct(private readonly RentalAvailabilityService $availability) {}

    private const FLOW = [
        'draft',
        'reserved',
        'confirmed',
        'pickup_scheduled',
        'handed_over',
        'active',
        'extension_requested',
        'return_scheduled',
        'returned',
        'inspection_pending',
        'damage_pending',
        'billing_pending',
        'closed',
        'cancelled',
    ];

    public function index(Request $request): JsonResponse
    {
        $q = Reservation::query()
            ->addSelect(['reservations.*'])
            ->selectSub(
                Contract::withoutGlobalScopes()
                    ->selectRaw('1')
                    ->whereColumn('contracts.customer_id', 'reservations.customer_id')
                    ->whereColumn('contracts.vehicle_id', 'reservations.vehicle_id')
                    ->whereNotIn('contracts.status', ['cancelled', 'terminated'])
                    ->whereNull('contracts.deleted_at')
                    ->limit(1),
                'has_contract'
            )
            ->orderByDesc('created_at');
        if ($status = $request->query('status')) {
            $q->where('status', $status);
        }
        if ($vehicleId = $request->query('vehicle_id')) {
            $q->where('vehicle_id', $vehicleId);
        }
        if ($customerId = $request->query('customer_id')) {
            $q->where('customer_id', $customerId);
        }
        $per = min(100, max(1, (int) $request->query('per_page', 50)));
        $page = $q->paginate($per);

        $items = collect($page->items())->map(function ($r) {
            $arr = $r->toArray();
            $arr['has_contract'] = (bool) $r->has_contract;
            return $arr;
        });

        // Sidebar badge: nouvelles réservations à traiter = statut "reserved"
        // sans contrat actif rattaché (même logique que has_contract).
        $newCount = Reservation::query()
            ->where('status', 'reserved')
            ->whereNotExists(function ($sub) {
                $sub->selectRaw('1')
                    ->from('contracts')
                    ->whereColumn('contracts.customer_id', 'reservations.customer_id')
                    ->whereColumn('contracts.vehicle_id', 'reservations.vehicle_id')
                    ->whereNotIn('contracts.status', ['cancelled', 'terminated'])
                    ->whereNull('contracts.deleted_at');
            })
            ->count();

        return ApiResponse::success($items, [
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'new_count' => $newCount,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            // Client-provided UUID (mobile offline mode) — doubles as an
            // idempotency key when a flush retries a stored request.
            'id' => ['sometimes', 'uuid'],
            'customer_id' => ['required', 'uuid'],
            'vehicle_id' => ['required_without:vehicle_ids', 'nullable', 'uuid'],
            // Draft intentions can shortlist several vehicles in one reservation.
            'vehicle_ids' => ['sometimes', 'array', 'min:1'],
            'vehicle_ids.*' => ['uuid'],
            'reservation_type' => ['required', 'string', 'max:50'],
            'desired_start_at' => ['required', 'date'],
            'desired_end_at' => ['required', 'date'],
            'pickup_address' => ['nullable', 'string', 'max:255'],
            'delivery_address' => ['nullable', 'string', 'max:255'],
            'delivery_latitude' => ['nullable', 'numeric'],
            'delivery_longitude' => ['nullable', 'numeric'],
            'estimated_price' => ['nullable', 'numeric', 'min:0'],
            'daily_rate' => ['nullable', 'numeric', 'min:0'],
            'deposit_amount' => ['nullable', 'numeric', 'min:0'],
            'allowed_km_per_day' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'pickup_location' => ['nullable', 'string', 'max:500'],
            'return_location' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string'],
            'company_id' => ['nullable', 'uuid'],
            'branch_id' => ['nullable', 'uuid'],
            // 'draft' = non-valid intent (non-blocking), 'reserved' = confirmed booking (blocking)
            'is_draft' => ['nullable', 'boolean'],
            // Origin — only 'website_lead' is allowed to carry a tarif
            // forward; everything else is treated as agent-created and
            // must have the price typed on the contract.
            'source' => ['nullable', 'string', 'in:website_lead,manual'],
        ]);

        $isDraft = (bool) ($data['is_draft'] ?? false);

        // Idempotency : un replay de la file d'écritures hors ligne du
        // mobile renvoie la même ligne au lieu d'en créer une seconde.
        if (! empty($data['id'])) {
            $existing = Reservation::withoutGlobalScopes()->find($data['id']);
            if ($existing) {
                return ApiResponse::success(
                    $existing->fresh()->toArray(),
                    null,
                    null,
                    200,
                );
            }
        }

        // Multi-vehicle shortlist only makes sense for drafts; the primary
        // vehicle_id is the first candidate until one is chosen at validation.
        $candidateIds = array_values(array_unique($data['vehicle_ids'] ?? []));
        if ($isDraft && count($candidateIds) > 0) {
            $data['vehicle_id'] = $data['vehicle_id'] ?? $candidateIds[0];
            if (! in_array($data['vehicle_id'], $candidateIds, true)) {
                $data['vehicle_id'] = $candidateIds[0];
            }
        } else {
            $candidateIds = [];
        }

        if (empty($data['vehicle_id'])) {
            return ApiResponse::error('Un véhicule est requis.', 422);
        }

        // Garde même-jour : certains gérants veulent s'assurer d'un délai
        // de préparation (nettoyage, retour véhicule précédent). Quand
        // Paramètres → Réservations désactive `allow_same_day_pickup`,
        // un start = aujourd'hui est refusé — sauf en brouillon.
        if (!($data['is_draft'] ?? false)) {
            $companyId = optional($request->user())->company_id;
            $allowSameDayRaw = \App\Support\CompanyDefaults::get(
                $companyId,
                'reservations.allow_same_day_pickup',
                '1',
            );
            $allowSameDay = !in_array((string) $allowSameDayRaw, ['0', 'false', 'no'], true);
            if (!$allowSameDay) {
                $startDate = \Carbon\Carbon::parse($data['desired_start_at'])->toDateString();
                if ($startDate === now()->toDateString()) {
                    return ApiResponse::error(
                        'La prise en charge le jour même n\'est pas autorisée par les paramètres de l\'agence.',
                        422,
                        ['desired_start_at' => ['same_day_pickup_disabled']],
                    );
                }
            }
        }

        // Garde liste noire. Un client blacklisté ne peut pas ouvrir une
        // nouvelle réservation quand `settings.clients.blacklist_blocks_new_reservations`
        // est actif (défaut : actif — c'est la règle métier d'AGENTS.md §5.1
        // et la cohérence avec la décision crédit, qui bloque déjà).
        $customer = \App\Models\Customer::find($data['customer_id']);
        if ($customer && (bool) $customer->is_blacklisted) {
            $companyId = optional($request->user())->company_id;
            $raw = $companyId
                ? (string) \App\Models\CompanySetting::where('company_id', $companyId)
                    ->where('group', 'clients')
                    ->where('key', 'blacklist_blocks_new_reservations')
                    ->value('value')
                : '1';
            // Vide / absent = règle métier par défaut (ON). '0' explicite éteint.
            $blocks = $raw === '' || $raw === null ? true : !in_array($raw, ['0', 'false', 'no'], true);
            if ($blocks) {
                return ApiResponse::error(
                    'Ce client est sur liste noire — nouvelle réservation refusée.',
                    422,
                    ['customer_id' => ['blacklisted']],
                );
            }
        }

        $r = DB::transaction(function () use ($data, $request, $isDraft, $candidateIds) {
            $startAt = Carbon::parse($data['desired_start_at']);
            $endAt = Carbon::parse($data['desired_end_at']);

            // Only block availability for confirmed (non-draft) reservations
            if (! $isDraft) {
                $this->availability->assertVehicleAvailableWithLock($data['vehicle_id'], $startAt, $endAt);
            }

            $vehicle = Vehicle::find($data['vehicle_id']);
            $companyId = $data['company_id'] ?? $request->user()?->company_id;
            $source = $data['source'] ?? 'manual';

            // Tarif rule: the vehicle's fleet daily_rental_price only feeds
            // the public landing-page quote, so it may fall back into the
            // reservation ONLY when the reservation itself comes from a
            // website lead. Agent-created reservations stay priceless
            // until the price is typed on the contract.
            $vehiclePriceFallback = $source === 'website_lead'
                ? ($vehicle->daily_rental_price ?? null)
                : null;
            $dailyRate = $data['daily_rate'] ?? $vehiclePriceFallback;

            $depositAmount = $data['deposit_amount'] ?? $this->getSetting($companyId, 'contracts', 'default_deposit_mad');
            $allowedKm = $data['allowed_km_per_day'] ?? $this->getSetting($companyId, 'contracts', 'default_km_per_day');

            $days = max(1, (int) ceil($endAt->diffInDays($startAt)));
            $estimatedPrice = $data['estimated_price'] ?? ($dailyRate ? $dailyRate * $days : null);

            return Reservation::query()->create([
                'id' => $data['id'] ?? (string) Str::uuid(),
                'company_id' => $companyId,
                'branch_id' => $data['branch_id'] ?? null,
                'reservation_number' => $this->generateReservationNumber(),
                'customer_id' => $data['customer_id'],
                'vehicle_id' => $data['vehicle_id'],
                ...(count($candidateIds) > 1 && \Schema::hasColumn('reservations', 'candidate_vehicle_ids')
                    ? ['candidate_vehicle_ids' => $candidateIds]
                    : []),
                'reservation_type' => $data['reservation_type'],
                'status' => $isDraft ? 'draft' : 'reserved',
                ...(\Schema::hasColumn('reservations', 'source') ? ['source' => $source] : []),
                'desired_start_at' => $data['desired_start_at'],
                'desired_end_at' => $data['desired_end_at'],
                'pickup_address' => $data['pickup_address'] ?? null,
                'delivery_address' => $data['delivery_address'] ?? null,
                'delivery_latitude' => $data['delivery_latitude'] ?? null,
                'delivery_longitude' => $data['delivery_longitude'] ?? null,
                'estimated_price' => $estimatedPrice,
                'daily_rate' => $dailyRate,
                'deposit_amount' => $depositAmount,
                'allowed_km_per_day' => $allowedKm,
                'payment_method' => PaymentMethodNormalizer::normalize($data['payment_method'] ?? null),
                'pickup_location' => $data['pickup_location'] ?? null,
                'return_location' => $data['return_location'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);
        });

        $initialStatus = $isDraft ? 'draft' : 'reserved';
        AuditLogger::statusChanged($r, 'new', $initialStatus, $request->user(), $request, module: 'rentals');

        // Firm booking → auto-create delivery (start) + pickup (end) missions.
        if ($initialStatus === 'reserved') {
            app(\App\Services\MissionAutomationService::class)->forReservationReserved($r);
        }

        // Auto-create primary driver from customer
        try {
            $customer = \App\Models\Customer::with(['individualProfile', 'contacts'])->find($data['customer_id']);
            if ($customer && $customer->individualProfile) {
                $profile = $customer->individualProfile;
                $phone = CustomerContact::where('customer_id', $customer->id)
                    ->where('contact_type', 'phone')->where('is_primary', true)->value('value')
                    ?? CustomerContact::where('customer_id', $customer->id)
                        ->where('contact_type', 'phone')->value('value');
                $email = CustomerContact::where('customer_id', $customer->id)
                    ->where('contact_type', 'email')->where('is_primary', true)->value('value')
                    ?? CustomerContact::where('customer_id', $customer->id)
                        ->where('contact_type', 'email')->value('value');

                ReservationDriver::query()->create([
                    'id' => (string) Str::uuid(),
                    'reservation_id' => $r->id,
                    'driver_type' => 'primary',
                    'first_name' => $profile->first_name ?? '',
                    'last_name' => $profile->last_name ?? '',
                    'phone' => $phone,
                    'email' => $email,
                    'cin_passport' => $profile->national_id_number ?? $profile->passport_number ?? null,
                    'license_number' => $profile->driving_license_number ?? null,
                    'license_expiry' => $profile->driving_license_expiry ?? null,
                    'is_contract_signer' => true,
                    'is_financially_responsible' => true,
                ]);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('reservation.auto_primary_driver_failed', [
                'reservation_id' => $r->id,
                'error' => $e->getMessage(),
            ]);
        }

        // Send notification
        try {
            $ns = app(\App\Services\NotificationService::class);
            if ($isDraft) {
                $ns->notifyRoles(
                    ['ADMIN', 'DIRECTEUR', 'GESTIONNAIRE_FLOTTE'],
                    'reservation_intent',
                    "Intention de réservation {$r->reservation_number}",
                    "Réservation en attente de confirmation. Véhicule non bloqué — reste disponible.",
                    'rentals',
                    'normal',
                    entity: $r,
                    linkUrl: "/reservations/{$r->id}",
                );
            } else {
                $ns->notifyRoles(
                    ['ADMIN', 'DIRECTEUR', 'GESTIONNAIRE_FLOTTE'],
                    'reservation_confirmed',
                    "Réservation confirmée {$r->reservation_number}",
                    "Véhicule bloqué pour la période demandée.",
                    'rentals',
                    'normal',
                    entity: $r,
                    linkUrl: "/reservations/{$r->id}",
                );
            }
        } catch (\Throwable) {
            // Non-blocking — notification failure shouldn't abort reservation
        }

        return ApiResponse::success($r, null, null, 201);
    }

    /**
     * Convert a draft (non-valid) reservation into a confirmed (valid) one.
     * This locks the vehicle for the period and checks availability.
     */
    public function validateReservation(Request $request, Reservation $reservation): JsonResponse
    {
        if ($reservation->status !== 'draft') {
            return ApiResponse::error('Seules les réservations en brouillon peuvent être validées.', 422);
        }

        $input = $request->validate([
            'vehicle_id' => ['sometimes', 'nullable', 'uuid'],
        ]);

        DB::transaction(function () use ($reservation, $request, $input): void {
            $locked = Reservation::withoutGlobalScopes()
                ->whereKey((string) $reservation->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            // Multi-vehicle intention: the caller picks the definitive vehicle
            // among the shortlisted candidates.
            $chosen = $input['vehicle_id'] ?? null;
            if ($chosen && $chosen !== (string) $locked->vehicle_id) {
                $candidates = (array) ($locked->candidate_vehicle_ids ?? []);
                if ($candidates !== [] && ! in_array($chosen, $candidates, true)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'vehicle_id' => ['Ce véhicule ne fait pas partie des véhicules présélectionnés.'],
                    ]);
                }
                $locked->vehicle_id = $chosen;
            }

            // Now check availability — draft didn't block, so we must verify the slot is free
            $this->availability->assertVehicleAvailableWithLock(
                (string) $locked->vehicle_id,
                Carbon::parse($locked->desired_start_at),
                Carbon::parse($locked->desired_end_at),
                (string) $locked->id
            );

            $locked->save();
            $this->transitionReservation($locked, 'reserved', $request);

            // Firm booking → auto-create delivery (start) + pickup (end) missions.
            app(\App\Services\MissionAutomationService::class)->forReservationReserved($locked);
        });

        // Notify that reservation is now confirmed
        try {
            $ns = app(\App\Services\NotificationService::class);
            $ns->notifyRoles(
                ['ADMIN', 'DIRECTEUR', 'GESTIONNAIRE_FLOTTE'],
                'reservation_validated',
                "Réservation validée {$reservation->reservation_number}",
                "L'intention de réservation a été confirmée. Véhicule désormais bloqué.",
                'rentals',
                'normal',
                entity: $reservation->fresh(),
                linkUrl: "/reservations/{$reservation->id}",
            );
        } catch (\Throwable) {
            // Non-blocking
        }

        return ApiResponse::success($reservation->fresh());
    }

    public function show(Reservation $reservation): JsonResponse
    {
        $reservation->load(['vehicle.brand', 'vehicle.model']);

        // Load customer separately to avoid crash if relationship is broken
        try {
            $reservation->load(['customer']);
        } catch (\Throwable) {
            // customer_id may reference a deleted customer
        }

        $handoverReports = RentalHandoverReport::query()
            ->where('reservation_id', $reservation->id)
            ->orderBy('performed_at')
            ->get();
        $extensions = RentalExtension::query()
            ->where('reservation_id', $reservation->id)
            ->orderByDesc('requested_at')
            ->get();
        $damages = RentalDamageReport::query()
            ->where('reservation_id', $reservation->id)
            ->orderByDesc('created_at')
            ->get();

        // Drivers — table may not exist yet if migration hasn't run
        $drivers = collect();
        try {
            if (\Schema::hasTable('reservation_drivers')) {
                $drivers = ReservationDriver::query()
                    ->where('reservation_id', $reservation->id)
                    ->orderBy('driver_type')
                    ->get();
            }
        } catch (\Throwable) {
            // graceful fallback
        }

        $payments = Payment::query()
            ->where('reservation_id', $reservation->id)
            ->where('status', '!=', 'refunded')
            ->orderByDesc('payment_date')
            ->get();

        // Factures de la réservation : on les retrouve par
        //   (a) invoice.contract_id = contrat lié à la réservation  — chemin
        //       direct, le plus fiable (indexé, pas de parsing JSON);
        //   (b) invoice_lines.metadata.reservation_id = <id>          — repli
        //       pour les factures saisies à la main sans contract_id, et
        //       pour les anciennes factures d'avant la liaison directe.
        $invoices = collect();
        try {
            $contractIdsForReservation = Contract::withoutGlobalScopes()
                ->where(function ($q) use ($reservation) {
                    $q->where('reservation_id', $reservation->id)
                      ->orWhere(function ($qq) use ($reservation) {
                          $qq->where('customer_id', $reservation->customer_id)
                             ->where('vehicle_id', $reservation->vehicle_id)
                             ->whereNotIn('status', ['cancelled', 'rejected', 'expired']);
                      });
                })
                ->pluck('id')
                ->all();

            $invoices = Invoice::query()
                ->where('customer_id', $reservation->customer_id)
                ->where(function ($q) use ($reservation, $contractIdsForReservation) {
                    if (!empty($contractIdsForReservation)) {
                        $q->whereIn('contract_id', $contractIdsForReservation);
                    }
                    $q->orWhereHas('lines', function ($lq) use ($reservation) {
                        $lq->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.reservation_id')) = ?", [$reservation->id]);
                    });
                })
                ->with(['lines', 'allocations.payment', 'customer'])
                ->orderByDesc('issue_date')
                ->get();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('reservation.invoices_lookup_failed', [
                'reservation_id' => $reservation->id,
                'error' => $e->getMessage(),
            ]);
        }

        // Audit trail — raw rows mean nothing to an agent (action_type,
        // before_data, …) so we normalise them through AuditTrailPresenter:
        // French label, status-change detail, field-level diff in `changes[]`.
        $history = [];
        try {
            $rows = DB::table('audit_logs')
                ->where('entity_type', (new Reservation)->getMorphClass())
                ->where('entity_id', $reservation->id)
                ->orderByDesc('created_at')
                ->limit(100)
                ->get();

            $history = (new AuditTrailPresenter)->present($rows);
        } catch (\Throwable) {
            // table might not exist or have different columns
        }

        // Customer/vehicle summary for header
        $customer = $reservation->customer;
        $vehicle = $reservation->vehicle;
        $vehicleName = $vehicle
            ? trim(($vehicle->brand?->name ?? $vehicle->brand_name ?? '') . ' ' . ($vehicle->model?->model_name ?? $vehicle->model?->name ?? $vehicle->model_name ?? ''))
            : null;

        $customerName = null;
        try {
            $customerName = $customer ? $customer->displayName() : null;
        } catch (\Throwable) {
            $customerName = $customer?->customer_code ?? null;
        }

        // Resolve all candidate vehicle names for draft intentions
        $candidateVehicles = [];
        $candidateIds = (array) ($reservation->candidate_vehicle_ids ?? []);
        if (count($candidateIds) > 1) {
            $candidateVehicles = Vehicle::with(['brand', 'model'])
                ->whereIn('id', $candidateIds)
                ->get()
                ->map(fn (Vehicle $v) => [
                    'id' => $v->id,
                    'name' => trim(($v->brand?->name ?? $v->brand_name ?? '') . ' ' . ($v->model?->model_name ?? $v->model?->name ?? $v->model_name ?? '')),
                    'registration' => $v->registration_number,
                ])
                ->values()
                ->all();
        }

        $linkedContract = Contract::withoutGlobalScopes()
            ->where('customer_id', $reservation->customer_id)
            ->where('vehicle_id', $reservation->vehicle_id)
            ->whereNotIn('status', ['cancelled', 'terminated'])
            ->first();

        // Franchises d'assurance (contract_deposits). Sur une base dont les
        // migrations sont en retard la table peut manquer : la fiche doit
        // quand même s'ouvrir.
        $deposits = collect();
        try {
            if (\Schema::hasTable('contract_deposits')) {
                $deposits = ContractDeposit::query()
                    ->where('reservation_id', $reservation->id)
                    ->orderByDesc('collected_at')
                    ->get();
            }
        } catch (\Throwable) {
        }

        return ApiResponse::success([
            'reservation' => $reservation,
            'deposits' => $deposits,
            'customer_name' => $customerName,
            'vehicle_name' => $vehicleName,
            'vehicle_registration' => $vehicle?->registration_number ?? null,
            'candidate_vehicles' => $candidateVehicles,
            'has_contract' => $linkedContract !== null,
            'contract_id' => $linkedContract?->id,
            'contract_number' => $linkedContract?->contract_number,
            'contract_status' => $linkedContract?->status,
            'handover_reports' => $handoverReports,
            'extensions' => $extensions,
            'damage_reports' => $damages,
            'drivers' => $drivers,
            'payments' => $payments,
            'invoices' => $invoices,
            'history' => $history,
            'totals' => $this->buildTotals($reservation, $vehicle, $extensions, $damages, $payments),
        ]);
    }

    public function createMission(Request $request, Reservation $reservation): JsonResponse
    {
        $data = $request->validate([
            'mission_type' => ['required', 'string', 'max:50'],
            'assigned_user_id' => ['nullable', 'uuid'],
            'scheduled_start_at' => ['nullable', 'date'],
            'scheduled_end_at' => ['nullable', 'date'],
            'origin_address' => ['nullable', 'string', 'max:500'],
            'destination_address' => ['nullable', 'string', 'max:500'],
            'pickup_address' => ['nullable', 'string', 'max:500'],
            'dropoff_address' => ['nullable', 'string', 'max:500'],
            'priority' => ['nullable', 'string', 'in:low,normal,high,urgent'],
            'estimated_duration_minutes' => ['nullable', 'integer', 'min:1'],
            'client_id' => ['nullable', 'uuid'],
            'contract_id' => ['nullable', 'uuid'],
            'client_instructions' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string'],
            'status' => ['nullable', 'string', 'in:planned,assigned'],
        ]);

        $m = DB::transaction(function () use ($reservation, $data) {
            $this->transitionReservation($reservation, 'pickup_scheduled');

            $scheduledStart = Carbon::parse($data['scheduled_start_at'] ?? $reservation->desired_start_at);
            $duration = $data['estimated_duration_minutes'] ?? null;
            $scheduledEnd = isset($data['scheduled_end_at'])
                ? Carbon::parse($data['scheduled_end_at'])
                : ($duration ? $scheduledStart->copy()->addMinutes($duration) : $scheduledStart->copy()->addHours(2));

            $hasAgent = ! empty($data['assigned_user_id']);
            $status = $data['status'] ?? ($hasAgent ? 'assigned' : 'planned');

            return Mission::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $reservation->company_id,
                'branch_id' => $reservation->branch_id,
                'reservation_id' => $reservation->id,
                'vehicle_id' => $reservation->vehicle_id,
                'client_id' => $data['client_id'] ?? $reservation->customer_id,
                'contract_id' => $data['contract_id'] ?? null,
                'assigned_user_id' => $data['assigned_user_id'] ?? null,
                'mission_type' => $data['mission_type'],
                'status' => $status,
                'priority' => $data['priority'] ?? 'normal',
                'scheduled_start_at' => $scheduledStart,
                'scheduled_end_at' => $scheduledEnd,
                'estimated_duration_minutes' => $duration,
                'origin_address' => $data['origin_address'] ?? $reservation->pickup_address,
                'destination_address' => $data['destination_address'] ?? $reservation->delivery_address,
                'pickup_address' => $data['pickup_address'] ?? $reservation->pickup_address,
                'dropoff_address' => $data['dropoff_address'] ?? $reservation->delivery_address,
                'client_instructions' => $data['client_instructions'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);
        });

        return ApiResponse::success($m, null, null, 201);
    }

    /** Is the agent free on that day? Missions already assigned (excluding this reservation). */
    public function agentAvailability(Request $request): JsonResponse
    {
        $data = $request->validate([
            'agent_id' => ['required', 'uuid'],
            'scheduled_at' => ['required', 'date'],
            'exclude_reservation_id' => ['nullable', 'uuid'],
        ]);

        $date = Carbon::parse($data['scheduled_at']);
        $conflicts = Mission::query()
            ->where('assigned_user_id', $data['agent_id'])
            ->whereNotIn('status', ['completed', 'failed', 'cancelled'])
            ->whereDate('scheduled_start_at', $date->toDateString())
            ->when($data['exclude_reservation_id'] ?? null, fn ($q, $rid) => $q->where('reservation_id', '!=', $rid))
            ->with('reservation:id,reservation_number')
            ->orderBy('scheduled_start_at')
            ->get(['id', 'mission_type', 'status', 'scheduled_start_at', 'scheduled_end_at', 'reservation_id']);

        return ApiResponse::success([
            'agent_id' => $data['agent_id'],
            'date' => $date->toDateString(),
            'conflicts' => $conflicts,
            'available' => $conflicts->isEmpty(),
        ]);
    }

    public function confirm(Request $request, Reservation $reservation): JsonResponse
    {
        DB::transaction(function () use ($request, $reservation): void {
            $locked = Reservation::withoutGlobalScopes()
                ->whereKey((string) $reservation->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $this->availability->assertVehicleAvailableWithLock(
                (string) $locked->vehicle_id,
                Carbon::parse($locked->desired_start_at),
                Carbon::parse($locked->desired_end_at),
                (string) $locked->id
            );
            $this->transitionReservation($locked, 'confirmed', $request);
        });

        return ApiResponse::success($reservation->fresh());
    }

    public function cancel(Request $request, Reservation $reservation): JsonResponse
    {
        DB::transaction(function () use ($reservation, $request): void {
            $this->transitionReservation($reservation, 'cancelled', $request);

            Mission::query()
                ->where(function ($q) use ($reservation) {
                    $q->where('reservation_id', $reservation->id)
                      ->orWhere(function ($q2) use ($reservation) {
                          $q2->where('vehicle_id', $reservation->vehicle_id)
                             ->whereNotNull('scheduled_start_at')
                             ->whereRaw('scheduled_start_at < ?', [$reservation->desired_end_at])
                             ->whereRaw('COALESCE(scheduled_end_at, scheduled_start_at) > ?', [$reservation->desired_start_at]);
                      });
                })
                ->whereNotIn('status', ['completed', 'failed', 'cancelled'])
                ->update(['status' => 'cancelled']);

            $contracts = Contract::withoutGlobalScopes()
                ->where('customer_id', $reservation->customer_id)
                ->where('vehicle_id', $reservation->vehicle_id)
                ->whereNotIn('status', ['cancelled', 'closed', 'terminated'])
                ->get();

            foreach ($contracts as $contract) {
                $from = $contract->status;
                $contract->status = 'cancelled';
                $contract->save();
                AuditLogger::statusChanged($contract, $from, 'cancelled', $request->user(), $request, module: 'contracts');
            }
        });

        return ApiResponse::success($reservation->fresh());
    }

    public function changeStatus(Request $request, Reservation $reservation): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'string', 'in:'.implode(',', self::FLOW)],
        ]);

        $this->transitionReservation($reservation, $data['status'], $request);

        return ApiResponse::success($reservation->fresh());
    }

    public function destroy(Request $request, Reservation $reservation): JsonResponse
    {
        if (! in_array($reservation->status, ['cancelled', 'draft'], true)) {
            return ApiResponse::error('Seules les réservations annulées ou en brouillon peuvent être supprimées.', 422);
        }

        DB::transaction(function () use ($reservation): void {
            // Delete related records
            RentalHandoverReport::where('reservation_id', $reservation->id)->delete();
            RentalExtension::where('reservation_id', $reservation->id)->delete();
            RentalDamageReport::where('reservation_id', $reservation->id)->delete();
            if (\Schema::hasTable('reservation_drivers')) {
                ReservationDriver::where('reservation_id', $reservation->id)->delete();
            }
            Payment::where('reservation_id', $reservation->id)->update(['reservation_id' => null]);
            $reservation->delete();
        });

        AuditLogger::record(
            action: 'reservation_deleted',
            user: $request->user(),
            entityType: 'reservation',
            entityId: $reservation->id,
            module: 'rentals',
        );

        return ApiResponse::success(null, ['message' => 'Réservation supprimée.']);
    }

    public function update(Request $request, Reservation $reservation): JsonResponse
    {
        $data = $request->validate([
            'customer_id' => ['sometimes', 'uuid'],
            'vehicle_id' => ['sometimes', 'uuid'],
            'reservation_type' => ['sometimes', 'string', 'max:50'],
            'desired_start_at' => ['sometimes', 'date'],
            'desired_end_at' => ['sometimes', 'date'],
            'pickup_address' => ['nullable', 'string', 'max:255'],
            'delivery_address' => ['nullable', 'string', 'max:255'],
            'pickup_location' => ['nullable', 'string', 'max:500'],
            'return_location' => ['nullable', 'string', 'max:500'],
            'delivery_latitude' => ['nullable', 'numeric'],
            'delivery_longitude' => ['nullable', 'numeric'],
            'estimated_price' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'notes' => ['nullable', 'string'],
            'status' => ['sometimes', 'string', \Illuminate\Validation\Rule::in(self::FLOW)],
        ]);

        if (isset($data['payment_method'])) {
            $data['payment_method'] = PaymentMethodNormalizer::normalize($data['payment_method']);
        }

        $previousStatus = null;
        // Snapshot the fields we're about to touch so AuditTrailPresenter can
        // render a real "ancien → nouveau" diff instead of an empty before.
        $beforeSnapshot = [];

        DB::transaction(function () use ($reservation, $data, $request, &$previousStatus, &$beforeSnapshot): void {
            $locked = Reservation::withoutGlobalScopes()
                ->whereKey((string) $reservation->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $previousStatus = $locked->status;
            $beforeSnapshot = collect($data)
                ->mapWithKeys(fn ($_, $k) => [$k => $locked->getAttribute($k)])
                ->all();

            $blocking = RentalAvailabilityService::blockingReservationStatuses();
            $entersBlocking = isset($data['status'])
                && in_array($data['status'], $blocking, true)
                && ! in_array($locked->status, $blocking, true);

            if (isset($data['vehicle_id']) || isset($data['desired_start_at']) || isset($data['desired_end_at']) || $entersBlocking) {
                $vehicleId = $data['vehicle_id'] ?? $locked->vehicle_id;
                $startAt = Carbon::parse($data['desired_start_at'] ?? $locked->desired_start_at);
                $endAt = Carbon::parse($data['desired_end_at'] ?? $locked->desired_end_at);
                $this->availability->assertVehicleAvailableWithLock(
                    (string) $vehicleId,
                    $startAt,
                    $endAt,
                    (string) $locked->id
                );
            }

            $locked->fill($data);
            $locked->save();
        });

        if (isset($data['status']) && $previousStatus !== null && $previousStatus !== $data['status']) {
            AuditLogger::statusChanged($reservation->fresh(), $previousStatus, $data['status'], $request->user(), $request, module: 'rentals');
            // statusChanged already recorded the transition; drop it from the
            // generic updated() row so the journal doesn't show it twice.
            unset($data['status'], $beforeSnapshot['status']);
        }

        if (! empty($data)) {
            AuditLogger::updated(
                $reservation->fresh(),
                $request->user(),
                before: $beforeSnapshot,
                after: $data,
                request: $request,
            );
        }

        return ApiResponse::success($reservation->fresh());
    }

    /**
     * Alias for return handover flow (client-facing "return rental").
     */
    public function rentalReturn(Request $request, Reservation $reservation): JsonResponse
    {
        return $this->handoverReturn($request, $reservation);
    }

    public function handoverPickup(Request $request, Reservation $reservation): JsonResponse
    {
        $data = $request->validate([
            'odometer' => ['nullable', 'numeric', 'min:0'],
            'fuel_level' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'condition_notes' => ['nullable', 'string'],
            'checklist' => ['nullable', 'array'],
            'photos' => ['nullable', 'array'],
            'signature' => ['nullable', 'string'],
            'contract_id' => ['nullable', 'uuid'],
        ]);

        // The franchise is the agency's guarantee: no vehicle leaves without it.
        $contract = Contract::query()
            ->where('reservation_id', $reservation->id)
            ->whereNotIn('status', ['cancelled', 'rejected', 'expired'])
            ->orderByDesc('created_at')
            ->first();
        $franchiseDue = (float) ($contract->deposit_amount ?? 0);
        if ($franchiseDue > 0) {
            $held = ContractDeposit::query()
                ->where('reservation_id', $reservation->id)
                ->where('status', ContractDeposit::STATUS_HELD)
                ->sum('amount');
            if ((float) $held <= 0) {
                return ApiResponse::error(
                    'Franchise d\'assurance non encaissée ('.number_format($franchiseDue, 2, ',', ' ').' MAD). Enregistrez-la avant de remettre le véhicule.',
                    422,
                );
            }
        }

        $report = DB::transaction(function () use ($reservation, $data, $request) {
            $this->transitionReservation($reservation, 'handed_over', $request);
            $this->transitionReservation($reservation, 'active', $request);

            return RentalHandoverReport::query()->create([
                'id' => (string) Str::uuid(),
                'vehicle_id' => $reservation->vehicle_id,
                'customer_id' => $reservation->customer_id,
                'reservation_id' => $reservation->id,
                'contract_id' => $data['contract_id'] ?? null,
                'handover_type' => 'pickup',
                'odometer' => $data['odometer'] ?? null,
                'fuel_level' => $data['fuel_level'] ?? null,
                'condition_notes' => $data['condition_notes'] ?? null,
                'checklist' => $data['checklist'] ?? null,
                'photos' => $data['photos'] ?? null,
                'signature' => $data['signature'] ?? null,
                'performed_by' => $request->user()?->id,
                'performed_at' => now(),
            ]);
        });

        // Dépose une entrée dédiée dans le journal — les status_changed seuls
        // ne nomment pas l'opération de check-in dans la timeline.
        AuditLogger::record(
            action: 'check_in',
            user: $request->user(),
            entityType: $reservation->getMorphClass(),
            entityId: $reservation->id,
            module: 'rentals',
            after: [
                'odometer' => $data['odometer'] ?? null,
                'fuel_level' => $data['fuel_level'] ?? null,
            ],
            request: $request,
            label: 'Check-in effectué',
        );

        return ApiResponse::success($report, null, null, 201);
    }

    public function requestExtension(Request $request, Reservation $reservation): JsonResponse
    {
        $data = $request->validate([
            'new_end_at' => ['required', 'date', 'after:now'],
            'additional_amount' => ['nullable', 'numeric', 'min:0'],
            'contract_id' => ['nullable', 'uuid'],
            'notes' => ['nullable', 'string'],
        ]);

        $newEnd = Carbon::parse($data['new_end_at']);
        $oldEnd = Carbon::parse($reservation->desired_end_at);

        $ext = DB::transaction(function () use ($reservation, $data, $newEnd, $oldEnd, $request): mixed {
            $locked = Reservation::withoutGlobalScopes()
                ->whereKey((string) $reservation->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $this->availability->assertVehicleAvailableWithLock(
                (string) $locked->vehicle_id,
                Carbon::parse($locked->desired_start_at),
                $newEnd,
                (string) $locked->id
            );
            $this->transitionReservation($locked, 'extension_requested', $request);
            $locked->desired_end_at = $newEnd;
            $locked->save();

            return RentalExtension::query()->create([
                'id' => (string) Str::uuid(),
                'reservation_id' => $locked->id,
                'contract_id' => $data['contract_id'] ?? null,
                'old_end_at' => $oldEnd,
                'new_end_at' => $newEnd,
                'additional_amount' => $data['additional_amount'] ?? 0,
                'status' => 'applied',
                'requested_by' => $request->user()?->id,
                'requested_at' => now(),
                'resolved_at' => now(),
                'resolved_by' => $request->user()?->id,
                'notes' => $data['notes'] ?? null,
            ]);
        });

        AuditLogger::record(
            action: 'extension_applied',
            user: $request->user(),
            entityType: $reservation->getMorphClass(),
            entityId: $reservation->id,
            module: 'rentals',
            before: ['desired_end_at' => (string) $oldEnd],
            after: [
                'desired_end_at' => (string) $newEnd,
                'additional_amount' => $data['additional_amount'] ?? 0,
            ],
            request: $request,
            label: 'Prolongation appliquée',
        );

        return ApiResponse::success($ext, null, null, 201);
    }

    public function handoverReturn(Request $request, Reservation $reservation): JsonResponse
    {
        $data = $request->validate([
            'odometer' => ['nullable', 'numeric', 'min:0'],
            'fuel_level' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'condition_notes' => ['nullable', 'string'],
            'checklist' => ['nullable', 'array'],
            'photos' => ['nullable', 'array'],
            'signature' => ['nullable', 'string'],
            'contract_id' => ['nullable', 'uuid'],
        ]);

        $report = DB::transaction(function () use ($reservation, $data, $request) {
            $this->transitionReservation($reservation, 'returned', $request);
            $this->transitionReservation($reservation, 'inspection_pending', $request);

            $r = RentalHandoverReport::query()->create([
                'id' => (string) Str::uuid(),
                'vehicle_id' => $reservation->vehicle_id,
                'customer_id' => $reservation->customer_id,
                'reservation_id' => $reservation->id,
                'contract_id' => $data['contract_id'] ?? null,
                'handover_type' => 'return',
                'odometer' => $data['odometer'] ?? null,
                'fuel_level' => $data['fuel_level'] ?? null,
                'condition_notes' => $data['condition_notes'] ?? null,
                'checklist' => $data['checklist'] ?? null,
                'photos' => $data['photos'] ?? null,
                'signature' => $data['signature'] ?? null,
                'performed_by' => $request->user()?->id,
                'performed_at' => now(),
            ]);

            return $r;
        });

        AuditLogger::record(
            action: 'check_out',
            user: $request->user(),
            entityType: $reservation->getMorphClass(),
            entityId: $reservation->id,
            module: 'rentals',
            after: [
                'odometer' => $data['odometer'] ?? null,
                'fuel_level' => $data['fuel_level'] ?? null,
            ],
            request: $request,
            label: 'Check-out effectué',
        );

        return ApiResponse::success($report, null, null, 201);
    }

    public function damageReport(Request $request, Reservation $reservation): JsonResponse
    {
        $data = $request->validate([
            'damage_type' => ['required', 'string', 'max:50'],
            'description' => ['nullable', 'string'],
            'estimated_cost' => ['nullable', 'numeric', 'min:0'],
            'final_cost' => ['nullable', 'numeric', 'min:0'],
            'responsible_party' => ['nullable', 'string', 'max:30'],
            'status' => ['nullable', 'string', 'max:30'],
        ]);

        $row = DB::transaction(function () use ($reservation, $data, $request) {
            $this->transitionReservation($reservation, 'damage_pending', $request);

            return RentalDamageReport::query()->create([
                'id' => (string) Str::uuid(),
                'reservation_id' => $reservation->id,
                'vehicle_id' => $reservation->vehicle_id,
                'customer_id' => $reservation->customer_id,
                'damage_type' => $data['damage_type'],
                'description' => $data['description'] ?? null,
                'estimated_cost' => $data['estimated_cost'] ?? 0,
                'final_cost' => $data['final_cost'] ?? null,
                'responsible_party' => $data['responsible_party'] ?? 'customer',
                'status' => $data['status'] ?? 'open',
            ]);
        });

        return ApiResponse::success($row, null, null, 201);
    }

    public function closeBilling(Request $request, Reservation $reservation): JsonResponse
    {
        $data = $request->validate([
            'issue_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date'],
            'currency_code' => ['nullable', 'string', 'size:3'],
        ]);

        $invoice = DB::transaction(function () use ($reservation, $data, $request) {
            $this->transitionReservation($reservation, 'billing_pending', $request);

            $base = (float) ($reservation->estimated_price ?? 0);
            $extensions = (float) RentalExtension::query()
                ->where('reservation_id', $reservation->id)
                ->where('status', 'applied')
                ->sum('additional_amount');
            $damages = (float) RentalDamageReport::query()
                ->where('reservation_id', $reservation->id)
                ->sum(DB::raw('COALESCE(final_cost, estimated_cost)'));
            $total = max(0, $base + $extensions + $damages);

            $invoice = Invoice::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $reservation->company_id,
                'branch_id' => $reservation->branch_id,
                'invoice_number' => $this->generateRentalInvoiceNumber(),
                'invoice_type' => 'service',
                'customer_id' => $reservation->customer_id,
                'contract_id' => null,
                'issue_date' => $data['issue_date'] ?? now()->toDateString(),
                'due_date' => $data['due_date'] ?? now()->addDays(7)->toDateString(),
                'currency_code' => $data['currency_code'] ?? 'MAD',
                'status' => 'draft',
                'created_by' => $request->user()?->id,
            ]);

            InvoiceLine::query()->create([
                'id' => (string) Str::uuid(),
                'invoice_id' => $invoice->id,
                'position' => 1,
                'line_type' => 'service',
                'description' => 'Clôture location '.$reservation->reservation_number,
                'quantity' => 1,
                'unit_price' => $total,
                'discount_amount' => 0,
                'tax_rate' => 0,
                'tax_amount' => 0,
                'line_total' => $total,
                'metadata' => [
                    'reservation_id' => $reservation->id,
                    'base_amount' => $base,
                    'extensions' => $extensions,
                    'damages' => $damages,
                ],
            ]);
            $invoice->refresh();
            $invoice->recalculateTotals();
            $invoice->save();

            RentalDamageReport::query()
                ->where('reservation_id', $reservation->id)
                ->whereNull('linked_invoice_id')
                ->update(['linked_invoice_id' => $invoice->id, 'status' => 'invoiced']);

            $this->transitionReservation($reservation, 'closed', $request);

            return $invoice;
        });

        return ApiResponse::success($invoice->fresh('lines'), null, null, 201);
    }

    // ── Driver CRUD ──────────────────────────────────────────────────────

    /**
     * Idempotent: create-or-return an issued invoice for the reservation total
     * (does not close the reservation) so the payment form has a facture.
     */
    public function ensureInvoice(Request $request, Reservation $reservation, ReservationInvoiceService $invoices): JsonResponse
    {
        $invoice = $invoices->ensure($reservation, $request->user()?->id);

        return ApiResponse::success($invoice->fresh('lines'));
    }

    public function storeDriver(Request $request, Reservation $reservation): JsonResponse
    {
        $data = $request->validate([
            'driver_type'              => ['sometimes', 'string', 'in:primary,secondary'],
            'first_name'               => ['required', 'string', 'max:100'],
            'last_name'                => ['required', 'string', 'max:100'],
            'phone'                    => ['nullable', 'string', 'max:30'],
            'email'                    => ['nullable', 'email', 'max:255'],
            'cin_passport'             => ['nullable', 'string', 'max:50'],
            'license_number'           => ['nullable', 'string', 'max:50'],
            'license_expiry'           => ['nullable', 'date'],
            'relationship'             => ['nullable', 'string', 'max:50'],
            'is_contract_signer'       => ['nullable', 'boolean'],
            'is_financially_responsible' => ['nullable', 'boolean'],
        ]);

        $this->assertSecondDriverLicense($reservation, $data);

        $driver = ReservationDriver::query()->create([
            'id'             => (string) Str::uuid(),
            'reservation_id' => $reservation->id,
            ...$data,
        ]);

        return ApiResponse::success($driver, null, null, 201);
    }

    public function updateDriver(Request $request, Reservation $reservation, string $driverId): JsonResponse
    {
        $driver = ReservationDriver::query()
            ->where('reservation_id', $reservation->id)
            ->where('id', $driverId)
            ->firstOrFail();

        $data = $request->validate([
            'driver_type'              => ['sometimes', 'string', 'in:primary,secondary'],
            'first_name'               => ['sometimes', 'string', 'max:100'],
            'last_name'                => ['sometimes', 'string', 'max:100'],
            'phone'                    => ['nullable', 'string', 'max:30'],
            'email'                    => ['nullable', 'email', 'max:255'],
            'cin_passport'             => ['nullable', 'string', 'max:50'],
            'license_number'           => ['nullable', 'string', 'max:50'],
            'license_expiry'           => ['nullable', 'date'],
            'relationship'             => ['nullable', 'string', 'max:50'],
            'is_contract_signer'       => ['nullable', 'boolean'],
            'is_financially_responsible' => ['nullable', 'boolean'],
        ]);

        $merged = array_merge($driver->toArray(), $data);
        $this->assertSecondDriverLicense($reservation, $merged);

        $driver->fill($data);
        $driver->save();

        return ApiResponse::success($driver);
    }

    /**
     * clients.require_second_driver_license : si activé, un conducteur
     * secondaire doit avoir un numéro de permis renseigné.
     */
    private function assertSecondDriverLicense(Reservation $reservation, array $data): void
    {
        $require = (string) \App\Support\CompanyDefaults::get(
            $reservation->company_id,
            'clients.require_second_driver_license',
            '0',
        ) === '1';
        if (! $require) {
            return;
        }
        $type = $data['driver_type'] ?? 'primary';
        if ($type !== 'secondary') {
            return;
        }
        $license = trim((string) ($data['license_number'] ?? ''));
        if ($license === '') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'license_number' => [__('Numéro de permis obligatoire pour un conducteur secondaire.')],
            ]);
        }
    }

    public function destroyDriver(Request $request, Reservation $reservation, string $driverId): JsonResponse
    {
        $driver = ReservationDriver::query()
            ->where('reservation_id', $reservation->id)
            ->where('id', $driverId)
            ->firstOrFail();

        $driver->delete();

        return ApiResponse::success(null, null, 'Driver removed.');
    }

    // ── Status transitions ─────────────────────────────────────────────

    private function transitionReservation(Reservation $reservation, string $to, ?Request $request = null): void
    {
        if (! in_array($to, self::FLOW, true)) {
            abort(422, 'Invalid rental status transition target.');
        }
        $from = (string) $reservation->status;
        if ($from === $to) {
            return;
        }
        $reservation->status = $to;
        $reservation->save();
        AuditLogger::statusChanged($reservation, $from, $to, $request?->user(), $request, module: 'rentals');
    }

    private function generateReservationNumber(): string
    {
        $latest = Reservation::query()
            ->where('reservation_number', 'like', 'RSV-%')
            ->orderByRaw("CAST(SUBSTRING(reservation_number, 5) AS UNSIGNED) DESC")
            ->value('reservation_number');

        $seq = 1;
        if ($latest && preg_match('/^RSV-(\d+)$/', $latest, $m)) {
            $seq = (int) $m[1] + 1;
        }

        return 'RSV-' . str_pad($seq, 4, '0', STR_PAD_LEFT);
    }

    private function generateRentalInvoiceNumber(): string
    {
        $latest = Invoice::query()
            ->where('invoice_number', 'like', 'FAC-%')
            ->orderByRaw("CAST(SUBSTRING(invoice_number, 5) AS UNSIGNED) DESC")
            ->value('invoice_number');

        $seq = 1;
        if ($latest && preg_match('/^FAC-(\d+)$/', $latest, $m)) {
            $seq = (int) $m[1] + 1;
        }

        return 'FAC-' . str_pad($seq, 4, '0', STR_PAD_LEFT);
    }

    private function buildTotals(Reservation $reservation, ?Vehicle $vehicle, $extensions, $damages, $payments): array
    {
        $companyId = $reservation->company_id;

        // Days
        $days = 1;
        if ($reservation->desired_start_at && $reservation->desired_end_at) {
            $days = max(1, (int) ceil(
                Carbon::parse($reservation->desired_end_at)->diffInDays(Carbon::parse($reservation->desired_start_at))
            ));
        }

        // The linked contract (if any) is the single source of truth for the
        // economic terms: Montant total = monthly_payment × duration_months,
        // Tarif / jour = that total ÷ days, Franchise = deposit_amount,
        // Kilométrage = allowed_km. The reservation stops shaping its own
        // numbers once a contract exists so the two views can't drift.
        $linkedContract = Contract::withoutGlobalScopes()
            ->where('customer_id', $reservation->customer_id)
            ->where('vehicle_id', $reservation->vehicle_id)
            ->whereNotIn('status', ['cancelled', 'terminated'])
            ->orderByDesc('created_at')
            ->first();

        // Tarif rule: the vehicle's fleet daily_rental_price only feeds the
        // public landing-page quote. On the reservation detail it must NEVER
        // leak as the daily rate or the estimated price — otherwise the
        // detail header shows a tarif / montant total that was never agreed
        // with the client. Fall back to the vehicle ONLY when the reservation
        // itself came from a website lead (source='website_lead'). Everything
        // else is tarif-less until the agent sets it on the contract.
        $allowVehicleFallback = $reservation->source === 'website_lead';
        $vehicleFallback = $allowVehicleFallback ? (float) ($vehicle->daily_rental_price ?? 0) : 0.0;

        // Estimated price (Montant total): the contract's base_amount is the
        // single source of truth once a contract exists. It is computed by
        // the wizard as monthly × months for long rentals AND as daily × days
        // for Location Courte Durée (where duration_months is 0), so reading
        // monthly_payment × duration_months here under-reported LCD rentals
        // to 0. Fall back to the monthly × duration product only when the
        // base_amount isn't set, and finally to the reservation's own
        // estimated_price for truly contract-less reservations.
        $contractTotal = null;
        if ($linkedContract) {
            $base = (float) ($linkedContract->base_amount ?? 0);
            if ($base > 0) {
                $contractTotal = $base;
            } else {
                $monthly = (float) ($linkedContract->monthly_payment ?? 0);
                $duration = (int) ($linkedContract->duration_months ?? 0);
                if ($monthly > 0 && $duration > 0) {
                    $contractTotal = $monthly * $duration;
                }
            }
        }
        $estimatedPrice = (float) ($contractTotal
            ?? $reservation->estimated_price
            ?? 0);

        // Daily rate: contract total ÷ days first (so the two numbers stay
        // consistent), then stored reservation daily_rate, then website-lead
        // vehicle fallback.
        $dailyRate = (float) (
            ($contractTotal !== null && $days > 0 ? $contractTotal / $days : null)
                ?? $reservation->daily_rate
                ?? $vehicleFallback
        );

        // If we still have no estimated price but we do have a daily rate,
        // derive the total from it (legacy website-lead reservations).
        if ($estimatedPrice <= 0 && $dailyRate > 0) {
            $estimatedPrice = $dailyRate * $days;
        }

        // Deposit: contract > reservation > company setting
        $deposit = (float) (
            ($linkedContract?->deposit_amount)
                ?? $reservation->deposit_amount
                ?? $this->getSetting($companyId, 'contracts', 'default_deposit_mad')
                ?? 0
        );

        // Allowed km (par jour) : le contrat stocke un volume TOTAL
        // (kmInclMonth × durationMonths), donc on divise par les jours. Les
        // 0 explicites sortent du chaînage ?? ("0 ?? …" aurait figé la
        // valeur à zéro et le KPI aurait affiché "—").
        $contractAllowedTotal = $linkedContract?->allowed_km;
        $contractAllowedPerDay = ($contractAllowedTotal && $days > 0)
            ? ((float) $contractAllowedTotal / $days)
            : null;
        $settingKm = $this->getSetting($companyId, 'contracts', 'default_km_per_day');
        $allowedKm = (float) (
            ($contractAllowedPerDay ?: null)
                ?? ($reservation->allowed_km_per_day ?: null)
                ?? ((float) $settingKm ?: null)
                ?? 250
        );

        $extensionsTotal = (float) $extensions->where('status', 'applied')->sum('additional_amount');
        $damagesTotal = (float) $damages->sum(fn ($d) => $d->final_cost ?? $d->estimated_cost ?? 0);
        // 'caution' is the Franchise d'assurance — it belongs to the deposit
        // bucket, not to Payé (location). If we lump it in with the rent, the
        // Solde restant drops artificially the moment the client hands over
        // the franchise. Split the sum so the UI can show each separately.
        // Les flux sinistre (franchise retenue, indemnité, recouvrement) ne
        // règlent pas la location non plus — même exclusion que la caution.
        $paidTotal = (float) $payments
            ->filter(fn ($p) => ! in_array((string) ($p->payment_type ?? ''), Payment::NON_RENT_TYPES, true))
            ->sum('amount');
        $depositPaid = (float) $payments
            ->filter(fn ($p) => (string) ($p->payment_type ?? '') === 'caution')
            ->sum('amount');
        // Part de la franchise retenue sur un sinistre (AccidentFinanceService).
        $depositWithheld = (float) $payments
            ->filter(fn ($p) => (string) ($p->payment_type ?? '') === 'deductible_withholding')
            ->sum('amount');

        return [
            'estimated_price' => $estimatedPrice,
            'extensions_total' => $extensionsTotal,
            'damages_total' => $damagesTotal,
            'paid' => $paidTotal,
            'deposit_amount' => $deposit,
            'deposit_paid' => $depositPaid,
            'deposit_withheld' => $depositWithheld,
            'allowed_km' => $allowedKm,
            'daily_rate' => $dailyRate,
            'days' => $days,
        ];
    }

    private function getSetting(?string $companyId, string $group, string $key): ?string
    {
        if (!$companyId) {
            return null;
        }
        return \App\Models\CompanySetting::where('company_id', $companyId)
            ->where('group', $group)
            ->where('key', $key)
            ->value('value');
    }

    /** GET /v1/reservations/export.xlsx — honors index() filters. */
    public function export(Request $request)
    {
        $q = Reservation::query()->with([
            'customer.individualProfile',
            'customer.companyProfile',
            'vehicle.brand',
            'vehicle.model',
        ]);

        if ($status = $request->query('status')) {
            $q->where('status', $status);
        }
        if ($vehicleId = $request->query('vehicle_id')) {
            $q->where('vehicle_id', $vehicleId);
        }
        if ($customerId = $request->query('customer_id')) {
            $q->where('customer_id', $customerId);
        }

        $rows = [];
        $q->orderByDesc('created_at')->limit(10000)->chunk(500, function ($chunk) use (&$rows) {
            foreach ($chunk as $r) {
                $cust = $r->customer;
                $ind = $cust?->individualProfile;
                $comp = $cust?->companyProfile;
                $customerName = $ind
                    ? trim(($ind->first_name ?? '').' '.($ind->last_name ?? ''))
                    : (($comp->trade_name ?? null) ?: ($comp->legal_name ?? ''));
                $v = $r->vehicle;
                $vehicle = $v
                    ? trim(($v->brand?->name ?? $v->brand_name ?? '').' '.($v->model?->model_name ?? $v->model?->name ?? $v->model_name ?? ''))
                    : '';
                $plate = $v?->registration_number ?? '';
                $rows[] = [
                    $r->reservation_number,
                    $r->reservation_type ?? '',
                    $r->status,
                    $r->source ?? '',
                    $customerName ?: ($cust?->customer_code ?? ''),
                    $vehicle,
                    $plate,
                    $r->desired_start_at ? \Carbon\Carbon::parse($r->desired_start_at)->format('Y-m-d H:i') : '',
                    $r->desired_end_at ? \Carbon\Carbon::parse($r->desired_end_at)->format('Y-m-d H:i') : '',
                    (float) ($r->daily_rate ?? 0),
                    (int) ($r->allowed_km_per_day ?? 0),
                    (float) ($r->deposit_amount ?? 0),
                    (float) ($r->estimated_price ?? 0),
                    $r->pickup_address ?? '',
                    $r->delivery_address ?? '',
                    optional($r->created_at)->format('Y-m-d H:i'),
                ];
            }
        });

        $path = \App\Services\SimpleXlsxWriter::make('Réservations', [
            'N° réservation',
            'Type',
            'Statut',
            'Origine',
            'Client',
            'Véhicule',
            'Immatriculation',
            'Début',
            'Fin',
            'Tarif/jour',
            'Km autorisés/jour',
            "Franchise d'assurance",
            'Prix estimé',
            'Adresse de prise',
            'Adresse de restitution',
            'Créé le',
        ], $rows);

        $filename = 'reservations-'.now()->format('Ymd-His').'.xlsx';

        return response()->download($path, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }
}

