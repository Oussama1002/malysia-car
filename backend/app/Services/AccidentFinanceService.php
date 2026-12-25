<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\User;
use App\Models\VehicleAccident;
use App\Support\CompanyDefaults;
use App\Support\NumberingPrefix;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Orchestration des 3 flux financiers d'un sinistre :
 *  - retenue d'une franchise sur la caution client (payment_type=caution → deductible_withholding)
 *  - encaissement d'une indemnité assureur (payment_type=insurer_reimbursement)
 *  - génération d'une facture de recouvrement au tiers (invoice_kind=recovery_third_party)
 *  - encaissement du règlement du tiers sur cette facture (payment_type=third_party_recovery)
 *
 * Chaque méthode est transactionnelle, verrouille l'accident et appelle
 * AuditLogger::financialAction. Auto-clôture : dès que franchise + indemnité
 * + recouvrement tiers (HT) ≥ final_cost et que l'accident est en
 * invoiced_insurer, on bascule en closed.
 */
class AccidentFinanceService
{
    public function __construct(private readonly AccidentService $accidents) {}

    /** Statuts d'un Payment qui ne représentent plus de l'argent détenu. */
    private const DEAD_STATUSES = ['reversed', 'refunded', 'cancelled'];

    /**
     * Retient tout ou partie de la caution client comme franchise sinistre.
     * Crée un Payment `deductible_withholding` et incrémente
     * `deductible_withheld_mad` sur l'accident.
     *
     * La caution est un pot au niveau du contrat : disponible = cautions
     * encaissées − franchises déjà retenues (tous sinistres du contrat
     * confondus). Les lignes caution sont verrouillées pour que deux
     * retenues simultanées ne dépassent pas le pot.
     *
     * Déviation spec §5.1.3 : on ne crée pas de remboursement automatique
     * du reliquat — l'argent n'a pas bougé tant que l'agent ne l'a pas
     * rendu. Le reliquat est exposé (summary.cautionAvailable) et restitué
     * par le flux habituel au retour du véhicule.
     */
    public function withholdDeductible(
        VehicleAccident $accident,
        float $amount,
        ?User $user,
        ?string $note = null,
        ?string $sourcePaymentId = null,
    ): Payment {
        if ($amount <= 0) {
            throw new RuntimeException('Le montant de la franchise retenue doit être supérieur à zéro.');
        }
        if (! $accident->contract_id) {
            throw new RuntimeException('Franchise non applicable : ce sinistre n\'est rattaché à aucun contrat.');
        }
        $companyId = $accident->vehicle?->company_id ?? $user?->company_id;
        if ((string) CompanyDefaults::get($companyId, 'accidents.deductible_applies_to_client', '1') !== '1') {
            throw new RuntimeException("Retenue désactivée : Paramètres → Sinistres indique que la franchise ne s'applique pas au client.");
        }

        return DB::transaction(function () use ($accident, $amount, $user, $note, $sourcePaymentId) {
            $accident = $this->lockAccident($accident);

            $cautions = Payment::query()
                ->where('contract_id', $accident->contract_id)
                ->where('payment_type', 'caution')
                ->whereNotIn('status', self::DEAD_STATUSES)
                ->orderByDesc('payment_date')
                ->lockForUpdate()
                ->get();

            if ($cautions->isEmpty()) {
                throw new RuntimeException("Aucune caution encaissée n'est disponible sur le contrat pour retenir une franchise.");
            }

            $caution = $sourcePaymentId
                ? $cautions->firstWhere('id', $sourcePaymentId)
                : $cautions->first();
            if (! $caution) {
                throw new RuntimeException('La caution indiquée n\'appartient pas au contrat de ce sinistre ou n\'est plus active.');
            }

            $available = $this->cautionPool($accident->contract_id)['available'];
            if ($amount > $available + 0.001) {
                throw new RuntimeException(sprintf(
                    'Le montant de la franchise retenue dépasse la caution encore disponible (%s MAD).',
                    number_format($available, 2, ',', ' '),
                ));
            }

            $payment = Payment::create([
                'id'                 => (string) Str::uuid(),
                'company_id'         => $caution->company_id ?? $user?->company_id,
                'branch_id'          => $caution->branch_id,
                'payment_number'     => $this->nextPaymentNumber($caution->company_id),
                'customer_id'        => $caution->customer_id,
                'contract_id'        => $accident->contract_id,
                'reservation_id'     => $caution->reservation_id,
                'accident_id'        => $accident->id,
                'payment_method'     => $caution->payment_method,
                'payment_type'       => 'deductible_withholding',
                'payment_direction'  => 'incoming',
                'amount'             => $amount,
                'currency_code'      => $caution->currency_code ?? 'MAD',
                'amount_allocated'   => $amount,
                'amount_unallocated' => 0,
                'status'             => 'received',
                'payment_date'       => now()->toDateString(),
                'received_by_user_id' => $user?->getKey(),
                'notes'              => $note,
                // Caution d'origine, pour retrouver d'où vient la retenue.
                'external_reference' => $caution->id,
            ]);

            $accident->increment('deductible_withheld_mad', $amount);

            AuditLogger::financialAction(
                action: 'deductible_withholding',
                subject: $payment,
                user: $user,
                after: [
                    'accident_id' => $accident->id,
                    'amount'      => $amount,
                    'source_caution_payment_id' => $caution->id,
                    'caution_available_before'  => $available,
                    'note'        => $note,
                ],
                label: 'Franchise retenue sur caution',
            );

            $this->maybeAutoClose($accident, $user);

            return $payment->fresh();
        });
    }

    /**
     * Enregistre une indemnité reçue de l'assureur. Crée un Payment de type
     * `insurer_reimbursement` (sans customer/contract — l'argent vient de
     * l'assureur) et incrémente `reimbursement_received_mad`.
     */
    public function recordInsurerReimbursement(
        VehicleAccident $accident,
        float $amount,
        string $receivedOn,
        string $paymentMethod,
        ?User $user,
        ?string $reference = null,
        ?string $note = null,
    ): Payment {
        if ($amount <= 0) {
            throw new RuntimeException("Le montant de l'indemnité doit être supérieur à zéro.");
        }

        return DB::transaction(function () use ($accident, $amount, $receivedOn, $paymentMethod, $user, $reference, $note) {
            $accident = $this->lockAccident($accident);
            $companyId = $user?->company_id ?? $accident->vehicle?->company_id;

            $payment = Payment::create([
                'id'                 => (string) Str::uuid(),
                'company_id'         => $companyId,
                'branch_id'          => $user?->branch_id,
                'payment_number'     => $this->nextPaymentNumber($companyId),
                'customer_id'        => null,
                'contract_id'        => $accident->contract_id,
                'reservation_id'     => null,
                'accident_id'        => $accident->id,
                'payment_method'     => $paymentMethod,
                'payment_type'       => 'insurer_reimbursement',
                'payment_direction'  => 'incoming',
                'amount'             => $amount,
                'currency_code'      => 'MAD',
                'amount_allocated'   => $amount,
                'amount_unallocated' => 0,
                'status'             => 'received',
                'payment_date'       => $receivedOn,
                'external_reference' => $reference,
                'received_by_user_id' => $user?->getKey(),
                'notes'              => $note,
            ]);

            $accident->increment('reimbursement_received_mad', $amount);

            // Compat insurance_claims : cumul indemnité.
            if ($accident->insurance_claim_number) {
                $claim = $accident->insuranceClaims()->first();
                if ($claim) {
                    $claim->reimbursed_amount = (float) ($claim->reimbursed_amount ?? 0) + $amount;
                    $claim->save();
                }
            }

            AuditLogger::financialAction(
                action: 'insurer_reimbursement',
                subject: $payment,
                user: $user,
                after: [
                    'accident_id' => $accident->id,
                    'amount'      => $amount,
                    'received_on' => $receivedOn,
                    'reference'   => $reference,
                ],
                label: 'Indemnité assureur encaissée',
            );

            $this->maybeAutoClose($accident, $user);

            return $payment->fresh();
        });
    }

    /**
     * Génère une facture de recouvrement au tiers responsable, basée sur
     * `final_cost`. TVA = invoicing.default_tva_pct, due_date = issue + net.
     * Numéro séparé via accidents.recovery_invoice_prefix/_padding.
     */
    public function generateThirdPartyInvoice(
        VehicleAccident $accident,
        ?User $user,
        ?float $taxRate = null,
        ?string $dueDate = null,
    ): Invoice {
        if ($accident->responsible_party !== 'third_party' && $accident->responsible_party !== 'insurance') {
            throw new RuntimeException("Facture de recouvrement réservée aux sinistres dont la responsabilité est au tiers ou à l'assureur.");
        }
        $amount = (float) ($accident->final_cost ?? 0);
        if ($amount <= 0) {
            throw new RuntimeException('Coût final requis pour générer la facture de recouvrement.');
        }

        return DB::transaction(function () use ($accident, $user, $taxRate, $dueDate, $amount) {
            $companyId = $user?->company_id ?? $accident->vehicle?->company_id;
            $vatPct = $taxRate ?? (float) CompanyDefaults::get($companyId, 'invoicing.default_tva_pct', 20);
            $netDays = (int) CompanyDefaults::get($companyId, 'invoicing.default_net_days', 30);
            $issue = now()->toDateString();
            $due = $dueDate ?: Carbon::parse($issue)->addDays(max(0, $netDays))->toDateString();

            $invoice = Invoice::create([
                'id'              => (string) Str::uuid(),
                'company_id'      => $companyId,
                'branch_id'       => $user?->branch_id,
                'invoice_number'  => $this->nextRecoveryInvoiceNumber($companyId),
                'invoice_type'    => 'service',
                'invoice_kind'    => 'recovery_third_party',
                'accident_id'     => $accident->id,
                'customer_id'     => null,
                'contract_id'     => $accident->contract_id,
                'issue_date'      => $issue,
                'due_date'        => $due,
                'currency_code'   => 'MAD',
                'status'          => 'issued',
                'issued_at'       => now(),
                'notes'           => $this->recoveryNotes($accident),
                'created_by'      => $user?->getKey(),
            ]);

            $taxAmount = round($amount * $vatPct / 100, 2);

            InvoiceLine::create([
                'id'                      => (string) Str::uuid(),
                'invoice_id'              => $invoice->id,
                'position'                => 1,
                'line_type'               => 'recovery',
                'description'             => sprintf(
                    'Recouvrement sinistre du %s — véhicule %s',
                    Carbon::parse($accident->accident_date)->format('d/m/Y'),
                    $accident->vehicle?->registration_number ?? $accident->vehicle_id,
                ),
                'quantity'                => 1,
                'unit_price'              => $amount,
                'discount_amount'         => 0,
                'tax_rate'                => $vatPct,
                'tax_amount'              => $taxAmount,
                'line_total'              => $amount + $taxAmount,
                'metadata'                => [
                    'accident_id'   => $accident->id,
                    'third_party'   => [
                        'name'           => $accident->third_party_name,
                        'cin'            => $accident->third_party_cin,
                        'insurer'        => $accident->third_party_insurer,
                        'policy_number'  => $accident->third_party_policy_number,
                        'license_plate'  => $accident->third_party_license_plate,
                    ],
                ],
            ]);

            $invoice->refresh();
            $invoice->recalculateTotals();
            $invoice->save();

            AuditLogger::financialAction(
                action: 'recovery_invoice_generated',
                subject: $invoice,
                user: $user,
                after: [
                    'accident_id'  => $accident->id,
                    'amount_ht'    => $amount,
                    'tax_amount'   => $taxAmount,
                    'invoice_kind' => 'recovery_third_party',
                ],
                label: 'Facture de recouvrement émise',
            );

            return $invoice->fresh(['lines']);
        });
    }

    /**
     * Enregistre un règlement du tiers responsable (ou de son assureur) sur
     * la facture de recouvrement. Crée un Payment `third_party_recovery`
     * affecté à la facture, ce qui met à jour son reste dû et son statut.
     *
     * Sans facture de recouvrement émise, le règlement est refusé : c'est
     * elle qui porte le montant dû et le nom du tiers.
     */
    public function recordThirdPartyRecovery(
        VehicleAccident $accident,
        float $amount,
        string $receivedOn,
        string $paymentMethod,
        ?User $user,
        ?string $invoiceId = null,
        ?string $reference = null,
        ?string $note = null,
    ): Payment {
        if ($amount <= 0) {
            throw new RuntimeException('Le montant du recouvrement doit être supérieur à zéro.');
        }

        return DB::transaction(function () use ($accident, $amount, $receivedOn, $paymentMethod, $user, $invoiceId, $reference, $note) {
            $accident = $this->lockAccident($accident);

            $invoice = Invoice::query()
                ->where('accident_id', $accident->id)
                ->where('invoice_kind', 'recovery_third_party')
                ->whereNotIn('status', ['cancelled', 'draft'])
                ->when($invoiceId, fn ($q) => $q->whereKey($invoiceId))
                ->orderByDesc('issue_date')
                ->lockForUpdate()
                ->first();

            if (! $invoice) {
                throw new RuntimeException($invoiceId
                    ? 'Cette facture de recouvrement n\'appartient pas à ce sinistre ou a été annulée.'
                    : 'Générez d\'abord la facture de recouvrement au tiers avant d\'enregistrer son règlement.');
            }

            $due = (float) $invoice->amount_due;
            if ($amount > $due + 0.001) {
                throw new RuntimeException(sprintf(
                    'Le montant dépasse le reste dû sur la facture %s (%s MAD).',
                    $invoice->invoice_number,
                    number_format($due, 2, ',', ' '),
                ));
            }

            $companyId = $invoice->company_id ?? $user?->company_id;

            $payment = Payment::create([
                'id'                 => (string) Str::uuid(),
                'company_id'         => $companyId,
                'branch_id'          => $invoice->branch_id ?? $user?->branch_id,
                'payment_number'     => $this->nextPaymentNumber($companyId),
                'customer_id'        => null,
                'contract_id'        => $accident->contract_id,
                'reservation_id'     => null,
                'accident_id'        => $accident->id,
                'payment_method'     => $paymentMethod,
                'payment_type'       => 'third_party_recovery',
                'payment_direction'  => 'incoming',
                'amount'             => $amount,
                'currency_code'      => $invoice->currency_code ?? 'MAD',
                'amount_allocated'   => $amount,
                'amount_unallocated' => 0,
                'status'             => 'received',
                'payment_date'       => $receivedOn,
                'external_reference' => $reference,
                'received_by_user_id' => $user?->getKey(),
                'notes'              => $note,
            ]);

            PaymentAllocation::create([
                'id'                   => (string) Str::uuid(),
                'payment_id'           => $payment->id,
                'invoice_id'           => $invoice->id,
                'amount_allocated'     => $amount,
                'allocated_at'         => now(),
                'allocated_by_user_id' => $user?->getKey(),
                'notes'                => 'Recouvrement sinistre',
            ]);
            $invoice->refreshPaymentStatus();

            AuditLogger::financialAction(
                action: 'third_party_recovery',
                subject: $payment,
                user: $user,
                after: [
                    'accident_id' => $accident->id,
                    'invoice_id'  => $invoice->id,
                    'amount'      => $amount,
                    'received_on' => $receivedOn,
                    'reference'   => $reference,
                ],
                label: 'Recouvrement tiers encaissé',
            );

            $this->maybeAutoClose($accident, $user);

            return $payment->fresh();
        });
    }

    /**
     * Retourne le résumé financier du sinistre (lecture pure, pas d'audit).
     *
     * @return array<string, float>
     */
    public function summary(VehicleAccident $accident): array
    {
        $final = (float) ($accident->final_cost ?? 0);
        $estimated = (float) ($accident->estimated_damage_cost ?? 0);
        $deductible = (float) $accident->deductible_withheld_mad;
        $reimbursement = (float) $accident->reimbursement_received_mad;

        [$recoveryPaid, $recoveryPaidHt] = $this->thirdPartyRecovered($accident);

        // Le recouvrement est encaissé TTC, mais la TVA collectée n'est pas
        // à l'agence : seule la part HT vient réduire le coût du sinistre.
        $netCost = round($final - $deductible - $reimbursement - $recoveryPaidHt, 2);

        $pool = $accident->contract_id
            ? $this->cautionPool($accident->contract_id)
            : ['held' => 0.0, 'withheld' => 0.0, 'available' => 0.0];

        return [
            'estimated'                => $estimated,
            'final'                    => $final,
            'deductibleWithheld'       => $deductible,
            'reimbursementReceived'    => $reimbursement,
            'thirdPartyRecoveryPaid'   => $recoveryPaid,
            'thirdPartyRecoveryPaidHt' => $recoveryPaidHt,
            'netCost'                  => $netCost,
            'openBalance'              => max(0.0, $netCost),
            // Caution du contrat : encaissée / retenue (tous sinistres) / restante.
            'cautionHeld'              => $pool['held'],
            'cautionWithheld'          => $pool['withheld'],
            'cautionAvailable'         => $pool['available'],
        ];
    }

    /**
     * @return array{held: float, withheld: float, available: float}
     */
    private function cautionPool(string $contractId): array
    {
        $sum = fn (string $type) => (float) Payment::query()
            ->where('contract_id', $contractId)
            ->where('payment_type', $type)
            ->whereNotIn('status', self::DEAD_STATUSES)
            ->sum('amount');

        $held = $sum('caution');
        $withheld = $sum('deductible_withholding');

        return [
            'held'      => round($held, 2),
            'withheld'  => round($withheld, 2),
            'available' => round(max(0.0, $held - $withheld), 2),
        ];
    }

    /**
     * Montant recouvré auprès du tiers : [TTC encaissé, part HT].
     * La part HT suit le ratio HT/TTC de la facture de recouvrement réglée.
     *
     * @return array{0: float, 1: float}
     */
    private function thirdPartyRecovered(VehicleAccident $accident): array
    {
        $payments = Payment::query()
            ->where('accident_id', $accident->id)
            ->where('payment_type', 'third_party_recovery')
            ->whereNotIn('status', self::DEAD_STATUSES)
            ->with('allocations.invoice')
            ->get();

        $ttc = 0.0;
        $ht = 0.0;
        foreach ($payments as $p) {
            $amount = (float) $p->amount;
            $ttc += $amount;
            $invoice = $p->allocations->first()?->invoice;
            $total = (float) ($invoice?->total_amount ?? 0);
            $ratio = $total > 0 ? ((float) $invoice->subtotal_amount / $total) : 1.0;
            $ht += $amount * $ratio;
        }

        return [round($ttc, 2), round($ht, 2)];
    }

    /** Recharge l'accident verrouillé : sérialise les écritures finance concurrentes. */
    private function lockAccident(VehicleAccident $accident): VehicleAccident
    {
        return VehicleAccident::query()->whereKey($accident->getKey())->lockForUpdate()->firstOrFail();
    }

    private function maybeAutoClose(VehicleAccident $accident, ?User $user): void
    {
        $accident->refresh();
        if ($accident->status !== 'invoiced_insurer') {
            return;
        }
        $final = (float) ($accident->final_cost ?? 0);
        if ($final <= 0) {
            return;
        }
        // Couverture = franchise + indemnité + recouvrement tiers (HT).
        if ($this->summary($accident)['netCost'] <= 0.01) {
            try {
                $this->accidents->transition(
                    $accident,
                    'closed',
                    ['note' => 'Solde financier atteint — clôture automatique.'],
                    $user,
                );
            } catch (\Throwable $e) {
                \Log::warning('accident.auto_close_failed', ['accident_id' => $accident->id, 'err' => $e->getMessage()]);
            }
        }
    }

    private function nextPaymentNumber(?string $companyId): string
    {
        // Le préfixe paiement vit dans le groupe `payments` (Paramètres → Paiements).
        $prefix = (string) CompanyDefaults::get($companyId, 'payments.payment_number_prefix', 'PAY-');
        $prefix = NumberingPrefix::normalize($prefix, 'PAY-');
        $padding = max(3, min(10, (int) CompanyDefaults::get($companyId, 'invoicing.payment_number_padding', 6)));

        $latest = Payment::query()
            ->where('payment_number', 'like', $prefix.'%')
            ->orderByRaw('CAST(SUBSTRING(payment_number, ?) AS UNSIGNED) DESC', [strlen($prefix) + 1])
            ->value('payment_number');
        $seq = 1;
        if ($latest && preg_match('/^'.preg_quote($prefix, '/').'(\d+)$/', $latest, $m)) {
            $seq = (int) $m[1] + 1;
        }

        return $prefix.str_pad((string) $seq, $padding, '0', STR_PAD_LEFT);
    }

    private function nextRecoveryInvoiceNumber(?string $companyId): string
    {
        $prefix = (string) CompanyDefaults::get($companyId, 'accidents.recovery_invoice_prefix', 'REC-');
        $prefix = NumberingPrefix::normalize($prefix, 'REC-');
        $padding = max(3, min(10, (int) CompanyDefaults::get($companyId, 'accidents.recovery_invoice_padding', 6)));

        $latest = Invoice::query()
            ->where('invoice_number', 'like', $prefix.'%')
            ->orderByRaw('CAST(SUBSTRING(invoice_number, ?) AS UNSIGNED) DESC', [strlen($prefix) + 1])
            ->value('invoice_number');
        $seq = 1;
        if ($latest && preg_match('/^'.preg_quote($prefix, '/').'(\d+)$/', $latest, $m)) {
            $seq = (int) $m[1] + 1;
        }

        return $prefix.str_pad((string) $seq, $padding, '0', STR_PAD_LEFT);
    }

    private function recoveryNotes(VehicleAccident $accident): string
    {
        $parts = [
            "Sinistre #{$accident->id} du ".Carbon::parse($accident->accident_date)->format('d/m/Y'),
        ];
        if ($accident->third_party_name) {
            $parts[] = "Tiers : {$accident->third_party_name}";
        }
        if ($accident->third_party_insurer) {
            $parts[] = "Assureur tiers : {$accident->third_party_insurer}";
        }
        if ($accident->third_party_policy_number) {
            $parts[] = "Police tiers : {$accident->third_party_policy_number}";
        }

        return implode(' · ', $parts);
    }
}
