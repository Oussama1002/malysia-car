<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Contracts\StoreContractRequest;
use App\Http\Requests\Api\V1\Contracts\UpdateContractRequest;
use App\Http\Resources\ContractResource;
use App\Http\Responses\ApiResponse;
use App\Models\Contract;
use App\Models\CreditApplication;
use App\Models\CreditScore;
use App\Models\ContractHistory;
use App\Models\ContractInstallment;
use App\Models\Payment;
use App\Models\Reservation;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use App\Services\RentalAvailabilityService;
use App\Services\ReservationInvoiceService;
use App\Services\WalletService;
use App\Support\PaymentMethodNormalizer;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

class ContractController extends Controller
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly RentalAvailabilityService $rentalAvailability,
        private readonly WalletService $walletService,
        private readonly ReservationInvoiceService $reservationInvoiceService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $q = Contract::query();

        if ($type = $request->query('type')) {
            $q->where('contract_type', $type);
        }
        if ($status = $request->query('status')) {
            $q->where('status', $status);
        }
        if ($customerId = $request->query('customer_id')) {
            $q->where('customer_id', $customerId);
        }
        if ($vehicleId = $request->query('vehicle_id')) {
            $q->where('vehicle_id', $vehicleId);
        }

        $q->with(['customer', 'vehicle.brand', 'vehicle.model']);
        $per = min(100, max(1, (int) $request->query('per_page', 50)));
        $page = $q->orderByDesc('updated_at')->paginate($per);

        return ApiResponse::success(
            ContractResource::collection($page->items())->resolve($request),
            [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ]
        );
    }

    public function show(Request $request, Contract $contract): JsonResponse
    {
        $contract->load(['history', 'customer', 'vehicle.brand', 'vehicle.model']);

        $linkedReservation = Reservation::query()
            ->where('customer_id', $contract->customer_id)
            ->where('vehicle_id', $contract->vehicle_id)
            ->whereNotIn('status', ['cancelled', 'closed'])
            ->orderByDesc('created_at')
            ->first();

        return ApiResponse::success([
            'contract' => (new ContractResource($contract))->resolve($request),
            'history' => $contract->history,
            'linked_reservation_id' => $linkedReservation?->id,
        ]);
    }

    public function store(StoreContractRequest $request): JsonResponse
    {
        $data = $request->validated();
        $actorRole = method_exists($request->user(), 'primaryRoleCode') ? $request->user()->primaryRoleCode() : '';
        $isDirectorLevel = in_array($actorRole, ['ADMIN', 'DIRECTEUR'], true);

        // Refuse to create a second contract for a reservation that already
        // has one. The wizard was happily POST-ing a fresh contract on each
        // 'Sauvegarder' click, so a reservation ended up with CTR-0031
        // (Approuvé) + CTR-0032 (Actif) + ... for the same client+vehicle
        // period. The agent should finish or cancel the existing one, not
        // duplicate it. Draft and cancelled are allowed to recycle.
        if (!empty($data['reservation_id'])) {
            $existing = Contract::query()
                ->where('reservation_id', $data['reservation_id'])
                ->whereNotIn('status', ['draft', 'cancelled', 'terminated', 'rejected', 'expired'])
                ->orderByDesc('created_at')
                ->first();
            if ($existing) {
                return ApiResponse::error(
                    "Un contrat existe déjà pour cette réservation ({$existing->contract_number}, statut : {$existing->status}). Ouvrez le contrat existant au lieu d'en créer un autre.",
                    409,
                );
            }
        }

        if (!empty($data['credit_application_id'])) {
            $credit = CreditApplication::query()->find($data['credit_application_id']);
            if ($credit) {
                $latestScore = CreditScore::query()
                    ->where('credit_application_id', $credit->id)
                    ->orderByDesc('scored_at')
                    ->first();
                if (($latestScore?->risk_band ?? null) === 'D' && !$isDirectorLevel) {
                    return ApiResponse::error('Score D: creation de contrat interdite sans override directeur.', 422);
                }
            }
        }

        // Garde liste noire. Un client blacklisté ne peut pas générer un
        // nouveau contrat (standard, hors décision crédit qui a sa propre
        // vérification). Cf. AGENTS.md §5.1 et le paramètre
        // `settings.clients.blacklist_blocks_new_reservations` — même
        // toggle que pour les réservations. Un directeur peut passer outre.
        if (!empty($data['customer_id']) && !$isDirectorLevel) {
            $customer = \App\Models\Customer::find($data['customer_id']);
            if ($customer && (bool) $customer->is_blacklisted) {
                $companyId = $data['company_id'] ?? optional($request->user())->company_id;
                $raw = $companyId
                    ? (string) \App\Models\CompanySetting::where('company_id', $companyId)
                        ->where('group', 'clients')
                        ->where('key', 'blacklist_blocks_new_reservations')
                        ->value('value')
                    : '1';
                $blocks = $raw === '' || $raw === null ? true : !in_array($raw, ['0', 'false', 'no'], true);
                if ($blocks) {
                    return ApiResponse::error(
                        'Ce client est sur liste noire — création de contrat refusée. Un directeur peut passer outre.',
                        422,
                        ['customer_id' => ['blacklisted']],
                    );
                }
            }
        }

        // Garde contrats actifs par client : Paramètres → Clients peut
        // plafonner le nombre de contrats actifs par client (0 = illimité).
        // Évite qu'un même client cumule trois LCD sans que personne n'ait
        // à surveiller — la règle est sauvegardée, autant qu'elle s'applique.
        if (!empty($data['customer_id']) && !$isDirectorLevel) {
            $companyId = $data['company_id'] ?? optional($request->user())->company_id;
            $maxActive = (int) \App\Support\CompanyDefaults::get($companyId, 'clients.max_active_contracts_per_client', 0);
            if ($maxActive > 0) {
                $activeCount = Contract::query()
                    ->where('customer_id', $data['customer_id'])
                    ->whereIn('status', ['approved', 'active', 'signed'])
                    ->count();
                if ($activeCount >= $maxActive) {
                    return ApiResponse::error(
                        'Ce client a déjà '.$activeCount.' contrat(s) actif(s) — le plafond configuré est '.$maxActive.'.',
                        422,
                        ['customer_id' => ['max_active_contracts_reached']],
                    );
                }
            }
        }

        /** @var Contract $c */
        $c = DB::transaction(function () use ($data, $request) {
            $c = new Contract;
            $c->id = (string) Str::uuid();
            $c->company_id = $data['company_id'] ?? $request->user()?->company_id;
            $c->branch_id = $data['branch_id'] ?? null;
            $c->contract_number = $data['contract_number'] ?? $this->generateContractNumber();
            $c->contract_type = $data['contract_type'];
            $c->customer_id = $data['customer_id'];
            $c->vehicle_id = $data['vehicle_id'] ?? null;
            // Persist the source reservation on the contract row. Without this
            // $locked->reservation_id is always null, which means the
            // activate() / update() availability check never excludes the
            // reservation this contract was built from — the contract is
            // then rejected with 'overlapping_reservation' and stays in
            // Brouillon forever.
            if (\Schema::hasColumn('contracts', 'reservation_id')) {
                $c->reservation_id = $data['reservation_id'] ?? null;
            }
            $c->template_id = $data['template_id'] ?? null;
            $c->credit_application_id = $data['credit_application_id'] ?? null;
            $c->status = $data['status'] ?? 'draft';
            $c->legal_status = $data['legal_status'] ?? 'pending';
            $c->signature_status = $data['signature_status'] ?? 'pending';
            $c->start_date = $data['start_date'] ?? null;
            $c->end_date = $data['end_date'] ?? null;
            $c->duration_months = $data['duration_months'] ?? null;
            $c->currency_code = $data['currency_code'] ?? 'MAD';
            foreach ([
                'base_amount',
                'monthly_payment',
                'down_payment_amount',
                'buyout_option_amount',
                'allowed_km',
                'excess_km_rate',
                'deposit_amount',
                'insurance_included',
                'maintenance_included',
                'notes',
                'assistance_ref',
                'payment_method',
                'payment_terms',
                'bank_reference',
                'cheque_number',
                'expected_payment_day',
            ] as $k) {
                if (array_key_exists($k, $data)) {
                    $c->{$k} = $data[$k];
                }
            }
            $c->created_by = auth()->id();
            $c->save();

            ContractHistory::query()->create([
                'id' => (string) Str::uuid(),
                'contract_id' => $c->id,
                'action' => 'created',
                'to_status' => $c->status,
                'actor_id' => auth()->id(),
                'at' => now(),
            ]);

            return $c->fresh();
        });

        AuditLogger::created($c, $request->user(), request: $request);

        // Auto-promote status when contract has payments and a linked reservation
        $paymentEntries = $request->input('payment_entries', []);
        $hasPayments = is_array($paymentEntries) && collect($paymentEntries)->contains(fn ($e) => ((float) ($e['amount'] ?? 0)) > 0);
        if ($hasPayments && (string) $c->status === 'draft') {
            $linkedReservation = Reservation::query()
                ->where('customer_id', $c->customer_id)
                ->where('vehicle_id', $c->vehicle_id)
                ->whereNotIn('status', ['cancelled', 'closed', 'draft'])
                ->first();
            if ($linkedReservation) {
                $c->status = 'pending_approval';
                $c->save();
                ContractHistory::query()->create([
                    'id' => (string) Str::uuid(),
                    'contract_id' => $c->id,
                    'action' => 'status_changed',
                    'from_status' => 'draft',
                    'to_status' => 'pending_approval',
                    'actor_id' => auth()->id(),
                    'at' => now(),
                    'note' => 'Auto-promu: paiement reçu + réservation confirmée',
                ]);
            }
        }

        // Create Payment records from wizard payment entries
        if (is_array($paymentEntries)) {
            foreach ($paymentEntries as $entry) {
                $amount = (float) ($entry['amount'] ?? 0);
                if ($amount <= 0) {
                    continue;
                }
                $paymentNumber = 'PAY-' . strtoupper(substr((string) \Illuminate\Support\Str::uuid(), 0, 8));
                Payment::query()->create([
                    'id' => (string) \Illuminate\Support\Str::uuid(),
                    'company_id' => $c->company_id,
                    'customer_id' => $c->customer_id,
                    'contract_id' => $c->id,
                    'payment_number' => $paymentNumber,
                    'payment_method' => PaymentMethodNormalizer::normalize($entry['method'] ?? 'cash'),
                    'payment_type' => 'down_payment',
                    'amount' => $amount,
                    'amount_unallocated' => $amount,
                    'currency_code' => 'MAD',
                    'payment_date' => now(),
                    'status' => 'completed',
                    'payment_direction' => 'incoming',
                    'external_reference' => $entry['reference'] ?? null,
                    'check_number' => $entry['cheque_number'] ?? null,
                ]);
            }
        }

        // Auto-create a reservation if none exists for this contract's customer+vehicle+period.
        // Business rule: every contract must have a matching reservation.
        $linkedReservation = $this->ensureReservationForContract($c, $request);

        // Business rule: every contract must also have a Facture — the agent
        // and the client get the same document on web and mobile without
        // having to press a second button. Idempotent — reuses an existing
        // invoice when one already covers the reservation. We trace both the
        // success and the failure so a missing facture can be investigated.
        $linkedReservation ??= $c->reservation_id
            ? Reservation::withoutGlobalScopes()->find($c->reservation_id)
            : Reservation::withoutGlobalScopes()
                ->where('customer_id', $c->customer_id)
                ->where('vehicle_id', $c->vehicle_id)
                ->whereNotIn('status', ['cancelled'])
                ->orderByDesc('created_at')
                ->first();
        if ($linkedReservation) {
            try {
                $invoice = $this->reservationInvoiceService->ensure($linkedReservation, auth()->id());
                \Illuminate\Support\Facades\Log::info('contract.auto_invoice_ensured', [
                    'contract_id' => $c->id,
                    'reservation_id' => $linkedReservation->id,
                    'invoice_id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'total_amount' => (float) $invoice->total_amount,
                ]);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('contract.auto_invoice_failed', [
                    'contract_id' => $c->id,
                    'reservation_id' => $linkedReservation->id,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
            }
        } else {
            \Illuminate\Support\Facades\Log::warning('contract.auto_invoice_skipped_no_reservation', [
                'contract_id' => $c->id,
                'has_reservation_id' => (bool) $c->reservation_id,
                'customer_id' => $c->customer_id,
                'vehicle_id' => $c->vehicle_id,
            ]);
        }

        if ((string) $c->status === 'pending_approval') {
            $this->notifications->notifyRoles(
                roleCodes: ['ADMIN', 'DIRECTEUR'],
                category: 'contract.pending_approval',
                title: 'Contrat en attente d\'approbation',
                body: 'Le contrat '.$c->contract_number.' attend une validation.',
                module: 'contracts',
                priority: 'high',
                entity: $c,
                customerId: $c->customer_id,
                linkUrl: '/contracts/'.$c->id,
            );
        }

        return ApiResponse::success((new ContractResource($c))->resolve($request), null, null, 201);
    }

    public function update(UpdateContractRequest $request, Contract $contract): JsonResponse
    {
        $data = $request->validated();
        $before = $contract->getOriginal();

        $updated = DB::transaction(function () use ($contract, $data) {
            $locked = Contract::withoutGlobalScopes()
                ->whereKey((string) $contract->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $from = (string) $locked->status;

            foreach ([
                'company_id',
                'branch_id',
                'contract_number',
                'contract_type',
                'customer_id',
                'vehicle_id',
                'template_id',
                'credit_application_id',
                'legal_status',
                'signature_status',
                'start_date',
                'end_date',
                'duration_months',
                'currency_code',
                'base_amount',
                'monthly_payment',
                'down_payment_amount',
                'buyout_option_amount',
                'allowed_km',
                'excess_km_rate',
                'deposit_amount',
                'insurance_included',
                'maintenance_included',
                'activation_date',
                'closure_date',
                'signed_at',
                'terminated_reason',
                'notes',
                'assistance_ref',
                'payment_method',
                'payment_terms',
                'bank_reference',
                'cheque_number',
                'expected_payment_day',
            ] as $k) {
                if (array_key_exists($k, $data)) {
                    $locked->{$k} = $data[$k];
                }
            }
            if (array_key_exists('status', $data)) {
                $locked->status = $data['status'];
            }
            if ((string) $locked->status === 'active') {
                $this->assertContractPaymentReadyForActivation($locked);
                $this->assertCustomerComplianceForActivation($locked);
            }
            if ((string) $locked->status === 'active' && $locked->vehicle_id) {
                [$windowStart, $windowEnd] = $this->rentalAvailability->contractActiveWindow($locked);
                // Same chicken-and-egg as activate(): exclude the source
                // reservation from the overlap check — it is this contract's
                // own origin, not a competing booking.
                $this->rentalAvailability->assertVehicleAvailableWithLock(
                    (string) $locked->vehicle_id,
                    $windowStart,
                    $windowEnd,
                    $locked->reservation_id ? (string) $locked->reservation_id : null,
                    (string) $locked->id,
                );
            }
            $locked->save();

            $to = (string) $locked->status;
            if ($from !== $to) {
                ContractHistory::query()->create([
                    'id' => (string) Str::uuid(),
                    'contract_id' => $locked->id,
                    'action' => 'status_changed',
                    'from_status' => $from,
                    'to_status' => $to,
                    'actor_id' => auth()->id(),
                    'at' => now(),
                ]);
            } else {
                ContractHistory::query()->create([
                    'id' => (string) Str::uuid(),
                    'contract_id' => $locked->id,
                    'action' => 'updated',
                    'actor_id' => auth()->id(),
                    'at' => now(),
                ]);
            }

            return $locked->fresh();
        });

        $oldStatus = (string) ($before['status'] ?? '');
        $newStatus = (string) $updated->status;
        if ($oldStatus !== '' && $oldStatus !== $newStatus) {
            AuditLogger::statusChanged(
                subject: $updated,
                fromStatus: $oldStatus,
                toStatus: $newStatus,
                user: $request->user(),
                request: $request,
                legal: true,
            );
            if ($newStatus === 'pending_approval') {
                $this->notifications->notifyRoles(
                    roleCodes: ['ADMIN', 'DIRECTEUR'],
                    category: 'contract.pending_approval',
                    title: 'Contrat en attente d\'approbation',
                    body: 'Le contrat '.$updated->contract_number.' attend une validation.',
                    module: 'contracts',
                    priority: 'high',
                    entity: $updated,
                    customerId: $updated->customer_id,
                    linkUrl: '/contracts/'.$updated->id,
                );
            }
        }
        AuditLogger::updated($updated, $request->user(), before: $before, after: $updated->getAttributes(), request: $request);

        return ApiResponse::success((new ContractResource($updated))->resolve($request));
    }

    public function approve(Request $request, Contract $contract): JsonResponse
    {
        $note = $request->validate(['note' => ['sometimes', 'nullable', 'string', 'max:255']])['note'] ?? null;
        $previousStatus = (string) $contract->status;

        $updated = DB::transaction(function () use ($contract, $note) {
            $from = (string) $contract->status;
            $contract->status = 'approved';
            $contract->approved_by = auth()->id();
            $contract->save();

            ContractHistory::query()->create([
                'id' => (string) Str::uuid(),
                'contract_id' => $contract->id,
                'action' => 'approved',
                'from_status' => $from,
                'to_status' => 'approved',
                'note' => $note,
                'actor_id' => auth()->id(),
                'at' => now(),
            ]);

            return $contract->fresh();
        });

        AuditLogger::statusChanged(
            subject: $updated,
            fromStatus: $previousStatus,
            toStatus: 'approved',
            user: $request->user(),
            request: $request,
            legal: true,
            label: 'Contrat approuvé',
        );
        $this->notifications->notifyRoles(
            roleCodes: ['AGENT_COMMERCIAL', 'CONTENTIEUX', 'COMPTABLE', 'DIRECTEUR', 'ADMIN'],
            category: 'contract.approved',
            title: 'Contrat approuve',
            body: 'Le contrat '.$updated->contract_number.' est approuve.',
            module: 'contracts',
            priority: 'normal',
            entity: $updated,
            customerId: $updated->customer_id,
            linkUrl: '/contracts/'.$updated->id,
        );

        return ApiResponse::success((new ContractResource($updated))->resolve($request));
    }

    public function activate(Request $request, Contract $contract): JsonResponse
    {
        $note = $request->validate(['note' => ['sometimes', 'nullable', 'string', 'max:255']])['note'] ?? null;
        $previousStatus = (string) $contract->status;

        $updated = DB::transaction(function () use ($contract, $note) {
            $locked = Contract::withoutGlobalScopes()
                ->whereKey((string) $contract->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertContractPaymentReadyForActivation($locked);
            $this->assertCustomerComplianceForActivation($locked);

            if ($locked->vehicle_id) {
                [$windowStart, $windowEnd] = $this->rentalAvailability->contractActiveWindow($locked);
                // The reservation this contract was built from already holds
                // the vehicle for the exact same window — without excluding
                // it the activation always fails with 'overlapping_reservation'
                // and the contract stays in Brouillon. The payment loop in the
                // wizard that runs after activate() then never fires either,
                // which is why 'Paiements reçus' stayed empty.
                $this->rentalAvailability->assertVehicleAvailableWithLock(
                    (string) $locked->vehicle_id,
                    $windowStart,
                    $windowEnd,
                    $locked->reservation_id ? (string) $locked->reservation_id : null,
                    (string) $locked->id,
                );
            }
            $from = (string) $locked->status;
            $locked->status = 'active';
            $locked->activation_date = now();
            $locked->save();

            // Flip the source reservation to 'active' too so the two rows
            // stay in sync and the Montant total on the reservation detail
            // (now driven by the contract) stops reading as 0 after sign.
            if ($locked->reservation_id) {
                try {
                    \App\Models\Reservation::query()
                        ->whereKey($locked->reservation_id)
                        ->where('status', '!=', 'cancelled')
                        ->update(['status' => 'active']);
                } catch (\Throwable) {
                    // Non-blocking: the contract activation already succeeded.
                }
            }

            ContractHistory::query()->create([
                'id' => (string) Str::uuid(),
                'contract_id' => $locked->id,
                'action' => 'activated',
                'from_status' => $from,
                'to_status' => 'active',
                'note' => $note,
                'actor_id' => auth()->id(),
                'at' => now(),
            ]);

            return $locked->fresh();
        });

        AuditLogger::statusChanged(
            subject: $updated,
            fromStatus: $previousStatus,
            toStatus: 'active',
            user: $request->user(),
            request: $request,
            legal: true,
            label: 'Contrat activé',
        );

        // Filet de sécurité : si l'activation emprunte un chemin qui n'est
        // pas passé par store() (contrat de brouillon activé plus tard), on
        // ouvre la facture ici aussi. ensure() est idempotent — un appel
        // supplémentaire sur une facture déjà émise n'en crée pas une
        // deuxième.
        try {
            if ($updated->reservation_id) {
                $linked = \App\Models\Reservation::withoutGlobalScopes()->find($updated->reservation_id);
                if ($linked) {
                    $this->reservationInvoiceService->ensure($linked, auth()->id());
                }
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('contract.auto_invoice_failed_on_activate', [
                'contract_id' => $updated->id,
                'error' => $e->getMessage(),
            ]);
        }

        $this->notifications->notifyRoles(
            roleCodes: ['AGENT_COMMERCIAL', 'COMPTABLE', 'DIRECTEUR', 'ADMIN'],
            category: 'contract.activated',
            title: 'Contrat active',
            body: 'Le contrat '.$updated->contract_number.' est actif.',
            module: 'contracts',
            priority: 'high',
            entity: $updated,
            customerId: $updated->customer_id,
            linkUrl: '/contracts/'.$updated->id,
        );

        return ApiResponse::success((new ContractResource($updated))->resolve($request));
    }

    public function terminate(Request $request, Contract $contract): JsonResponse
    {
        $data = $request->validate([
            'reason'      => ['required', 'string', 'max:255'],
            'note'        => ['sometimes', 'nullable', 'string', 'max:255'],
            // early_return: if true, calculate unused days and credit wallet as avoir
            'early_return' => ['sometimes', 'boolean'],
        ]);

        $isEarlyReturn = ! empty($data['early_return'])
            && $contract->end_date
            && now()->lt(\Carbon\Carbon::parse($contract->end_date));

        $previousStatus = (string) $contract->status;

        $updated = DB::transaction(function () use ($contract, $data) {
            $from = (string) $contract->status;
            $contract->status = 'terminated';
            $contract->terminated_reason = $data['reason'];
            $contract->closure_date = now();
            $contract->save();

            ContractHistory::query()->create([
                'id' => (string) Str::uuid(),
                'contract_id' => $contract->id,
                'action' => 'terminated',
                'from_status' => $from,
                'to_status' => 'terminated',
                'note' => $data['note'] ?? null,
                'actor_id' => auth()->id(),
                'at' => now(),
            ]);

            return $contract->fresh();
        });

        // Auto-credit wallet for early return (outside the contract transaction so
        // a wallet failure does NOT roll back the termination).
        $walletTx = null;
        if ($isEarlyReturn) {
            try {
                $walletTx = $this->walletService->applyEarlyReturnCredit(
                    contract: $updated,
                    performedBy: (string) auth()->id(),
                );
            } catch (\Throwable $e) {
                // Non-blocking: log but do not fail the terminate response
                \Illuminate\Support\Facades\Log::warning('wallet.early_return_credit_failed', [
                    'contract_id' => $updated->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        AuditLogger::statusChanged(
            subject: $updated,
            fromStatus: $previousStatus,
            toStatus: 'terminated',
            user: $request->user(),
            request: $request,
            legal: true,
            label: $isEarlyReturn ? 'Contrat résilié — retour anticipé' : 'Contrat résilié',
            extra: [
                'reason'          => $data['reason'] ?? null,
                'early_return'    => $isEarlyReturn,
                'wallet_credited' => $walletTx ? (float) $walletTx->amount : null,
            ],
        );
        $this->notifications->notifyRoles(
            roleCodes: ['AGENT_COMMERCIAL', 'CONTENTIEUX', 'COMPTABLE', 'DIRECTEUR', 'ADMIN'],
            category: 'contract.terminated',
            title: 'Contrat resilie',
            body: 'Le contrat '.$updated->contract_number.' a ete resilie.'.
                ($walletTx ? ' Avoir '.number_format((float) $walletTx->amount, 2).' MAD credite.' : ''),
            module: 'contracts',
            priority: 'high',
            entity: $updated,
            customerId: $updated->customer_id,
            linkUrl: '/contracts/'.$updated->id,
        );

        return ApiResponse::success(array_merge(
            (new ContractResource($updated))->resolve($request),
            [
                'early_return_credit' => $walletTx ? [
                    'amount'        => (float) $walletTx->amount,
                    'balance_after' => (float) $walletTx->balance_after,
                    'tx_id'         => $walletTx->id,
                ] : null,
            ]
        ));
    }

    public function destroy(Request $request, Contract $contract): JsonResponse
    {
        if (in_array($contract->status, ['active', 'signed'], true)) {
            return ApiResponse::error('Impossible de supprimer un contrat actif ou signé. Résiliez-le d\'abord.', 422);
        }

        AuditLogger::deleted($contract, $request->user(), request: $request, label: 'Contrat supprimé');

        DB::transaction(function () use ($contract) {
            ContractInstallment::query()->where('contract_id', $contract->id)->delete();
            ContractHistory::query()->where('contract_id', $contract->id)->delete();
            $contract->delete();
        });

        return ApiResponse::message('Contrat supprimé.');
    }

    public function installments(Request $request, Contract $contract): JsonResponse
    {
        $rows = $contract->installments()->get();
        return ApiResponse::success($rows);
    }

    public function generateSchedule(Request $request, Contract $contract): JsonResponse
    {
        $data = $request->validate([
            'start_date' => ['nullable', 'date'],
            'months' => ['nullable', 'integer', 'min:1', 'max:120'],
            'monthly_amount' => ['nullable', 'numeric', 'min:0'],
            'tax_rate' => ['nullable', 'numeric', 'min:0', 'max:1'],
        ]);

        $start = isset($data['start_date']) ? Carbon::parse($data['start_date']) : ($contract->start_date ? Carbon::parse($contract->start_date) : now());
        $months = (int) ($data['months'] ?? $contract->duration_months ?? 12);

        // Si `monthly_payment` n'a pas ete saisi dans le wizard, on retombe
        // d'abord sur `base_amount / duree` (montant global divise par le
        // nombre de mois) puis sur `estimated_price` de la reservation liee.
        // Sans ca, chaque echeance est generee a 0 MAD — ce qui donnait
        // l'erreur "Tableau de bord des echeances : 0 / 0 / 0".
        $explicitMonthly = $data['monthly_amount'] ?? $contract->monthly_payment;
        $monthly = (float) ($explicitMonthly ?? 0);
        if ($monthly <= 0 && $months > 0) {
            $base = (float) ($contract->base_amount ?? 0);
            if ($base > 0) {
                $monthly = round($base / $months, 2);
            }
        }
        if ($monthly <= 0 && $contract->customer_id && $contract->vehicle_id) {
            $reservationPrice = \App\Models\Reservation::withoutGlobalScopes()
                ->where('customer_id', $contract->customer_id)
                ->where('vehicle_id', $contract->vehicle_id)
                ->whereNotIn('status', ['cancelled', 'draft'])
                ->orderByDesc('created_at')
                ->value('estimated_price');
            if ($reservationPrice && $months > 0) {
                $monthly = round(((float) $reservationPrice) / $months, 2);
            }
        }
        if ($monthly <= 0) {
            return ApiResponse::error(
                'Mensualité introuvable : renseignez le loyer / mensualité du contrat avant de générer l\'échéancier.',
                422,
            );
        }
        $taxRate = (float) ($data['tax_rate'] ?? 0);

        $rows = DB::transaction(function () use ($contract, $start, $months, $monthly, $taxRate) {
            ContractInstallment::query()->where('contract_id', $contract->id)->delete();

            $out = [];
            for ($i = 1; $i <= $months; $i++) {
                $due = $start->copy()->addMonthsNoOverflow($i)->startOfDay();
                $tax = round($monthly * $taxRate, 2);
                $total = round($monthly + $tax, 2);

                $out[] = ContractInstallment::query()->create([
                    'id' => (string) Str::uuid(),
                    'contract_id' => $contract->id,
                    'installment_number' => $i,
                    'due_date' => $due->toDateString(),
                    'principal_amount' => $monthly,
                    'interest_amount' => 0,
                    'tax_amount' => $tax,
                    'penalty_amount' => 0,
                    'total_due_amount' => $total,
                    'total_paid_amount' => 0,
                    'balance_amount' => $total,
                    'installment_status' => 'DUE',
                ]);
            }

            ContractHistory::query()->create([
                'id' => (string) Str::uuid(),
                'contract_id' => $contract->id,
                'action' => 'schedule_generated',
                'actor_id' => auth()->id(),
                'at' => now(),
                'note' => "{$months} installments",
            ]);

            return $out;
        });

        return ApiResponse::success(['installments' => $rows]);
    }

    private function assertContractPaymentReadyForActivation(Contract $locked): void
    {
        $pm = PaymentMethodNormalizer::normalize($locked->payment_method ?? null);
        if ($pm === null || $pm === '') {
            throw ValidationException::withMessages([
                'payment_method' => [__('Méthode de paiement obligatoire pour activer le contrat.')],
            ]);
        }
        if ($pm === 'check' && empty($locked->cheque_number)) {
            throw ValidationException::withMessages([
                'cheque_number' => [__('Numéro de chèque obligatoire pour ce mode de paiement.')],
            ]);
        }
    }

    /**
     * Honore les garde-fous admin de Configuration métier (onglet Clients /
     * Contrats) au moment de l'activation :
     *   - clients.require_compliance_before_contract : exige kyc_status='approved'
     *   - clients.block_contract_if_documents_missing : exige les documents
     *     listés dans clients.required_documents_individual/_entreprise
     *   - contracts.require_deposit : exige au moins un paiement 'caution'
     */
    private function assertCustomerComplianceForActivation(Contract $locked): void
    {
        $companyId = $locked->company_id;
        $requireCompliance = (string) \App\Support\CompanyDefaults::get($companyId, 'clients.require_compliance_before_contract', '0') === '1';
        $blockOnMissingDocs = (string) \App\Support\CompanyDefaults::get($companyId, 'clients.block_contract_if_documents_missing', '0') === '1';
        $requireDeposit = (string) \App\Support\CompanyDefaults::get($companyId, 'contracts.require_deposit', '1') === '1';
        // kyc_manual_approval_required : si activé, on refuse d'activer tant
        // qu'un administrateur n'a pas manuellement passé le KYC en approved
        // (même gate que require_compliance_before_contract, mais applicable
        // seul — historiquement redondant avec la procédure KYC manuelle,
        // explicité ici pour que l'option du panneau soit réellement
        // observable).
        if ((string) \App\Support\CompanyDefaults::get($companyId, 'clients.kyc_manual_approval_required', '0') === '1') {
            $requireCompliance = true;
        }

        if ($requireCompliance || $blockOnMissingDocs) {
            $customer = $locked->customer_id
                ? \App\Models\Customer::query()->find($locked->customer_id)
                : null;
            if (! $customer) {
                throw ValidationException::withMessages([
                    'customer_id' => [__('Client introuvable — impossible de vérifier la conformité.')],
                ]);
            }

            if ($requireCompliance) {
                $kyc = \App\Models\CustomerKycCase::query()
                    ->where('customer_id', $customer->id)
                    ->orderByDesc('updated_at')
                    ->first();
                $status = $kyc?->kyc_status;
                if ($status !== 'approved') {
                    throw ValidationException::withMessages([
                        'kyc_status' => [__('La conformité KYC du client doit être approuvée avant d\'activer le contrat.')],
                    ]);
                }
            }

            if ($blockOnMissingDocs) {
                $type = $customer->customer_type ?? 'individual';
                $csv = (string) \App\Support\CompanyDefaults::get(
                    $companyId,
                    $type === 'entreprise' ? 'clients.required_documents_entreprise' : 'clients.required_documents_individual',
                    '',
                );
                $required = array_values(array_filter(array_map('trim', explode(',', $csv))));
                if (! empty($required)) {
                    $present = \App\Models\CustomerKycDocument::query()
                        ->whereIn('kyc_case_id', \App\Models\CustomerKycCase::query()
                            ->where('customer_id', $customer->id)
                            ->pluck('id'))
                        ->pluck('document_type')
                        ->map(fn ($v) => (string) $v)
                        ->unique()
                        ->all();
                    $missing = array_values(array_diff($required, $present));
                    if (! empty($missing)) {
                        throw ValidationException::withMessages([
                            'documents' => [__('Documents client manquants : :list', ['list' => implode(', ', $missing)])],
                        ]);
                    }
                }
            }
        }

        if ($requireDeposit) {
            $hasDeposit = Payment::query()
                ->where('contract_id', $locked->id)
                ->where('payment_type', 'caution')
                ->whereNotIn('status', ['cancelled', 'failed', 'refunded'])
                ->exists();
            if (! $hasDeposit) {
                throw ValidationException::withMessages([
                    'deposit' => [__('Franchise d\'assurance (caution) obligatoire avant d\'activer le contrat.')],
                ]);
            }
        }
    }

    /**
     * Ensure a reservation exists for this contract.
     * Business rule: every valid contract must have an associated reservation.
     * If no reservation exists for the same customer+vehicle+period, auto-create one.
     *
     * Returns the resolved reservation (existing or newly created) so the caller
     * can wire the invoice onto it; returns null only when the contract is too
     * incomplete to tie a reservation to it (no vehicle or no start date).
     */
    private function ensureReservationForContract(Contract $contract, Request $request): ?Reservation
    {
        // Skip if no vehicle or dates — contract not yet fully formed
        if (! $contract->vehicle_id || ! $contract->start_date) {
            return null;
        }

        try {
            $endDate = $contract->end_date
                ?? ($contract->start_date && $contract->duration_months
                    ? Carbon::parse($contract->start_date)->addMonths($contract->duration_months)->toDateTimeString()
                    : Carbon::parse($contract->start_date)->addMonths(12)->toDateTimeString());

            // Check if a reservation already exists for this customer+vehicle in the same period
            $existing = Reservation::query()
                ->where('customer_id', $contract->customer_id)
                ->where('vehicle_id', $contract->vehicle_id)
                ->whereNotIn('status', ['cancelled'])
                ->where(function ($q) use ($contract, $endDate) {
                    $q->where('desired_start_at', '<=', $endDate)
                      ->where('desired_end_at', '>=', $contract->start_date);
                })
                ->first();

            if ($existing) {
                // Reservation already exists — ensure it's at least 'reserved' status
                if ($existing->status === 'draft') {
                    $existing->update(['status' => 'reserved']);
                    AuditLogger::statusChanged($existing, 'draft', 'reserved', $request->user(), $request, module: 'rentals');
                }
                $this->bindContractToReservation($contract, $existing);
                return $existing;
            }

            // Auto-create reservation
            $reservation = Reservation::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $contract->company_id,
                'branch_id' => $contract->branch_id,
                'reservation_number' => $this->generateReservationNumber(),
                'customer_id' => $contract->customer_id,
                'vehicle_id' => $contract->vehicle_id,
                'reservation_type' => $this->mapContractTypeToReservationType($contract->contract_type),
                'status' => 'reserved',
                'desired_start_at' => $contract->start_date,
                'desired_end_at' => $endDate,
                'estimated_price' => $contract->base_amount,
                'payment_method' => $contract->payment_method,
                'notes' => "Auto-créée depuis le contrat {$contract->contract_number}",
                'created_by' => auth()->id(),
            ]);

            AuditLogger::statusChanged($reservation, 'new', 'reserved', $request->user(), $request, module: 'rentals');
            $this->bindContractToReservation($contract, $reservation);
            return $reservation;
        } catch (\Throwable $e) {
            // Non-blocking — contract creation should never fail because of reservation auto-creation
            \Illuminate\Support\Facades\Log::warning('contract.auto_reservation_failed', [
                'contract_id' => $contract->id,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Persist the reservation_id onto the contract so later reads
     * (ReservationInvoiceService::resolveContract, swap, activation, …) can
     * resolve the pair without a customer+vehicle scan.
     */
    private function bindContractToReservation(Contract $contract, Reservation $reservation): void
    {
        if (! \Schema::hasColumn('contracts', 'reservation_id')) {
            return;
        }
        if ((string) $contract->reservation_id === (string) $reservation->id) {
            return;
        }
        try {
            $contract->reservation_id = (string) $reservation->id;
            $contract->saveQuietly();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('contract.bind_reservation_failed', [
                'contract_id' => $contract->id,
                'reservation_id' => $reservation->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function mapContractTypeToReservationType(string $contractType): string
    {
        return match (strtoupper($contractType)) {
            'LLD', 'LOA' => 'LONG_RENTAL',
            'LOCATION_COURTE' => 'SHORT_RENTAL',
            'CREDIT_AUTO' => 'CREDIT_AUTO',
            'VENTE_VO' => 'VENTE_VO',
            default => 'SHORT_RENTAL',
        };
    }

    private function generateReservationNumber(): string
    {
        $latest = Reservation::withoutGlobalScopes()
            ->where('reservation_number', 'like', 'RSV-%')
            ->orderByRaw("CAST(SUBSTRING(reservation_number, 5) AS UNSIGNED) DESC")
            ->value('reservation_number');

        $seq = 1;
        if ($latest && preg_match('/^RSV-(\d+)$/', $latest, $m)) {
            $seq = (int) $m[1] + 1;
        }

        return 'RSV-' . str_pad($seq, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Préfixe + padding configurables dans Paramètres → Contrats
     * (settings.contracts.contract_number_prefix / _padding). Sur un
     * environnement non configuré on retombe sur « CTR- » et 4 digits —
     * la numérotation historique de la base. Le préfixe est normalisé
     * (trim, uppercase) et le padding borné à [3, 10] pour éviter qu'une
     * saisie admin ne produise « CTR-1 » ou un numéro à 100 chiffres.
     */
    private function generateContractNumber(): string
    {
        $companyId = optional(request()?->user())->company_id;
        $prefix = (string) \App\Support\CompanyDefaults::get($companyId, 'contracts.contract_number_prefix', 'CTR-');
        $padding = (int) \App\Support\CompanyDefaults::get($companyId, 'contracts.contract_number_padding', 4);
        $prefix = \App\Support\NumberingPrefix::normalize($prefix, 'CTR-');
        $padding = max(3, min(10, $padding));

        $latest = Contract::withoutGlobalScopes()
            ->where('contract_number', 'like', $prefix . '%')
            ->orderByRaw('CAST(SUBSTRING(contract_number, ?) AS UNSIGNED) DESC', [strlen($prefix) + 1])
            ->value('contract_number');

        $seq = 1;
        if ($latest && preg_match('/^' . preg_quote($prefix, '/') . '(\d+)$/', $latest, $m)) {
            $seq = (int) $m[1] + 1;
        }

        return $prefix . str_pad((string) $seq, $padding, '0', STR_PAD_LEFT);
    }

    /** GET /v1/contracts/export.xlsx — honors index() filters. */
    public function export(Request $request)
    {
        $q = Contract::query()->with(['customer.individualProfile', 'customer.companyProfile', 'vehicle.brand', 'vehicle.model']);

        if ($type = $request->query('type')) {
            $q->where('contract_type', $type);
        }
        if ($status = $request->query('status')) {
            $q->where('status', $status);
        }
        if ($customerId = $request->query('customer_id')) {
            $q->where('customer_id', $customerId);
        }
        if ($vehicleId = $request->query('vehicle_id')) {
            $q->where('vehicle_id', $vehicleId);
        }

        $rows = [];
        $q->orderByDesc('updated_at')->limit(10000)->chunk(500, function ($chunk) use (&$rows) {
            foreach ($chunk as $c) {
                $cust = $c->customer;
                $ind = $cust?->individualProfile;
                $comp = $cust?->companyProfile;
                $customerName = $ind
                    ? trim(($ind->first_name ?? '').' '.($ind->last_name ?? ''))
                    : (($comp->trade_name ?? null) ?: ($comp->legal_name ?? ''));
                $v = $c->vehicle;
                $vehicle = $v
                    ? trim(($v->brand?->name ?? $v->brand_name ?? '').' '.($v->model?->model_name ?? $v->model?->name ?? $v->model_name ?? ''))
                    : '';
                $plate = $v?->registration_number ?? '';
                $rows[] = [
                    $c->contract_number,
                    $c->contract_type,
                    $c->status,
                    $customerName ?: ($cust?->customer_code ?? ''),
                    $vehicle,
                    $plate,
                    optional($c->start_date)->format('Y-m-d') ?? '',
                    optional($c->end_date)->format('Y-m-d') ?? '',
                    (float) ($c->base_amount ?? 0),
                    (float) ($c->deposit_amount ?? 0),
                    optional($c->signed_at)->format('Y-m-d H:i') ?? '',
                ];
            }
        });

        $path = \App\Services\SimpleXlsxWriter::make('Contrats', [
            'N° contrat',
            'Type',
            'Statut',
            'Client',
            'Véhicule',
            'Immatriculation',
            'Début',
            'Fin',
            'Montant base',
            "Franchise d'assurance",
            'Signé le',
        ], $rows);

        $filename = 'contrats-'.now()->format('Ymd-His').'.xlsx';

        return response()->download($path, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    /**
     * POST /v1/contracts/{contract}/extend
     *
     * Prolongation « +N jours » en un clic depuis le contrat actif. Le
     * véhicule reste identique, l'agence confirme la disponibilité, la
     * fin se décale, et le montant du contrat augmente du prorata (tarif
     * journalier calculé sur la durée initiale).
     *
     * Impacts :
     *   - contract.end_date avance
     *   - contract.base_amount += extra_days × daily_rate
     *   - réservation liée : desired_end_at + estimated_price synchronisés
     *   - RentalExtension créée (historique financier et métier)
     *   - AuditLog `extension_applied`
     *
     * Volontairement limité aux contrats courts (LOCATION_COURTE) en
     * statut actif/approuvé : les LLD passent par l'avenant mensuel qui
     * suit un autre circuit.
     */
    public function extend(Request $request, Contract $contract): JsonResponse
    {
        $data = $request->validate([
            'extra_days' => ['required', 'integer', 'min:1', 'max:365'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $type = strtoupper((string) $contract->contract_type);
        if ($type !== 'LOCATION_COURTE') {
            return ApiResponse::error(
                'La prolongation en un clic est réservée aux contrats courte durée (LCD).',
                422,
            );
        }
        $status = strtolower((string) $contract->status);
        if (! in_array($status, ['active', 'approved'], true)) {
            return ApiResponse::error(
                'Seul un contrat actif ou approuvé peut être prolongé (statut actuel : '.$status.').',
                422,
            );
        }
        if (! $contract->end_date || ! $contract->start_date) {
            return ApiResponse::error(
                'Les dates du contrat sont manquantes — complétez start_date et end_date avant la prolongation.',
                422,
            );
        }

        $extraDays = (int) $data['extra_days'];
        $start = Carbon::parse($contract->start_date);
        $oldEnd = Carbon::parse($contract->end_date);
        $newEnd = $oldEnd->copy()->addDays($extraDays);

        // Tarif journalier déduit du montant de base et de la durée initiale.
        // On utilise ceil pour couvrir le cas limite où start_date == end_date
        // (prolongation d'une location d'un jour).
        $originalDays = max(1, $start->diffInDays($oldEnd));
        $baseBefore = (float) ($contract->base_amount ?? 0);
        $dailyRate = $baseBefore > 0 ? round($baseBefore / $originalDays, 2) : 0.0;
        $delta = round($dailyRate * $extraDays, 2);

        $result = DB::transaction(function () use ($contract, $newEnd, $oldEnd, $delta, $dailyRate, $extraDays, $data, $request) {
            $locked = Contract::query()->whereKey($contract->id)->lockForUpdate()->firstOrFail();

            if ($locked->vehicle_id) {
                $this->rentalAvailability->assertVehicleAvailableWithLock(
                    (string) $locked->vehicle_id,
                    Carbon::parse($locked->start_date),
                    $newEnd,
                    null,
                    (string) $locked->id,
                );
            }

            $before = [
                'end_date' => (string) $oldEnd->toDateString(),
                'base_amount' => (float) ($locked->base_amount ?? 0),
            ];
            $locked->end_date = $newEnd->toDateString();
            $locked->base_amount = (float) ($locked->base_amount ?? 0) + $delta;
            $locked->save();

            // Synchronise la réservation liée (même couple client/véhicule
            // encore ouverte) pour que la timeline flotte et les KPIs restent
            // cohérents : fin + prix estimé.
            $reservation = \App\Models\Reservation::query()
                ->where('customer_id', $locked->customer_id)
                ->where('vehicle_id', $locked->vehicle_id)
                ->whereNotIn('status', ['cancelled', 'closed'])
                ->orderByDesc('created_at')
                ->first();
            if ($reservation) {
                $reservation->desired_end_at = $newEnd;
                $reservation->estimated_price = (float) ($reservation->estimated_price ?? 0) + $delta;
                $reservation->save();
            }

            $extension = \App\Models\RentalExtension::query()->create([
                'id' => (string) Str::uuid(),
                'reservation_id' => $reservation?->id,
                'contract_id' => $locked->id,
                'old_end_at' => $oldEnd,
                'new_end_at' => $newEnd,
                'additional_amount' => $delta,
                'status' => 'applied',
                'requested_by' => $request->user()?->id,
                'requested_at' => now(),
                'resolved_at' => now(),
                'resolved_by' => $request->user()?->id,
                'notes' => $data['notes'] ?? '+'.$extraDays.' jours (prolongation 1-clic)',
            ]);

            AuditLogger::record(
                action: 'extension_applied',
                user: $request->user(),
                entityType: $locked->getMorphClass(),
                entityId: $locked->id,
                module: 'contracts',
                before: $before,
                after: [
                    'end_date' => (string) $newEnd->toDateString(),
                    'base_amount' => (float) $locked->base_amount,
                    'extra_days' => $extraDays,
                    'daily_rate' => $dailyRate,
                    'additional_amount' => $delta,
                ],
                request: $request,
                label: 'Prolongation +'.$extraDays.' jours',
            );

            return [
                'contract' => $locked->fresh(['customer', 'vehicle.brand', 'vehicle.model']),
                'extension' => $extension,
                'delta' => $delta,
                'daily_rate' => $dailyRate,
            ];
        });

        return ApiResponse::success([
            'contract' => (new \App\Http\Resources\ContractResource($result['contract']))->resolve($request),
            'extension' => $result['extension'],
            'delta' => $result['delta'],
            'daily_rate' => $result['daily_rate'],
        ], ['message' => 'Prolongation appliquée : +'.$extraDays.' jours, '.number_format($result['delta'], 2, ',', ' ').' MAD à encaisser.']);
    }
}

