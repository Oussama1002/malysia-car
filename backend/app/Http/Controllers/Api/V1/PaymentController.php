<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Contract;
use App\Models\ContractHistory;
use App\Models\ContractInstallment;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PaymentController extends Controller
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function index(Request $request): JsonResponse
    {
        $q = Payment::query()->with([
            'customer.individualProfile',
            'customer.companyProfile',
            'bankAccount',
            'allocations',
            // Pour que la carte paiement cote mobile / web affiche le vehicule
            // (marque + modele + plaque), on precharge le vehicule lie au
            // contrat ou a la reservation. Attache ci-dessous via accessor.
            'contract.vehicle.brand',
            'contract.vehicle.model',
            'reservation.vehicle.brand',
            'reservation.vehicle.model',
        ]);

        if ($status = $request->query('status')) {
            $q->where('status', $status);
        }
        if ($method = $request->query('payment_method')) {
            $q->where('payment_method', $method);
        }
        if ($dir = $request->query('payment_direction')) {
            $q->where('payment_direction', $dir);
        }
        if ($customer = $request->query('customer_id')) {
            $q->where('customer_id', $customer);
        }
        if ($contract = $request->query('contract_id')) {
            $q->where('contract_id', $contract);
        }
        if ($reservation = $request->query('reservation_id')) {
            $q->where('reservation_id', $reservation);
        }
        if ($branch = $request->query('branch_id')) {
            $q->where('branch_id', $branch);
        }
        if ($from = $request->query('from')) {
            $q->whereDate('payment_date', '>=', $from);
        }
        if ($to = $request->query('to')) {
            $q->whereDate('payment_date', '<=', $to);
        }
        if ($search = $request->query('search')) {
            $q->where(function ($w) use ($search) {
                $w->where('payment_number', 'like', "%{$search}%")
                    ->orWhere('external_reference', 'like', "%{$search}%")
                    ->orWhere('check_number', 'like', "%{$search}%");
            });
        }

        $per = min(100, max(1, (int) $request->query('per_page', 25)));
        $page = $q->orderByDesc('payment_date')->orderByDesc('created_at')->paginate($per);

        $page->getCollection()->transform(function (Payment $p) {
            $v = $p->contract?->vehicle ?? $p->reservation?->vehicle;
            if ($v) {
                $name = trim(
                    ($v->brand?->name ?? $v->brand_name ?? '').' '.
                    ($v->model?->model_name ?? $v->model?->name ?? $v->model_name ?? '')
                );
                $label = trim($name.($v->registration_number ? ' · '.$v->registration_number : ''));
                if ($label !== '') {
                    $p->setAttribute('vehicle_label', $label);
                }
            }
            return $p;
        });

        return ApiResponse::paginated($page);
    }

    public function show(Payment $payment): JsonResponse
    {
        $payment->load([
            'customer.individualProfile',
            'customer.companyProfile',
            'bankAccount',
            'allocations.invoice',
            'allocations.installment',
            'contract.vehicle.brand',
            'contract.vehicle.model',
            'reservation.vehicle.brand',
            'reservation.vehicle.model',
        ]);

        $v = $payment->contract?->vehicle ?? $payment->reservation?->vehicle;
        if ($v) {
            $name = trim(
                ($v->brand?->name ?? $v->brand_name ?? '').' '.
                ($v->model?->model_name ?? $v->model?->name ?? $v->model_name ?? '')
            );
            $label = trim($name.($v->registration_number ? ' · '.$v->registration_number : ''));
            if ($label !== '') {
                $payment->setAttribute('vehicle_label', $label);
            }
        }

        return ApiResponse::success($payment);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            // Client-provided UUID (mobile offline replay) — doubles as an
            // idempotency key when the queue retries the same request.
            'id' => ['sometimes', 'uuid'],
            'customer_id' => ['required', 'uuid', 'exists:customers,id'],
            'contract_id' => ['nullable', 'uuid'],
            'reservation_id' => ['nullable', 'uuid'],
            'invoice_id' => ['nullable', 'uuid'],
            'branch_id' => ['nullable', 'uuid'],
            'bank_account_id' => ['nullable', 'uuid'],
            'payment_method' => ['required', 'in:cash,bank_transfer,check,card,compensation,wallet'],
            'payment_type' => ['nullable', 'string', 'in:avance,acompte,paiement_location,solde,caution,penalite,utilisation_avoir,deductible_withholding,insurer_reimbursement,third_party_recovery'],
            'accident_id' => ['nullable', 'integer'],
            'payment_direction' => ['nullable', 'in:incoming,outgoing'],
            'amount' => ['required', 'numeric', 'min:0'],
            'currency_code' => ['nullable', 'string', 'size:3'],
            'payment_date' => ['required', 'date'],
            'external_reference' => ['nullable', 'string', 'max:160'],
            'check_number' => ['nullable', 'string', 'max:60'],
            'check_date' => ['nullable', 'date'],
            'check_bank' => ['nullable', 'string', 'max:160'],
            // Scan du chèque déjà stocké par /v1/cheque-ocr : on le rattache au
            // paiement comme preuve.
            'cheque_document_id' => ['nullable', 'uuid'],
            'notes' => ['nullable', 'string'],
            'allocations' => ['nullable', 'array'],
            'allocations.*.invoice_id' => ['nullable', 'uuid'],
            'allocations.*.contract_installment_id' => ['nullable', 'uuid'],
            'allocations.*.amount_allocated' => ['required_with:allocations', 'numeric', 'min:0'],
            'allocations.*.notes' => ['nullable', 'string'],
        ]);

        // Idempotency sur rejouer d'un POST hors ligne — avant le contrôle
        // chèque, sinon le rejeu se verrait refuser son propre chèque.
        if (! empty($data['id'])) {
            $existing = Payment::query()->find($data['id']);
            if ($existing) {
                return ApiResponse::success($existing->fresh()->toArray(), null, null, 200);
            }
        }

        // Un même chèque ne peut être encaissé qu'une fois, quel que soit
        // l'endroit où il est saisi : paiement client, paiement fournisseur ou
        // franchise. Le contrat auquel ce paiement se rattache n'est pas un
        // doublon : l'assistant écrit le même chèque sur contracts.cheque_number
        // avant de poster le paiement qui l'encaisse.
        if (in_array($data['payment_method'] ?? '', ['check', 'cheque'], true) && ! empty($data['check_number'])) {
            $ownContractId = $data['contract_id'] ?? null;
            if (! $ownContractId && ! empty($data['reservation_id'])) {
                $ownContractId = Contract::query()
                    ->where('reservation_id', $data['reservation_id'])
                    ->whereNotIn('status', ['cancelled', 'rejected', 'expired'])
                    ->orderByDesc('created_at')
                    ->value('id');
            }
            $message = \App\Support\ChequeRegistry::duplicateMessage(
                (string) $data['check_number'],
                $data['check_bank'] ?? null,
                $ownContractId ? 'contracts' : null,
                $ownContractId ? (string) $ownContractId : null,
            );
            if ($message) {
                return ApiResponse::error($message, 422, ['check_number' => [$message]]);
            }
        }

        // Garde encaissement partiel : certaines agences refusent qu'un
        // paiement de type « solde » soit inférieur au restant dû. Quand
        // Paramètres → Paiements désactive `accept_partial`, on refuse un
        // paiement « solde » qui ne couvre pas intégralement le reste à
        // payer sur la facture visée. Les acomptes et avances n'ont pas de
        // cible explicite — on ne les bloque pas.
        // Les 3 payment_type sinistre ne se posent jamais depuis /payments :
        // ils sont le produit d'AccidentFinanceService (accidents.finance).
        // On refuse ici pour éviter qu'un agent les saisisse à la main et
        // contourne le side effect (mise à jour deductible_withheld_mad /
        // reimbursement_received_mad + audit financialAction + auto-close).
        $sinistreTypes = ['deductible_withholding', 'insurer_reimbursement', 'third_party_recovery'];
        if (in_array(($data['payment_type'] ?? null), $sinistreTypes, true)) {
            return ApiResponse::error(
                "Ce type de paiement s'enregistre depuis la fiche sinistre, pas depuis l'écran paiements.",
                422,
                ['payment_type' => ['sinistre_route_required']],
            );
        }

        if (($data['payment_type'] ?? null) === 'solde' && !empty($data['invoice_id'])) {
            $companyId = optional($request->user())->company_id;
            $acceptRaw = \App\Support\CompanyDefaults::get(
                $companyId,
                'payments.accept_partial',
                '1',
            );
            $acceptPartial = !in_array((string) $acceptRaw, ['0', 'false', 'no'], true);
            if (!$acceptPartial) {
                $invoice = Invoice::find($data['invoice_id']);
                $remaining = (float) ($invoice?->amount_due ?? 0);
                if ($remaining > 0 && (float) $data['amount'] + 0.01 < $remaining) {
                    return ApiResponse::error(
                        'Les paiements partiels ne sont pas autorisés : le montant doit couvrir le solde ('.number_format($remaining, 2).').',
                        422,
                        ['amount' => ['partial_not_allowed']],
                    );
                }
            }
        }

        $payment = null;
        DB::transaction(function () use (&$payment, $data, $request) {
            $payment = Payment::create([
                'id' => $data['id'] ?? (string) Str::uuid(),
                'company_id' => optional($request->user())->company_id,
                'branch_id' => $data['branch_id'] ?? optional($request->user())->branch_id,
                'payment_number' => $this->generatePaymentNumber(),
                'customer_id' => $data['customer_id'],
                'contract_id' => $data['contract_id'] ?? null,
                'reservation_id' => $data['reservation_id'] ?? null,
                'invoice_id' => $data['invoice_id'] ?? null,
                'payment_method' => $data['payment_method'],
                'payment_type' => $data['payment_type'] ?? null,
                'payment_direction' => $data['payment_direction'] ?? 'incoming',
                'amount' => $data['amount'],
                'currency_code' => $data['currency_code'] ?? 'MAD',
                'amount_allocated' => 0,
                'amount_unallocated' => $data['amount'],
                'status' => 'received',
                'payment_date' => $data['payment_date'],
                'bank_account_id' => $data['bank_account_id'] ?? null,
                'external_reference' => $data['external_reference'] ?? null,
                'check_number' => $data['check_number'] ?? null,
                'check_date' => $data['check_date'] ?? null,
                'check_bank' => $data['check_bank'] ?? null,
                'notes' => $data['notes'] ?? null,
                'received_by_user_id' => optional($request->user())->id,
            ]);

            app(\App\Services\ScanEvidenceService::class)->attach(
                $data['cheque_document_id'] ?? null,
                'payment',
                $payment->id,
                $request->user(),
                title: trim('Chèque '.($data['check_number'] ?? '')) ?: 'Preuve '.($payment->payment_number ?? ''),
            );

            // Une caution (Franchise d'assurance) n'est pas un encaissement :
            // elle rejoint les franchises (contract_deposits, statut « held »)
            // et ne s'impute sur aucune facture.
            if (($data['payment_type'] ?? null) === 'caution') {
                $this->recordFranchise($payment, $request);
            } elseif (! empty($data['allocations'])) {
                $this->allocatePayment($payment, $data['allocations'], optional($request->user())->id);
            }

            // Auto-promotion : un contrat « brouillon » n'est qu'une saisie
            // en cours. Dès qu'un paiement (loyer, avance, solde) OU une
            // franchise d'assurance / caution est encaissé, l'argent scelle
            // l'engagement et le contrat passe directement en `approved`.
            if (!empty($payment->contract_id)) {
                $this->maybePromoteContract($payment->contract_id, optional($request->user())->id);
            }
            // Même logique quand le paiement est rattaché à une réservation :
            // on promeut n'importe quel contrat brouillon/signé du même
            // client+véhicule.
            if (!empty($payment->reservation_id)) {
                $reservation = \App\Models\Reservation::withoutGlobalScopes()
                    ->find($payment->reservation_id);
                if ($reservation && $reservation->customer_id && $reservation->vehicle_id) {
                    $linkedDraft = Contract::withoutGlobalScopes()
                        ->where('customer_id', $reservation->customer_id)
                        ->where('vehicle_id', $reservation->vehicle_id)
                        ->whereIn('status', ['draft', 'signed'])
                        ->orderByDesc('created_at')
                        ->first();
                    if ($linkedDraft) {
                        $this->maybePromoteContract($linkedDraft->id, optional($request->user())->id);
                    }
                }
            }
        });

        AuditLogger::financialAction(
            action: 'payment_created',
            subject: $payment,
            user: $request->user(),
            request: $request,
            label: 'Paiement enregistré',
            after: ['amount' => $payment->amount, 'method' => $payment->payment_method],
        );
        $this->notifications->notifyRoles(
            roleCodes: ['COMPTABLE', 'DIRECTEUR', 'ADMIN'],
            category: 'payment.received',
            title: 'Paiement recu',
            body: 'Paiement '.$payment->payment_number.' enregistre.',
            module: 'finance',
            priority: 'normal',
            customerId: $payment->customer_id,
            entity: $payment,
            linkUrl: '/finance/payments',
        );

        return ApiResponse::success($payment->fresh(['allocations', 'customer']), null, null, 201);
    }

    /** GET /v1/payments/{payment}/receipt — download a payment receipt PDF. */
    public function receipt(Request $request, Payment $payment): \Symfony\Component\HttpFoundation\Response
    {
        $payment->load(['customer.individualProfile', 'customer.companyProfile']);
        $invoice = $payment->invoice_id ? Invoice::find($payment->invoice_id) : null;

        $customer = $payment->customer;
        $customerName = '—';
        if ($customer) {
            if (method_exists($customer, 'displayName')) {
                $customerName = $customer->displayName();
            } else {
                $ind = trim(($customer->individualProfile->first_name ?? '').' '.($customer->individualProfile->last_name ?? ''));
                $customerName = $ind !== '' ? $ind : ($customer->companyProfile->legal_name ?? '—');
            }
        }

        $methods = [
            'cash' => 'Espèces', 'cheque' => 'Chèque', 'check' => 'Chèque',
            'bank_transfer' => 'Virement', 'transfer' => 'Virement', 'card' => 'Carte',
            'mobile' => 'Mobile', 'wallet' => 'Portefeuille', 'online' => 'En ligne',
        ];

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.receipt', [
            'payment' => $payment,
            'invoice' => $invoice,
            'customerName' => $customerName,
            'company' => null,
            'methodLabel' => $methods[strtolower((string) $payment->payment_method)] ?? ($payment->payment_method ?? '—'),
            'reference' => $payment->external_reference ?: $payment->bank_reference,
            'title' => 'Reçu '.($payment->payment_number ?? ''),
        ]);

        return $pdf->download('recu-'.($payment->payment_number ?? substr($payment->id, 0, 8)).'.pdf');
    }

    public function allocate(Request $request, Payment $payment): JsonResponse
    {
        $data = $request->validate([
            'allocations' => ['required', 'array', 'min:1'],
            'allocations.*.invoice_id' => ['nullable', 'uuid'],
            'allocations.*.contract_installment_id' => ['nullable', 'uuid'],
            'allocations.*.amount_allocated' => ['required', 'numeric', 'min:0.01'],
            'allocations.*.notes' => ['nullable', 'string'],
        ]);

        DB::transaction(function () use ($payment, $data, $request) {
            $this->allocatePayment($payment, $data['allocations'], optional($request->user())->id);
        });

        AuditLogger::financialAction(
            action: 'payment_allocated',
            subject: $payment,
            user: $request->user(),
            request: $request,
            label: 'Paiement alloué',
            after: ['allocations' => $data['allocations']],
        );

        return ApiResponse::success($payment->fresh(['allocations.invoice', 'allocations.installment']));
    }

    /**
     * POST /payments/{payment}/cheque-status
     *
     * Marque un paiement par chèque comme « encaissé » (cleared) ou
     * « rejeté » (bounced). Le rejet renverse le paiement : status passe
     * à `reversed`, les affectations sont libérées, et le numéro de
     * chèque redevient disponible via le ChequeRegistry (qui exclut déjà
     * `reversed` de son index). Le cas « encaissé » ne change pas le
     * statut du paiement mais consigne la date d'encaissement.
     *
     * N'accepte que des paiements dont `payment_method = 'check'`.
     */
    public function updateChequeStatus(Request $request, Payment $payment): JsonResponse
    {
        if ($payment->payment_method !== 'check') {
            return ApiResponse::error(
                'Ce paiement n\'est pas un chèque.',
                422,
                ['payment_method' => [$payment->payment_method]],
            );
        }

        $data = $request->validate([
            'cheque_status' => ['required', 'in:pending,cleared,bounced'],
            'cashed_at' => ['nullable', 'date'],
            'bounce_reason' => ['nullable', 'string', 'max:255'],
        ]);

        $before = [
            'cheque_status' => $payment->cheque_status,
            'status' => $payment->status,
            'cheque_cashed_at' => optional($payment->cheque_cashed_at)->toIso8601String(),
            'cheque_bounce_reason' => $payment->cheque_bounce_reason,
        ];

        DB::transaction(function () use ($payment, $data) {
            $payment->cheque_status = $data['cheque_status'];

            if ($data['cheque_status'] === 'cleared') {
                $payment->cheque_cashed_at = $data['cashed_at'] ?? now();
                $payment->cheque_bounce_reason = null;
                // Un chèque encaissé confirme simplement l'entrée de
                // trésorerie — on laisse le statut du paiement tel qu'il
                // était (généralement `received`).
            } elseif ($data['cheque_status'] === 'bounced') {
                $payment->cheque_cashed_at = null;
                $payment->cheque_bounce_reason = $data['bounce_reason'] ?? null;
                $payment->status = 'reversed';
                // Chèque rejeté : on détache ses affectations et on
                // rafraîchit les factures touchées pour que leur solde
                // remonte. Le ChequeRegistry réexclut déjà `reversed`.
                $touchedInvoiceIds = $payment->allocations()->pluck('invoice_id')->filter()->unique()->all();
                $payment->allocations()->delete();
                $payment->amount_allocated = 0;
                $payment->amount_unallocated = (float) $payment->amount;
                foreach ($touchedInvoiceIds as $invoiceId) {
                    if ($invoice = Invoice::find($invoiceId)) {
                        $invoice->refreshPaymentStatus();
                    }
                }
            } else {
                // pending : on repasse à l'état de départ, utile pour
                // corriger une saisie précipitée.
                $payment->cheque_cashed_at = null;
                $payment->cheque_bounce_reason = null;
                if ($payment->status === 'reversed') {
                    $payment->status = 'received';
                    $payment->amount_unallocated = (float) $payment->amount - (float) $payment->amount_allocated;
                }
            }
            $payment->save();
        });

        $payment = $payment->fresh(['allocations']);

        $after = [
            'cheque_status' => $payment->cheque_status,
            'status' => $payment->status,
            'cheque_cashed_at' => optional($payment->cheque_cashed_at)->toIso8601String(),
            'cheque_bounce_reason' => $payment->cheque_bounce_reason,
        ];

        AuditLogger::financialAction(
            action: $data['cheque_status'] === 'bounced'
                ? 'payment_cheque_bounced'
                : ($data['cheque_status'] === 'cleared' ? 'payment_cheque_cleared' : 'payment_cheque_pending'),
            subject: $payment,
            user: $request->user(),
            request: $request,
            label: match ($data['cheque_status']) {
                'bounced' => 'Chèque rejeté',
                'cleared' => 'Chèque encaissé',
                default => 'Chèque remis en attente',
            },
            before: $before,
            after: $after,
        );

        if ($data['cheque_status'] === 'bounced') {
            $this->notifications->notifyRoles(
                roleCodes: ['COMPTABLE', 'DIRECTEUR', 'ADMIN', 'CONTENTIEUX'],
                category: 'payment.cheque_bounced',
                title: 'Chèque rejeté',
                body: 'Chèque '.$payment->payment_number.' rejeté — paiement renversé.',
                module: 'finance',
                priority: 'high',
                customerId: $payment->customer_id,
                entity: $payment,
                linkUrl: '/finance/payments',
            );
        }

        return ApiResponse::success($payment);
    }

    public function removeAllocation(PaymentAllocation $allocation): JsonResponse
    {
        $paymentId = $allocation->payment_id;
        $invoiceId = $allocation->invoice_id;

        DB::transaction(function () use ($allocation, $invoiceId) {
            $allocation->delete();
            if ($invoiceId && ($invoice = Invoice::find($invoiceId))) {
                $invoice->refreshPaymentStatus();
            }
        });

        $payment = Payment::find($paymentId);
        if ($payment) {
            $payment->recalculateAllocation();
        }

        return ApiResponse::message('Allocation removed');
    }

    private function recordFranchise(Payment $payment, Request $request): void
    {
        if (\App\Models\ContractDeposit::query()->where('source_payment_id', $payment->id)->exists()) {
            return;
        }

        $contractId = $payment->contract_id;
        if (! $contractId && $payment->reservation_id) {
            $contractId = \App\Models\Contract::query()
                ->where('reservation_id', $payment->reservation_id)
                ->whereNotIn('status', ['cancelled', 'rejected', 'expired'])
                ->orderByDesc('created_at')
                ->value('id');
        }

        $reservationId = $payment->reservation_id;
        if (! $reservationId && $payment->contract_id) {
            $reservationId = \App\Models\Contract::query()
                ->whereKey($payment->contract_id)
                ->value('reservation_id');
        }

        $isCheque = in_array($payment->payment_method, ['check', 'cheque'], true);

        \App\Models\ContractDeposit::query()->create([
            'company_id' => $payment->company_id,
            'branch_id' => $payment->branch_id,
            'contract_id' => $contractId,
            'reservation_id' => $reservationId,
            'customer_id' => $payment->customer_id,
            'amount' => $payment->amount,
            'method' => match ($payment->payment_method) {
                'check', 'cheque' => 'cheque',
                'cash' => 'cash',
                'bank_transfer' => 'bank_transfer',
                'card' => 'card',
                default => 'other',
            },
            'check_number' => $isCheque ? $payment->check_number : null,
            'check_bank' => $isCheque ? $payment->check_bank : null,
            'check_date' => $isCheque ? $payment->check_date : null,
            'status' => \App\Models\ContractDeposit::STATUS_HELD,
            'notes' => 'Saisie depuis Paiements ('.($payment->payment_number ?? $payment->id).').',
            'collected_by' => $request->user()?->id,
            'collected_at' => $payment->payment_date ?? now(),
            'source_payment_id' => $payment->id,
        ]);
    }

    private function allocatePayment(Payment $payment, array $allocations, ?string $userId): void
    {
        $already = (float) $payment->allocations()->sum('amount_allocated');
        $remaining = (float) $payment->amount - $already;
        $touchedInvoices = [];

        foreach ($allocations as $row) {
            $amt = (float) $row['amount_allocated'];
            if ($amt <= 0) {
                continue;
            }
            if ($amt > $remaining + 0.001) {
                throw new \RuntimeException('Allocation exceeds unallocated amount of payment.');
            }

            PaymentAllocation::create([
                'id' => (string) Str::uuid(),
                'payment_id' => $payment->id,
                'invoice_id' => $row['invoice_id'] ?? null,
                'contract_installment_id' => $row['contract_installment_id'] ?? null,
                'amount_allocated' => $amt,
                'allocated_at' => now(),
                'allocated_by_user_id' => $userId,
                'notes' => $row['notes'] ?? null,
            ]);

            $remaining -= $amt;

            if (! empty($row['invoice_id'])) {
                $touchedInvoices[$row['invoice_id']] = true;
            }

            if (! empty($row['contract_installment_id'])) {
                $inst = ContractInstallment::find($row['contract_installment_id']);
                if ($inst) {
                    $inst->total_paid_amount = (float) ($inst->total_paid_amount ?? 0) + $amt;
                    $inst->balance_amount = max(0, (float) ($inst->total_due_amount ?? 0) - (float) $inst->total_paid_amount);
                    if ($inst->balance_amount <= 0) {
                        $inst->installment_status = 'paid';
                    } elseif ((float) $inst->total_paid_amount > 0) {
                        $inst->installment_status = 'partial';
                    }
                    $inst->save();
                }
            }
        }

        foreach (array_keys($touchedInvoices) as $invoiceId) {
            $invoice = Invoice::find($invoiceId);
            if ($invoice) {
                $invoice->refreshPaymentStatus();
            }
        }

        $payment->recalculateAllocation();
    }

    /**
     * Honore Paramètres → Paiements (payment_number_prefix). On conserve
     * la coupure mensuelle historique (PAY-202612-00001) pour ne pas
     * mélanger les séquences entre deux mois quand la saisie reprend
     * à 1. Le padding de 5 reste le défaut si rien n'est configuré.
     */
    private function generatePaymentNumber(): string
    {
        $companyId = optional(request()?->user())->company_id;
        $rawPrefix = (string) \App\Support\CompanyDefaults::get($companyId, 'payments.payment_number_prefix', 'PAY-');
        $base = \App\Support\NumberingPrefix::normalize($rawPrefix, 'PAY-');
        $prefix = $base . now()->format('Ym') . '-';
        $last = Payment::where('payment_number', 'like', $prefix . '%')
            ->orderByDesc('payment_number')->value('payment_number');
        $seq = $last ? (int) substr($last, strlen($prefix)) + 1 : 1;

        return $prefix . str_pad((string) $seq, 5, '0', STR_PAD_LEFT);
    }

    /**
     * Si le contrat identifié est encore en `draft`, on le promeut vers
     * `signed` (= Approuvé côté UI) et on inscrit l'événement dans
     * `contract_history`. Un contrat qui a reçu de l'argent n'est plus
     * un brouillon : il engage les deux parties.
     */
    /**
     * Dès qu'un encaissement — loyer, avance, solde OU franchise d'assurance /
     * caution — est enregistré contre un contrat brouillon, on le passe
     * directement en `approved` : l'argent reçu scelle l'engagement et il n'y
     * a plus de raison de laisser le dossier en « brouillon » dans l'UI.
     *
     * Règle métier : brouillon → approuvé est automatique à partir du
     * premier paiement reçu. L'étape « signed » historique (signature
     * physique du client) est aussi marquée pour la cohérence des exports,
     * mais le statut visible côté agents est `approved`.
     */
    private function maybePromoteContract(string $contractId, ?string $actorUserId): void
    {
        $contract = Contract::withoutGlobalScopes()->find($contractId);
        if (!$contract || !in_array($contract->status, ['draft', 'signed'], true)) {
            return;
        }
        $previous = $contract->status;

        // Seuil d'approbation : si Paramètres → Contrats fixe un plafond
        // (approval_threshold_mad), un contrat dont le montant engagé atteint
        // ce seuil ne peut pas s'auto-approuver — il bascule en
        // `pending_approval` et attend qu'un directeur confirme. Zéro ou
        // non configuré = pas de plafond, comportement historique.
        $threshold = (float) \App\Support\CompanyDefaults::get(
            $contract->company_id,
            'contracts.approval_threshold_mad',
            0,
        );
        $amount = max(
            (float) ($contract->base_amount ?? 0),
            (float) ($contract->monthly_payment ?? 0) * 12,
        );
        if ($threshold > 0 && $amount >= $threshold) {
            $contract->status = 'pending_approval';
        } else {
            $contract->status = 'approved';
        }
        $contract->signed_at = $contract->signed_at ?? now();
        if (\Schema::hasColumn('contracts', 'approved_by') && $contract->status === 'approved') {
            $contract->approved_by = $actorUserId;
        }
        $contract->save();

        try {
            ContractHistory::query()->create([
                'id' => (string) Str::uuid(),
                'contract_id' => $contract->id,
                'action' => 'payment_auto_promoted',
                'from_status' => $previous,
                'to_status' => $contract->status,
                'actor_id' => $actorUserId,
                'at' => now(),
            ]);
        } catch (\Throwable) {
            // L'historique rate ne doit pas casser l'enregistrement du paiement.
        }
    }

    /** GET /v1/payments/export.xlsx — honors index() filters. */
    public function export(Request $request)
    {
        $q = Payment::query()->with([
            'customer.individualProfile',
            'customer.companyProfile',
            'contract.vehicle.brand',
            'contract.vehicle.model',
            'reservation.vehicle.brand',
            'reservation.vehicle.model',
        ]);

        if ($status = $request->query('status')) {
            $q->where('status', $status);
        }
        if ($method = $request->query('payment_method')) {
            $q->where('payment_method', $method);
        }
        if ($dir = $request->query('payment_direction')) {
            $q->where('payment_direction', $dir);
        }
        if ($customer = $request->query('customer_id')) {
            $q->where('customer_id', $customer);
        }
        if ($contract = $request->query('contract_id')) {
            $q->where('contract_id', $contract);
        }
        if ($reservation = $request->query('reservation_id')) {
            $q->where('reservation_id', $reservation);
        }
        if ($branch = $request->query('branch_id')) {
            $q->where('branch_id', $branch);
        }
        if ($from = $request->query('from')) {
            $q->whereDate('payment_date', '>=', $from);
        }
        if ($to = $request->query('to')) {
            $q->whereDate('payment_date', '<=', $to);
        }
        if ($search = $request->query('search')) {
            $q->where(function ($w) use ($search) {
                $w->where('payment_number', 'like', "%{$search}%")
                    ->orWhere('external_reference', 'like', "%{$search}%")
                    ->orWhere('check_number', 'like', "%{$search}%");
            });
        }

        $rows = [];
        $q->orderByDesc('payment_date')->orderByDesc('created_at')->limit(10000)->chunk(500, function ($chunk) use (&$rows) {
            foreach ($chunk as $p) {
                $cust = $p->customer;
                $ind = $cust?->individualProfile;
                $comp = $cust?->companyProfile;
                $customerName = $ind
                    ? trim(($ind->first_name ?? '').' '.($ind->last_name ?? ''))
                    : (($comp->trade_name ?? null) ?: ($comp->legal_name ?? ''));
                $v = $p->contract?->vehicle ?? $p->reservation?->vehicle;
                $vehicle = $v
                    ? trim(($v->brand?->name ?? $v->brand_name ?? '').' '.($v->model?->model_name ?? $v->model?->name ?? $v->model_name ?? '')
                        .($v->registration_number ? ' · '.$v->registration_number : ''))
                    : '';
                $rows[] = [
                    $p->payment_number,
                    $p->payment_direction ?? 'incoming',
                    $p->payment_type ?? '',
                    $p->payment_method ?? '',
                    $p->status,
                    $customerName ?: ($cust?->customer_code ?? ''),
                    $vehicle,
                    optional($p->contract)->contract_number ?? '',
                    optional($p->payment_date)->format('Y-m-d') ?? '',
                    (float) ($p->amount ?? 0),
                    (float) ($p->amount_allocated ?? 0),
                    (float) ($p->amount_unallocated ?? 0),
                    $p->currency_code ?? 'MAD',
                    $p->external_reference ?? '',
                    $p->check_number ?? '',
                ];
            }
        });

        $path = \App\Services\SimpleXlsxWriter::make('Paiements', [
            'N° paiement',
            'Sens',
            'Type',
            'Mode',
            'Statut',
            'Client',
            'Véhicule',
            'Contrat',
            'Date',
            'Montant',
            'Alloué',
            'Non alloué',
            'Devise',
            'Référence',
            'N° chèque',
        ], $rows);

        $filename = 'paiements-'.now()->format('Ymd-His').'.xlsx';

        return response()->download($path, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }
}
