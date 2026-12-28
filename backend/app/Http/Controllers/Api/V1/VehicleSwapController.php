<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Contract;
use App\Models\Mission;
use App\Models\Reservation;
use App\Models\Vehicle;
use App\Models\VehicleSwapRequest;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use App\Services\RentalAvailabilityService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class VehicleSwapController extends Controller
{
    public function __construct(
        private readonly RentalAvailabilityService $availability,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * List swap requests for a contract or reservation.
     */
    public function index(Request $request): JsonResponse
    {
        $q = VehicleSwapRequest::query()
            ->with([
                'oldVehicle.brand', 'oldVehicle.model',
                'newVehicle.brand', 'newVehicle.model',
                'requestedByUser:id,first_name,last_name,email',
                'resolvedByUser:id,first_name,last_name,email',
            ])
            ->orderByDesc('requested_at');

        if ($contractId = $request->query('contract_id')) {
            $q->where('contract_id', $contractId);
        }
        if ($reservationId = $request->query('reservation_id')) {
            $q->where('reservation_id', $reservationId);
        }
        if ($status = $request->query('status')) {
            $q->where('status', $status);
        }

        return ApiResponse::success($q->limit(100)->get());
    }

    /**
     * Create a swap request (pending approval).
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'contract_id' => ['nullable', 'uuid'],
            'reservation_id' => ['nullable', 'uuid'],
            'new_vehicle_id' => ['required', 'uuid'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        if (empty($data['contract_id']) && empty($data['reservation_id'])) {
            return ApiResponse::error('Un contrat ou une réservation est requis.', 422);
        }

        // Resolve source entity
        $customerId = null;
        $oldVehicleId = null;
        $companyId = null;
        $startAt = null;
        $endAt = null;

        if (!empty($data['contract_id'])) {
            $contract = Contract::findOrFail($data['contract_id']);
            $customerId = $contract->customer_id;
            $oldVehicleId = $contract->vehicle_id;
            $companyId = $contract->company_id;
            $startAt = $contract->start_date;
            $endAt = $contract->end_date ?? Carbon::parse($contract->start_date)->addMonths($contract->duration_months ?? 12)->toDateString();
        } elseif (!empty($data['reservation_id'])) {
            $reservation = Reservation::findOrFail($data['reservation_id']);
            $customerId = $reservation->customer_id;
            $oldVehicleId = $reservation->vehicle_id;
            $companyId = $reservation->company_id;
            $startAt = $reservation->desired_start_at;
            $endAt = $reservation->desired_end_at;
        }

        if ($oldVehicleId === $data['new_vehicle_id']) {
            return ApiResponse::error('Le nouveau véhicule doit être différent de l\'actuel.', 422);
        }

        $swap = VehicleSwapRequest::create([
            'id' => (string) Str::uuid(),
            'company_id' => $companyId,
            'contract_id' => $data['contract_id'] ?? null,
            'reservation_id' => $data['reservation_id'] ?? null,
            'customer_id' => $customerId,
            'old_vehicle_id' => $oldVehicleId,
            'new_vehicle_id' => $data['new_vehicle_id'],
            'status' => 'pending',
            'reason' => $data['reason'] ?? null,
            'requested_by' => $request->user()?->id,
            'requested_at' => now(),
        ]);

        // Notify admins
        try {
            $this->notifications->notifyRoles(
                ['ADMIN', 'DIRECTEUR', 'GESTIONNAIRE_FLOTTE'],
                'vehicle_swap_requested',
                'Demande de changement de véhicule',
                "Un changement de véhicule a été demandé. Motif : " . ($data['reason'] ?? 'Non précisé'),
                'fleet',
                'normal',
                entity: $swap,
            );
        } catch (\Throwable) {}

        AuditLogger::record(
            action: 'vehicle_swap_requested',
            user: $request->user(),
            entityType: $swap->getMorphClass(),
            entityId: $swap->id,
            module: 'fleet',
            after: ['old_vehicle_id' => $oldVehicleId, 'new_vehicle_id' => $data['new_vehicle_id']],
        );

        return ApiResponse::success($swap->load(['oldVehicle.brand', 'oldVehicle.model', 'newVehicle.brand', 'newVehicle.model']), null, null, 201);
    }

    /**
     * Instant swap — approve immediately (admin action).
     */
    public function approveInstant(Request $request): JsonResponse
    {
        $data = $request->validate([
            'contract_id' => ['nullable', 'uuid'],
            'reservation_id' => ['nullable', 'uuid'],
            'new_vehicle_id' => ['required', 'uuid'],
            'reason' => ['nullable', 'string', 'max:500'],
            // Tarif JOURNALIER du nouveau véhicule (saisi par l'agent).
            // `new_rate` est l'ancien nom, envoyé par l'app mobile.
            'new_daily_rate' => ['nullable', 'numeric', 'min:0'],
            'new_rate' => ['nullable', 'numeric', 'min:0'],
            'note' => ['nullable', 'string', 'max:1000'],
            'create_missions' => ['nullable', 'boolean'],
            'old_vehicle_recovered' => ['nullable', 'boolean'],
            'financial_action' => ['nullable', 'string', 'in:charge,free_upgrade,refund,ignore'],
        ]);

        if (empty($data['contract_id']) && empty($data['reservation_id'])) {
            return ApiResponse::error('Un contrat ou une réservation est requis.', 422);
        }

        $newDailyRate = isset($data['new_daily_rate']) ? (float) $data['new_daily_rate']
            : (isset($data['new_rate']) ? (float) $data['new_rate'] : null);
        $pricing = null;

        $swap = DB::transaction(function () use ($data, $request, $newDailyRate, &$pricing) {
            $customerId = null;
            $oldVehicleId = null;
            $companyId = null;
            $startAt = null;
            $endAt = null;

            if (!empty($data['contract_id'])) {
                $contract = Contract::lockForUpdate()->findOrFail($data['contract_id']);
                $customerId = $contract->customer_id;
                $oldVehicleId = $contract->vehicle_id;
                $companyId = $contract->company_id;
                $startAt = $contract->start_date;
                $endAt = $contract->end_date ?? Carbon::parse($contract->start_date)->addMonths($contract->duration_months ?? 12)->toDateString();
            } elseif (!empty($data['reservation_id'])) {
                $reservation = Reservation::withoutGlobalScopes()->lockForUpdate()->findOrFail($data['reservation_id']);
                $customerId = $reservation->customer_id;
                $oldVehicleId = $reservation->vehicle_id;
                $companyId = $reservation->company_id;
                $startAt = $reservation->desired_start_at;
                $endAt = $reservation->desired_end_at;
            }

            if ($oldVehicleId === $data['new_vehicle_id']) {
                abort(422, 'Le nouveau véhicule doit être différent.');
            }

            // Check availability of new vehicle
            $this->availability->assertVehicleAvailableWithLock(
                $data['new_vehicle_id'],
                Carbon::parse($startAt),
                Carbon::parse($endAt),
                $data['reservation_id'] ?? null
            );

            // Update vehicle availability statuses
            if ($oldVehicleId) {
                Vehicle::where('id', $oldVehicleId)->update(['availability_status' => 'available']);
            }
            Vehicle::where('id', $data['new_vehicle_id'])->update(['availability_status' => 'in_use']);

            // Perform the swap
            $targetContract = null;
            if (!empty($data['contract_id'])) {
                $targetContract = $contract;
            }
            if (!empty($data['reservation_id'])) {
                Reservation::withoutGlobalScopes()->where('id', $data['reservation_id'])->update(['vehicle_id' => $data['new_vehicle_id']]);

                // Also update the linked contract if one exists
                $targetContract = Contract::withoutGlobalScopes()
                    ->where('customer_id', $customerId)
                    ->where('vehicle_id', $oldVehicleId)
                    ->whereNotIn('status', ['cancelled', 'terminated'])
                    ->lockForUpdate()
                    ->first();
            }

            if ($targetContract) {
                $contractUpdate = ['vehicle_id' => $data['new_vehicle_id']];
                $pricing = $this->repriceAfterSwap(
                    $targetContract,
                    Carbon::parse($startAt),
                    Carbon::parse($endAt),
                    $newDailyRate,
                    $data['financial_action'] ?? null,
                    isset($reservation) ? $reservation : null,
                );
                if ($pricing['applied']) {
                    $contractUpdate['base_amount'] = $pricing['new_base_amount'];
                }
                $targetContract->update($contractUpdate);
                $data['contract_id'] = $targetContract->id;
            }

            $swapReason = $data['reason'] ?? null;
            if (!empty($data['note'])) {
                $swapReason = $swapReason ? "{$swapReason} — {$data['note']}" : $data['note'];
            }
            if ($pricing && $pricing['message']) {
                $swapReason = $swapReason ? "{$swapReason} — {$pricing['message']}" : $pricing['message'];
            }

            // Create audit record
            $swap = VehicleSwapRequest::create([
                'id' => (string) Str::uuid(),
                'company_id' => $companyId,
                'contract_id' => $data['contract_id'] ?? null,
                'reservation_id' => $data['reservation_id'] ?? null,
                'customer_id' => $customerId,
                'old_vehicle_id' => $oldVehicleId,
                'new_vehicle_id' => $data['new_vehicle_id'],
                'status' => 'approved',
                'reason' => $swapReason,
                'requested_by' => $request->user()?->id,
                'resolved_by' => $request->user()?->id,
                'requested_at' => now(),
                'resolved_at' => now(),
            ]);

            // Auto-create missions if requested
            if (! empty($data['create_missions'])) {
                $reservationForMission = isset($reservation) ? $reservation : null;
                $branchId = $reservationForMission?->branch_id ?? ($contract->branch_id ?? null);
                $originAddr = $reservationForMission?->pickup_address ?? null;
                $destAddr = $reservationForMission?->delivery_address ?? null;

                if (empty($data['old_vehicle_recovered'])) {
                    Mission::create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $companyId,
                        'branch_id' => $branchId,
                        'reservation_id' => $data['reservation_id'] ?? null,
                        'contract_id' => $data['contract_id'] ?? null,
                        'vehicle_id' => $oldVehicleId,
                        'client_id' => $customerId,
                        'mission_type' => 'recovery',
                        'status' => 'planned',
                        'priority' => 'high',
                        'scheduled_start_at' => now(),
                        'scheduled_end_at' => now()->addHours(2),
                        'origin_address' => $destAddr,
                        'destination_address' => $originAddr,
                        'notes' => 'Récupération véhicule — changement de véhicule',
                        'created_by' => $request->user()?->id,
                    ]);
                }

                Mission::create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $companyId,
                    'branch_id' => $branchId,
                    'reservation_id' => $data['reservation_id'] ?? null,
                    'contract_id' => $data['contract_id'] ?? null,
                    'vehicle_id' => $data['new_vehicle_id'],
                    'client_id' => $customerId,
                    'mission_type' => 'delivery',
                    'status' => 'planned',
                    'priority' => 'high',
                    'scheduled_start_at' => now(),
                    'scheduled_end_at' => now()->addHours(2),
                    'origin_address' => $originAddr,
                    'destination_address' => $destAddr,
                    'notes' => 'Livraison véhicule de remplacement — changement de véhicule',
                    'created_by' => $request->user()?->id,
                ]);
            }

            return $swap;
        });

        // Notifications
        try {
            $this->notifications->notifyRoles(
                ['ADMIN', 'DIRECTEUR', 'GESTIONNAIRE_FLOTTE'],
                'vehicle_swap_approved',
                'Changement de véhicule validé',
                'Le véhicule a été changé avec succès. L\'ancien véhicule est de nouveau disponible.',
                'fleet',
                'normal',
                entity: $swap,
            );
        } catch (\Throwable) {}

        AuditLogger::record(
            action: 'vehicle_swap_approved_instant',
            user: $request->user(),
            entityType: $swap->getMorphClass(),
            entityId: $swap->id,
            module: 'fleet',
            after: ['old_vehicle_id' => $swap->old_vehicle_id, 'new_vehicle_id' => $swap->new_vehicle_id],
        );

        if ($pricing && $pricing['applied'] && $swap->contract_id) {
            $contractModel = Contract::withoutGlobalScopes()->find($swap->contract_id);
            if ($contractModel) {
                AuditLogger::financialAction(
                    action: 'contract_repriced_after_swap',
                    subject: $contractModel,
                    user: $request->user(),
                    before: ['base_amount' => $pricing['old_base_amount'], 'daily_rate' => $pricing['old_daily_rate']],
                    after: [
                        'base_amount' => $pricing['new_base_amount'],
                        'daily_rate' => $pricing['new_daily_rate'],
                        'elapsed_days' => $pricing['elapsed_days'],
                        'remaining_days' => $pricing['remaining_days'],
                        'financial_action' => $pricing['financial_action'],
                    ],
                    request: $request,
                    label: 'Montant du contrat recalculé après changement de véhicule',
                );
            }
        }

        // Rend l'évènement visible dans la timeline de la réservation elle-même
        // (sinon l'agent ne le voit que dans le journal global).
        if ($swap->reservation_id) {
            AuditLogger::record(
                action: 'vehicle_swapped',
                user: $request->user(),
                entityType: (new Reservation)->getMorphClass(),
                entityId: $swap->reservation_id,
                module: 'rentals',
                after: ['old_vehicle_id' => $swap->old_vehicle_id, 'new_vehicle_id' => $swap->new_vehicle_id],
                request: $request,
                label: 'Changement de véhicule',
            );
        }

        return ApiResponse::success($swap->load(['oldVehicle.brand', 'oldVehicle.model', 'newVehicle.brand', 'newVehicle.model']), null, null, 201);
    }

    /**
     * Approve a pending swap request.
     */
    public function approve(Request $request, VehicleSwapRequest $swap): JsonResponse
    {
        if ($swap->status !== 'pending') {
            return ApiResponse::error('Cette demande a déjà été traitée.', 422);
        }

        DB::transaction(function () use ($swap, $request): void {
            $startAt = null;
            $endAt = null;

            if ($swap->contract_id) {
                $contract = Contract::lockForUpdate()->findOrFail($swap->contract_id);
                $startAt = $contract->start_date;
                $endAt = $contract->end_date ?? Carbon::parse($contract->start_date)->addMonths($contract->duration_months ?? 12)->toDateString();
            } elseif ($swap->reservation_id) {
                $reservation = Reservation::withoutGlobalScopes()->lockForUpdate()->findOrFail($swap->reservation_id);
                $startAt = $reservation->desired_start_at;
                $endAt = $reservation->desired_end_at;
            }

            // Check availability
            $this->availability->assertVehicleAvailableWithLock(
                $swap->new_vehicle_id,
                Carbon::parse($startAt),
                Carbon::parse($endAt),
                $swap->reservation_id
            );

            // Update vehicle availability statuses
            if ($swap->old_vehicle_id) {
                Vehicle::where('id', $swap->old_vehicle_id)->update(['availability_status' => 'available']);
            }
            Vehicle::where('id', $swap->new_vehicle_id)->update(['availability_status' => 'in_use']);

            // Perform swap
            if ($swap->contract_id) {
                Contract::where('id', $swap->contract_id)->update(['vehicle_id' => $swap->new_vehicle_id]);
            }
            if ($swap->reservation_id) {
                Reservation::withoutGlobalScopes()->where('id', $swap->reservation_id)->update(['vehicle_id' => $swap->new_vehicle_id]);
            }

            $swap->update([
                'status' => 'approved',
                'resolved_by' => $request->user()?->id,
                'resolved_at' => now(),
            ]);
        });

        try {
            $this->notifications->notifyRoles(
                ['ADMIN', 'DIRECTEUR', 'GESTIONNAIRE_FLOTTE'],
                'vehicle_swap_approved',
                'Changement de véhicule validé',
                'La demande de changement de véhicule a été approuvée.',
                'fleet',
                'normal',
                entity: $swap,
            );
        } catch (\Throwable) {}

        AuditLogger::record(
            action: 'vehicle_swap_approved',
            user: $request->user(),
            entityType: $swap->getMorphClass(),
            entityId: $swap->id,
            module: 'fleet',
            after: ['old_vehicle_id' => $swap->old_vehicle_id, 'new_vehicle_id' => $swap->new_vehicle_id],
            request: $request,
        );

        if ($swap->reservation_id) {
            AuditLogger::record(
                action: 'vehicle_swapped',
                user: $request->user(),
                entityType: (new Reservation)->getMorphClass(),
                entityId: $swap->reservation_id,
                module: 'rentals',
                after: ['old_vehicle_id' => $swap->old_vehicle_id, 'new_vehicle_id' => $swap->new_vehicle_id],
                request: $request,
                label: 'Changement de véhicule',
            );
        }

        return ApiResponse::success($swap->fresh()->load(['oldVehicle.brand', 'oldVehicle.model', 'newVehicle.brand', 'newVehicle.model']));
    }

    /**
     * Reject a pending swap request.
     */
    public function reject(Request $request, VehicleSwapRequest $swap): JsonResponse
    {
        if ($swap->status !== 'pending') {
            return ApiResponse::error('Cette demande a déjà été traitée.', 422);
        }

        $data = $request->validate([
            'rejection_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $swap->update([
            'status' => 'rejected',
            'rejection_reason' => $data['rejection_reason'] ?? null,
            'resolved_by' => $request->user()?->id,
            'resolved_at' => now(),
        ]);

        try {
            $this->notifications->notifyRoles(
                ['ADMIN', 'DIRECTEUR'],
                'vehicle_swap_rejected',
                'Changement de véhicule refusé',
                'La demande de changement de véhicule a été refusée.' . ($data['rejection_reason'] ? " Motif : {$data['rejection_reason']}" : ''),
                'fleet',
                'normal',
                entity: $swap,
            );
        } catch (\Throwable) {}

        return ApiResponse::success($swap->fresh());
    }

    /**
     * List vehicles eligible for swap, categorised by recommendation.
     */
    public function eligibleVehicles(Request $request): JsonResponse
    {
        $data = $request->validate([
            'reservation_id' => ['nullable', 'uuid'],
            'contract_id' => ['nullable', 'uuid'],
        ]);

        if (empty($data['reservation_id']) && empty($data['contract_id'])) {
            return ApiResponse::error('Un contrat ou une réservation est requis.', 422);
        }

        $currentVehicleId = null;
        $branchId = null;
        $companyId = null;
        $startAt = null;
        $endAt = null;
        $excludeReservationId = null;
        $excludeContractId = null;

        if (! empty($data['reservation_id'])) {
            $reservation = Reservation::withoutGlobalScopes()->findOrFail($data['reservation_id']);
            $currentVehicleId = $reservation->vehicle_id;
            $branchId = $reservation->branch_id;
            $companyId = $reservation->company_id;
            $startAt = Carbon::parse($reservation->desired_start_at);
            $endAt = Carbon::parse($reservation->desired_end_at);
            $excludeReservationId = $reservation->id;
        } elseif (! empty($data['contract_id'])) {
            $contract = Contract::findOrFail($data['contract_id']);
            $currentVehicleId = $contract->vehicle_id;
            $branchId = $contract->branch_id;
            $companyId = $contract->company_id;
            $startAt = Carbon::parse($contract->start_date);
            $endAt = $contract->end_date
                ? Carbon::parse($contract->end_date)
                : Carbon::parse($contract->start_date)->addMonths($contract->duration_months ?? 12);
            $excludeContractId = $contract->id;
        }

        $currentVehicle = Vehicle::with(['brand', 'model'])->find($currentVehicleId);
        $currentPrice = (float) ($currentVehicle?->daily_rental_price ?? 0);
        $currentGamme = $currentVehicle?->gamme ?? '';
        $currentCategorie = $currentVehicle?->categorie ?? '';

        $vehicles = Vehicle::with(['brand', 'model'])
            ->where('id', '!=', $currentVehicleId)
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->whereNotIn('status', ['SOLD', 'SCRAPPED'])
            ->get();

        $recommended = [];
        $upgrade = [];
        $downgrade = [];
        $all = [];

        foreach ($vehicles as $v) {
            $avail = $this->availability->checkVehicleAvailability(
                $v->id,
                $startAt,
                $endAt,
                $excludeReservationId,
                $excludeContractId,
            );

            $item = $this->formatVehicleForSwap($v, $avail);
            $all[] = $item;

            if (! $avail['available']) {
                continue;
            }

            $vPrice = (float) ($v->daily_rental_price ?? 0);
            $sameCategory = (
                ($currentGamme && $v->gamme === $currentGamme)
                || ($currentCategorie && $v->categorie === $currentCategorie)
            );
            $sameBranch = $branchId && $v->branch_id === $branchId;

            if ($sameCategory && $sameBranch) {
                $recommended[] = $item;
            }
            if ($vPrice > $currentPrice) {
                $upgrade[] = $item;
            }
            if ($vPrice < $currentPrice) {
                $downgrade[] = $item;
            }
        }

        $today = now()->startOfDay();
        $startDay = $startAt->copy()->startOfDay();
        $endDay = $endAt->copy()->startOfDay();
        $totalDays = max(0, (int) $startDay->diffInDays($endDay, false));
        $remainingDays = max(0, (int) $today->diffInDays($endDay, false));
        // Days already consumed on the current vehicle before the swap. Clamp
        // so a reservation whose period is entirely in the future reports 0
        // elapsed and 100% remaining, which is what the UI needs to split.
        $elapsedDays = max(0, min($totalDays, $totalDays - $remainingDays));
        $pivot = $today->greaterThan($startDay) ? ($today->lessThan($endDay) ? $today : $endDay) : $startDay;

        // Tarif journalier facturé sur l'ancien véhicule.
        //   - Priorité 1 : reservation.daily_rate si typée par l'agent.
        //   - Priorité 2 : contrat lié à la réservation (base_amount / total_days)
        //                  — case nominale puisque la réservation ne stocke
        //                  presque jamais le tarif (règle "no vehicle tarif").
        //   - Priorité 3 : $contract direct quand le swap part d'un contrat.
        //   - Sinon       : 0 (l'UI affichera 0 au lieu de rester vide).
        $oldDailyRate = 0.0;
        if (isset($reservation) && $reservation->daily_rate !== null) {
            $oldDailyRate = (float) $reservation->daily_rate;
        } else {
            $sourceContract = $contract ?? null;
            if ($sourceContract === null && isset($reservation)) {
                $sourceContract = Contract::withoutGlobalScopes()
                    ->where('customer_id', $reservation->customer_id)
                    ->where('vehicle_id', $reservation->vehicle_id)
                    ->whereNotIn('status', ['cancelled', 'terminated'])
                    ->whereNull('deleted_at')
                    ->first();
            }
            if ($sourceContract) {
                if ($sourceContract->base_amount !== null && $totalDays > 0) {
                    $oldDailyRate = round(((float) $sourceContract->base_amount) / $totalDays, 2);
                } elseif ($sourceContract->monthly_payment !== null) {
                    // LLD : base_amount nulle, le prix mensuel est renseigné.
                    $oldDailyRate = round(((float) $sourceContract->monthly_payment) / 30, 2);
                }
            }
        }
        \Log::info('VehicleSwap.oldDailyRate', [
            'source' => $data,
            'reservation_daily_rate' => isset($reservation) ? $reservation->daily_rate : null,
            'contract_base_amount' => isset($contract) ? $contract->base_amount : null,
            'total_days' => $totalDays,
            'old_daily_rate' => $oldDailyRate,
        ]);

        return ApiResponse::success([
            'current_vehicle' => $currentVehicle ? $this->formatVehicleForSwap($currentVehicle, ['available' => true, 'reasons' => []]) : null,
            'categories' => [
                'recommended' => $recommended,
                'upgrade' => $upgrade,
                'downgrade' => $downgrade,
                'all' => $all,
            ],
            'rental_period' => [
                'start' => $startAt->toDateTimeString(),
                'end' => $endAt->toDateTimeString(),
                'pivot' => $pivot->toDateTimeString(),
                'total_days' => $totalDays,
                'elapsed_days' => $elapsedDays,
                'remaining_days' => $remainingDays,
                'old_daily_rate' => $oldDailyRate,
            ],
        ]);
    }

    /**
     * Calculate financial impact of a vehicle swap.
     */
    public function financialImpact(Request $request): JsonResponse
    {
        $data = $request->validate([
            'reservation_id' => ['nullable', 'uuid'],
            'contract_id' => ['nullable', 'uuid'],
            'new_vehicle_id' => ['required', 'uuid'],
        ]);

        if (empty($data['reservation_id']) && empty($data['contract_id'])) {
            return ApiResponse::error('Un contrat ou une réservation est requis.', 422);
        }

        $currentVehicleId = null;
        $endAt = null;

        if (! empty($data['reservation_id'])) {
            $reservation = Reservation::withoutGlobalScopes()->findOrFail($data['reservation_id']);
            $currentVehicleId = $reservation->vehicle_id;
            $endAt = Carbon::parse($reservation->desired_end_at);
        } elseif (! empty($data['contract_id'])) {
            $contract = Contract::findOrFail($data['contract_id']);
            $currentVehicleId = $contract->vehicle_id;
            $endAt = $contract->end_date
                ? Carbon::parse($contract->end_date)
                : Carbon::parse($contract->start_date)->addMonths($contract->duration_months ?? 12);
        }

        $oldVehicle = Vehicle::find($currentVehicleId);
        $newVehicle = Vehicle::findOrFail($data['new_vehicle_id']);

        $oldRate = (float) ($oldVehicle?->daily_rental_price ?? 0);
        $newRate = (float) ($newVehicle->daily_rental_price ?? 0);
        $remainingDays = max(0, (int) now()->startOfDay()->diffInDays($endAt->copy()->startOfDay(), false));
        $totalDifference = round(($newRate - $oldRate) * $remainingDays, 2);

        return ApiResponse::success([
            'old_daily_rate' => $oldRate,
            'new_daily_rate' => $newRate,
            'remaining_days' => $remainingDays,
            'total_difference' => $totalDifference,
            'currency' => 'MAD',
        ]);
    }

    /**
     * Découpe la période de location autour d'aujourd'hui — même calcul que
     * eligibleVehicles(), affiché par l'assistant de changement.
     *
     * @return array{total: int, elapsed: int, remaining: int}
     */
    private function rentalDays(Carbon $startAt, Carbon $endAt): array
    {
        $startDay = $startAt->copy()->startOfDay();
        $endDay = $endAt->copy()->startOfDay();
        $total = max(0, (int) $startDay->diffInDays($endDay, false));
        $remaining = min($total, max(0, (int) now()->startOfDay()->diffInDays($endDay, false)));

        return ['total' => $total, 'elapsed' => $total - $remaining, 'remaining' => $remaining];
    }

    /**
     * Nouveau montant du contrat après un changement de véhicule.
     *
     * `base_amount` est le MONTANT TOTAL de la location. Les jours déjà
     * écoulés restent au tarif de l'ancien véhicule, les jours restants
     * passent au nouveau tarif journalier :
     *     total = jours écoulés × ancien tarif + jours restants × nouveau tarif
     *
     * Pas de recalcul quand : aucun tarif saisi, surclassement offert ou
     * « aucune action » choisis (l'agence absorbe l'écart), contrat sans
     * montant total (LLD au mensuel) ou période inconnue.
     *
     * @return array{applied: bool, message: ?string, old_base_amount: ?float, new_base_amount: ?float,
     *               old_daily_rate: ?float, new_daily_rate: ?float, elapsed_days: int, remaining_days: int,
     *               financial_action: ?string}
     */
    private function repriceAfterSwap(
        Contract $contract,
        Carbon $startAt,
        Carbon $endAt,
        ?float $newDailyRate,
        ?string $financialAction,
        ?Reservation $reservation,
    ): array {
        $days = $this->rentalDays($startAt, $endAt);
        $oldBase = $contract->base_amount !== null ? (float) $contract->base_amount : null;
        $result = [
            'applied' => false,
            'message' => null,
            'old_base_amount' => $oldBase,
            'new_base_amount' => $oldBase,
            'old_daily_rate' => null,
            'new_daily_rate' => $newDailyRate,
            'elapsed_days' => $days['elapsed'],
            'remaining_days' => $days['remaining'],
            'financial_action' => $financialAction,
        ];

        if ($newDailyRate === null || $newDailyRate <= 0) {
            return $result;
        }
        $fmt = fn (float $n) => number_format($n, 2, ',', ' ').' MAD';

        if (in_array($financialAction, ['free_upgrade', 'ignore'], true)) {
            $result['message'] = 'Tarif saisi '.$fmt($newDailyRate).' / jour non appliqué ('
                .($financialAction === 'free_upgrade' ? 'surclassement offert' : 'aucune action financière').').';

            return $result;
        }
        if ($oldBase === null || $oldBase <= 0 || $days['total'] <= 0) {
            $result['message'] = 'Tarif saisi '.$fmt($newDailyRate).' / jour : montant du contrat à ajuster manuellement (pas de montant total).';

            return $result;
        }

        $oldDaily = ($reservation && $reservation->daily_rate !== null && (float) $reservation->daily_rate > 0)
            ? (float) $reservation->daily_rate
            : round($oldBase / $days['total'], 2);
        // Les jours écoulés gardent leur part du montant d'origine (pas de
        // dérive d'arrondi quand le tarif d'origine est déduit du total).
        $elapsedPart = $days['remaining'] === $days['total'] ? 0.0
            : ($reservation && $reservation->daily_rate !== null && (float) $reservation->daily_rate > 0
                ? $days['elapsed'] * $oldDaily
                : $oldBase * $days['elapsed'] / $days['total']);
        $newBase = round($elapsedPart + $days['remaining'] * $newDailyRate, 2);

        $result['old_daily_rate'] = $oldDaily;
        $result['new_base_amount'] = $newBase;
        $result['applied'] = abs($newBase - $oldBase) >= 0.01;
        $result['message'] = 'Nouveau tarif '.$fmt($newDailyRate).' / jour sur '.$days['remaining']
            .' jour(s) restant(s) : montant du contrat '.$fmt($oldBase).' → '.$fmt($newBase).'.';

        return $result;
    }

    private function formatVehicleForSwap(Vehicle $v, array $avail): array
    {
        $photoUrl = null;
        if ($v->photo_file_id) {
            $file = DB::table('files')->where('id', $v->photo_file_id)->first();
            if ($file) {
                try {
                    $photoUrl = Storage::disk($file->storage_disk)->url($file->storage_path);
                } catch (\Throwable) {}
            }
        }

        return [
            'id' => $v->id,
            'brand_name' => $v->brand?->name ?? $v->brand_name,
            'model_name' => $v->model?->model_name ?? $v->model?->name ?? $v->model_name,
            'registration_number' => $v->registration_number,
            'categorie' => $v->categorie,
            'gamme' => $v->gamme,
            'vehicle_type' => $v->vehicle_type,
            'daily_rental_price' => $v->daily_rental_price ? (float) $v->daily_rental_price : null,
            'mileage_current' => $v->mileage_current ? (int) $v->mileage_current : null,
            'fuel_type' => $v->fuel_type,
            'transmission' => $v->transmission,
            'branch_id' => $v->branch_id,
            'availability_status' => $v->availability_status,
            'photo_url' => $photoUrl,
            'current_location' => $v->current_location,
            'available' => $avail['available'],
            'availability_reasons' => $avail['reasons'] ?? [],
        ];
    }
}
