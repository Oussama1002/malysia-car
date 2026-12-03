<?php

namespace App\Console\Commands;

use App\Models\Contract;
use App\Models\ContractInstallment;
use App\Support\CompanyDefaults;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Accumule les pénalités de retard sur les échéances non soldées.
 *
 * Pilote : Paramètres → Contrats → `default_penalty_per_day` (MAD / jour).
 * À zéro (défaut), le job n'écrit rien. Pour chaque échéance dont la date est
 * dépassée et dont le solde est strictement positif, on recalcule :
 *   penalty_amount    = jours_retard × taux_journalier
 *   total_due_amount  = principal + interest + tax + penalty
 *   balance_amount    = total_due_amount − total_paid_amount
 *   installment_status = 'overdue' si balance > 0
 *
 * Idempotent : on écrase à chaque passage avec la valeur calculée, pas
 * d'incrément — un ajustement du taux côté admin se reflète au prochain cron.
 */
class AccrueOverduePenaltiesCommand extends Command
{
    protected $signature = 'driveflow:accrue-overdue-penalties';

    protected $description = 'Compute per-day late fees on overdue contract installments using contracts.default_penalty_per_day';

    public function handle(): int
    {
        $today = Carbon::today();
        $touched = 0;

        // Cache par société pour éviter N lookups.
        $rateCache = [];

        ContractInstallment::query()
            ->whereDate('due_date', '<', $today)
            ->where('balance_amount', '>', 0)
            ->whereNotIn('installment_status', ['paid', 'cancelled', 'written_off'])
            ->with(['contract:id,company_id'])
            ->chunkById(500, function ($installments) use ($today, &$touched, &$rateCache) {
                foreach ($installments as $inst) {
                    $companyId = $inst->contract?->company_id;
                    if (! array_key_exists((string) $companyId, $rateCache)) {
                        $rateCache[(string) $companyId] = (float) CompanyDefaults::get(
                            $companyId,
                            'contracts.default_penalty_per_day',
                            0,
                        );
                    }
                    $perDay = $rateCache[(string) $companyId];
                    if ($perDay <= 0) {
                        continue;
                    }

                    $due = Carbon::parse($inst->due_date);
                    $daysLate = max(0, $today->diffInDays($due, false) * -1);
                    if ($daysLate <= 0) {
                        continue;
                    }

                    $penalty = round($daysLate * $perDay, 2);
                    $principal = (float) ($inst->principal_amount ?? 0);
                    $interest = (float) ($inst->interest_amount ?? 0);
                    $tax = (float) ($inst->tax_amount ?? 0);
                    $paid = (float) ($inst->total_paid_amount ?? 0);
                    $totalDue = round($principal + $interest + $tax + $penalty, 2);
                    $balance = round($totalDue - $paid, 2);

                    $currentPenalty = (float) ($inst->penalty_amount ?? 0);
                    if (abs($currentPenalty - $penalty) < 0.005) {
                        continue; // rien n'a bougé
                    }

                    $inst->penalty_amount = $penalty;
                    $inst->total_due_amount = $totalDue;
                    $inst->balance_amount = $balance;
                    if ($balance > 0 && $inst->installment_status !== 'overdue') {
                        $inst->installment_status = 'overdue';
                    }
                    $inst->save();
                    $touched++;
                }
            });

        $this->info("Pénalités recalculées : {$touched} échéance(s).");
        return self::SUCCESS;
    }
}
