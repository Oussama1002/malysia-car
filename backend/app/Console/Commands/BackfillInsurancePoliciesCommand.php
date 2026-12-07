<?php

namespace App\Console\Commands;

use App\Models\Vehicle;
use App\Models\VehicleInsurancePolicy;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Create a placeholder insurance policy for every vehicle that only has
 * `insurance_expiry` / `insurance_start` columns and no row in
 * `vehicle_insurance_policies`. One-shot, idempotent : la commande saute
 * tout véhicule qui a déjà une police.
 *
 * `insurer_name` = « À compléter » — à corriger depuis l'onglet Assurances
 * de la fiche véhicule.
 */
class BackfillInsurancePoliciesCommand extends Command
{
    protected $signature = 'driveflow:backfill-insurance-policies
                            {--dry-run : Afficher sans écrire}';

    protected $description = "Crée une police d'assurance placeholder pour chaque véhicule sans police enregistrée";

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        $created = 0;
        $skipped = 0;

        Vehicle::query()
            ->whereNotNull('insurance_expiry')
            ->chunkById(200, function ($vehicles) use (&$created, &$skipped, $dry) {
                foreach ($vehicles as $vehicle) {
                    /** @var Vehicle $vehicle */
                    $hasPolicy = VehicleInsurancePolicy::query()
                        ->where('vehicle_id', $vehicle->id)
                        ->exists();
                    if ($hasPolicy) {
                        $skipped++;

                        continue;
                    }

                    $end = $vehicle->insurance_expiry;
                    $start = $vehicle->insurance_start
                        ?: Carbon::parse($end)->subYear();

                    if ($dry) {
                        $this->line(sprintf('Would create policy for vehicle %s (end=%s)',
                            $vehicle->id,
                            Carbon::parse($end)->format('Y-m-d'),
                        ));
                        $created++;

                        continue;
                    }

                    VehicleInsurancePolicy::create([
                        'id' => (string) Str::uuid(),
                        'vehicle_id' => $vehicle->id,
                        'insurer_name' => 'À compléter',
                        'policy_number' => 'TBD-'.substr((string) $vehicle->id, 0, 8),
                        'coverage_type' => null,
                        'start_date' => Carbon::parse($start)->format('Y-m-d'),
                        'end_date' => Carbon::parse($end)->format('Y-m-d'),
                        'premium_amount' => null,
                        'status' => Carbon::parse($end)->isPast() ? 'expired' : 'active',
                        'contractual_deductible_mad' => 0,
                        'coverages' => null,
                    ]);

                    $created++;
                }
            });

        $this->info(sprintf('%s police(s) créée(s), %d véhicule(s) sautés (police déjà présente).',
            $dry ? '[dry-run] ' . $created : $created,
            $skipped,
        ));

        return self::SUCCESS;
    }
}
