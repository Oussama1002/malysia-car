<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Payment;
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
 *
 * Chaque méthode est transactionnelle et appelle AuditLogger::financialAction.
 * Auto-clôture : dès que deductible_withheld + reimbursement_received ≥ final_cost
 * et que l'accident est en invoiced_insurer, on bascule en closed.
 */
class AccidentFinanceService
{
    public function __construct(private readonly AccidentService $accidents) {}

    /**
     * Retient tout ou partie d'une caution client comme franchise sinistre.
     * Crée un nouveau Payment de type `deductible_withholding` et incrémente
     * `deductible_withheld_mad` sur l'accident. Ne touche pas au Payment
     * caution d'origine : la relation se lit par accident_id + contract_id.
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

        return DB::transaction(function () use ($accident, $amount, $user, $note, $sourcePaymentId) {
            $caution = Payment::query()
                ->where('contract_id', $accident->contract_id)
                ->where('payment_type', 'caution')
                ->where('status', '!=', 'reversed')
                ->orderByDesc('payment_date')
                ->first();

            if (! $caution) {
                throw new RuntimeException("Aucune caution encaissée n'est disponible sur le contrat pour retenir une franchise.");
            }
            if ((float) $caution->amount < $amount) {
                throw new RuntimeException("Le montant de la franchise retenue dépasse la caution disponible ({$caution->amount}).");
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
                'external_reference' => $sourcePaymentId,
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

        $recoveryPaid = (float) Payment::query()
            ->where('accident_id', $accident->id)
            ->where('payment_type', 'third_party_recovery')
            ->where('status', '!=', 'reversed')
            ->sum('amount');

        $netCost = $final - $deductible - $reimbursement - $recoveryPaid;

        return [
            'estimated'              => $estimated,
            'final'                  => $final,
            'deductibleWithheld'     => $deductible,
            'reimbursementReceived'  => $reimbursement,
            'thirdPartyRecoveryPaid' => $recoveryPaid,
            'netCost'                => $netCost,
            'openBalance'            => max(0.0, $netCost),
        ];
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
        $covered = (float) $accident->deductible_withheld_mad + (float) $accident->reimbursement_received_mad;
        if ($covered + 0.01 >= $final) {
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
        $prefix = (string) CompanyDefaults::get($companyId, 'invoicing.payment_number_prefix', 'PAY-');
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
