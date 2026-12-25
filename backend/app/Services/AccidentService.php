<?php

namespace App\Services;

use App\Models\AccidentDocument;
use App\Models\AccidentHistory;
use App\Models\Contract;
use App\Models\InsuranceClaim;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleAccident;
use App\Support\CompanyDefaults;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Pilote le cycle de vie d'un sinistre : déclaration, documents, transitions
 * entre les 6 états §1 de la spec, écriture de l'historique, audit.
 *
 * Toute écriture passe par AuditLogger (règle AGENTS.md).
 * Les validations business lèvent une RuntimeException avec un message
 * français actionnable pour l'agent.
 */
class AccidentService
{
    /** Ordre linéaire de référence — rollback admin uniquement (non géré ici). */
    public const STATUSES = [
        'declared',
        'documented',
        'quoted',
        'under_repair',
        'repaired',
        'invoiced_insurer',
        'closed',
    ];

    /** Matrice §1 — depuis → autorisés. */
    private const ALLOWED = [
        'declared'          => ['documented'],
        'documented'        => ['quoted'],
        'quoted'            => ['under_repair'],
        'under_repair'      => ['repaired'],
        'repaired'          => ['invoiced_insurer', 'closed'],
        'invoiced_insurer'  => ['closed'],
        'closed'            => [],
    ];

    public function declare(Vehicle $vehicle, array $data, ?User $user = null): VehicleAccident
    {
        return DB::transaction(function () use ($vehicle, $data, $user) {
            $accidentDate = Carbon::parse($data['accident_date']);
            $policy = $vehicle->activeInsurancePolicy($accidentDate);

            $accident = VehicleAccident::create([
                'vehicle_id'                 => $vehicle->id,
                'driver_user_id'             => $data['driver_user_id'] ?? null,
                'contract_id'                => $data['contract_id'] ?? null,
                'accident_date'              => $accidentDate,
                'location'                   => $data['location'] ?? null,
                'description'                => $data['description'] ?? null,
                'severity'                   => $data['severity'] ?? 'minor',
                'responsible_party'          => $data['responsible_party'] ?? null,
                'police_report_number'       => $data['police_report_number'] ?? null,
                'insurance_claim_number'     => $data['insurance_claim_number'] ?? null,
                'estimated_damage_cost'      => $data['estimated_damage_cost'] ?? null,
                'final_cost'                 => $data['final_cost'] ?? null,
                'status'                     => 'declared',
                'created_by'                 => $user?->getKey() ?? auth()->id(),
                // Tiers
                'third_party_name'           => $data['third_party_name'] ?? null,
                'third_party_cin'            => $data['third_party_cin'] ?? null,
                'third_party_insurer'        => $data['third_party_insurer'] ?? null,
                'third_party_policy_number'  => $data['third_party_policy_number'] ?? null,
                'third_party_license_plate'  => $data['third_party_license_plate'] ?? null,
                // Géoloc
                'location_lat'               => $data['location_lat'] ?? null,
                'location_lng'               => $data['location_lng'] ?? null,
                // Snapshot police
                'insurance_policy_id'        => $policy?->id,
                'contractual_deductible_mad' => $policy?->contractual_deductible_mad,
            ]);

            // Blocage véhicule si severity major/total_loss ET auto_block_vehicle=1.
            $companyId = $vehicle->company_id ?? $user?->company_id;
            $autoBlock = (string) CompanyDefaults::get($companyId, 'accidents.auto_block_vehicle', '1') === '1';
            if ($autoBlock && in_array($accident->severity, ['major', 'total_loss'], true)) {
                $vehicle->update(['status' => 'MAINTENANCE']);
            }

            // Spec §6.1 : sinistre lourd sur un véhicule loué → le client a
            // besoin d'un véhicule de remplacement. Une demande de swap exige
            // un véhicule cible choisi par l'agent ; on alerte donc la flotte
            // au lieu d'en créer une à l'aveugle.
            $autoSwap = (string) CompanyDefaults::get($companyId, 'accidents.auto_swap_on_major', '1') === '1';
            if ($autoSwap && in_array($accident->severity, ['major', 'total_loss'], true)) {
                $this->flagReplacementNeeded($accident, $vehicle);
            }

            $this->logHistory($accident, null, 'declared', $user, null);

            AuditLogger::created(
                $accident,
                $user,
                module: 'fleet',
                label: 'Déclaration de sinistre',
            );

            // Insurance claim shadow row (compat existant).
            if (! empty($data['insurance_claim_number'])) {
                $claim = InsuranceClaim::query()->firstOrNew(['claim_number' => $data['insurance_claim_number']]);
                if (! $claim->exists) {
                    $claim->id = (string) Str::uuid();
                }
                $claim->fill([
                    'accident_id'     => $accident->id,
                    'vehicle_id'      => $vehicle->id,
                    'insurer_name'    => (string) ($data['insurer_name'] ?? $policy?->insurer_name ?? 'N/A'),
                    'declared_at'     => now(),
                    'estimated_amount' => $data['estimated_damage_cost'] ?? null,
                    'status'          => 'declared',
                ]);
                $claim->save();
            }

            return $accident;
        });
    }

    /**
     * Prévient la flotte qu'un contrat actif tourne sur un véhicule
     * immobilisé par un sinistre lourd. Best-effort : un échec de
     * notification ne doit pas bloquer la déclaration.
     */
    private function flagReplacementNeeded(VehicleAccident $accident, Vehicle $vehicle): void
    {
        try {
            $contract = $accident->contract_id
                ? Contract::query()->find($accident->contract_id)
                : Contract::query()
                    ->where('vehicle_id', $vehicle->id)
                    ->where('status', 'active')
                    ->latest('start_date')
                    ->first();

            if (! $contract || ! in_array((string) $contract->status, ['active', 'approved'], true)) {
                return;
            }

            $plate = (string) ($vehicle->registration_number ?? '');
            app(NotificationService::class)->notifyRoles(
                ['ADMIN', 'DIRECTEUR', 'GESTIONNAIRE_FLOTTE'],
                'accident.replacement_needed',
                'Véhicule de remplacement à prévoir',
                trim("Sinistre lourd sur le véhicule {$plate}. Le contrat ".($contract->contract_number ?? '')." est en cours : lancez un changement de véhicule."),
                'fleet',
                'high',
                entity: $accident,
            );
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('accident replacement alert failed', [
                'accident_id' => $accident->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function transition(VehicleAccident $accident, string $newStatus, array $data = [], ?User $user = null): VehicleAccident
    {
        $current = (string) $accident->status;

        if (! in_array($newStatus, self::ALLOWED[$current] ?? [], true)) {
            throw new RuntimeException($this->refusalMessage($current, $newStatus));
        }

        $this->assertGuard($accident, $newStatus);

        return DB::transaction(function () use ($accident, $newStatus, $data, $user, $current) {
            $patch = ['status' => $newStatus];
            if (array_key_exists('final_cost', $data)) {
                $patch['final_cost'] = $data['final_cost'];
            }
            if (array_key_exists('insurance_claim_number', $data)) {
                $patch['insurance_claim_number'] = $data['insurance_claim_number'];
            }
            $accident->update($patch);

            // Side effects par transition.
            if ($newStatus === 'under_repair') {
                $accident->vehicle?->update(['status' => 'REPAIR']);
            }
            if ($newStatus === 'closed') {
                $vehicle = $accident->vehicle;
                if ($vehicle && in_array($vehicle->status, ['MAINTENANCE', 'REPAIR'], true)) {
                    $vehicle->update(['status' => 'AVAILABLE']);
                }
            }

            // InsuranceClaim (compat).
            if ($accident->insurance_claim_number) {
                $claimStatus = match ($newStatus) {
                    'quoted', 'under_repair' => 'under_review',
                    'repaired'               => 'approved',
                    'invoiced_insurer'       => 'under_review',
                    'closed'                 => 'closed',
                    default                  => 'declared',
                };
                // Ne pas écraser les montants à null à chaque transition :
                // reimbursed_amount est cumulé par AccidentFinanceService.
                $claimPatch = ['status' => $claimStatus];
                if (array_key_exists('final_cost', $data)) {
                    $claimPatch['approved_amount'] = $data['final_cost'];
                }
                if ($newStatus === 'closed') {
                    $claimPatch['reimbursed_amount'] = (float) $accident->reimbursement_received_mad;
                }
                InsuranceClaim::query()
                    ->where('claim_number', $accident->insurance_claim_number)
                    ->update($claimPatch);
            }

            $this->logHistory($accident, $current, $newStatus, $user, $data['note'] ?? null);

            AuditLogger::statusChanged(
                subject: $accident,
                fromStatus: $current,
                toStatus: $newStatus,
                user: $user,
                module: 'fleet',
                legal: $newStatus === 'closed',
            );

            return $accident->fresh();
        });
    }

    public function attachDocument(
        VehicleAccident $accident,
        UploadedFile $file,
        string $type,
        ?User $user = null,
        ?Carbon $capturedAt = null,
        ?float $latitude = null,
        ?float $longitude = null,
    ): AccidentDocument {
        $path = $file->store("accidents/{$accident->id}", 'local');

        $doc = AccidentDocument::create([
            'accident_id' => $accident->id,
            'type'        => $type,
            'filename'    => $file->getClientOriginalName(),
            'disk'        => 'local',
            'path'        => $path,
            'size_bytes'  => $file->getSize(),
            'mime_type'   => $file->getMimeType(),
            'uploaded_by' => $user?->getKey() ?? auth()->id(),
            'captured_at' => $capturedAt,
            'latitude'    => $latitude,
            'longitude'   => $longitude,
        ]);

        AuditLogger::record(
            action: 'accident_document_uploaded',
            user: $user,
            entityType: $accident->getMorphClass(),
            entityId: (string) $accident->getKey(),
            after: ['type' => $type, 'filename' => $doc->filename, 'document_id' => $doc->id],
            module: 'fleet',
            label: 'Document sinistre téléversé',
        );

        return $doc;
    }

    private function logHistory(VehicleAccident $accident, ?string $from, string $to, ?User $user, ?string $note): void
    {
        AccidentHistory::create([
            'id'           => (string) Str::uuid(),
            'accident_id'  => $accident->id,
            'from_status'  => $from,
            'to_status'    => $to,
            'at'           => now(),
            'actor_id'     => $user?->getKey() ?? auth()->id(),
            'note'         => $note,
        ]);
    }

    /** Vérifie les conditions documentaires de la matrice §1. */
    private function assertGuard(VehicleAccident $accident, string $newStatus): void
    {
        $companyId = $accident->vehicle?->company_id;
        $minPhotos = (int) CompanyDefaults::get($companyId, 'accidents.require_photos_min', 4);

        if ($newStatus === 'documented') {
            $hasReport = $accident->documents()->whereIn('type', ['police_report', 'amicable_report'])->exists();
            $photos = $accident->documents()->where('type', 'photo')->count();
            if (! $hasReport) {
                throw new RuntimeException('Document requis : rapport de police (police_report) ou constat amiable (amicable_report).');
            }
            if ($photos < $minPhotos) {
                throw new RuntimeException("Minimum {$minPhotos} photo(s) requise(s) pour documenter le sinistre.");
            }
        }

        if ($newStatus === 'quoted') {
            $hasQuote = $accident->documents()->where('type', 'repair_quote')->exists();
            if (! $hasQuote) {
                throw new RuntimeException('Document requis : devis réparateur (repair_quote).');
            }
            if ((float) ($accident->estimated_damage_cost ?? 0) <= 0) {
                throw new RuntimeException('Coût estimé des dommages requis (> 0).');
            }
        }

        if ($newStatus === 'repaired') {
            $hasInvoice = $accident->documents()->where('type', 'repair_invoice')->exists();
            if (! $hasInvoice) {
                throw new RuntimeException('Document requis : facture réparateur (repair_invoice).');
            }
            if ((float) ($accident->final_cost ?? 0) <= 0) {
                throw new RuntimeException('Coût final des réparations requis (> 0).');
            }
        }

        if ($newStatus === 'invoiced_insurer') {
            if ($accident->responsible_party === 'client') {
                throw new RuntimeException("Un sinistre à la charge du client ne peut pas être facturé à l'assureur.");
            }
            if (! $accident->insurance_claim_number) {
                throw new RuntimeException("Numéro de dossier assureur requis pour facturer l'assureur.");
            }
        }

        if ($newStatus === 'closed') {
            $thirdPartyLiable = in_array($accident->responsible_party, ['third_party', 'insurance'], true);

            // Spec §1 : un sinistre au tiers / à l'assureur se clôt depuis
            // « Facturé assureur », pas directement depuis « Réparé ».
            if ($accident->status === 'repaired' && $thirdPartyLiable) {
                throw new RuntimeException("Sinistre à la charge du tiers ou de l'assureur : passez d'abord par « Facturé assureur ».");
            }

            // Spec §1 : invoiced_insurer → closed exige une indemnité ou un
            // recouvrement enregistré, sauf refus explicite de l'assureur.
            if ($accident->status === 'invoiced_insurer' && $accident->insurer_decision !== 'rejected') {
                $inflow = (float) $accident->reimbursement_received_mad
                    + (float) \App\Models\Payment::query()
                        ->where('accident_id', $accident->id)
                        ->where('payment_type', 'third_party_recovery')
                        ->whereNotIn('status', ['reversed', 'refunded'])
                        ->sum('amount');
                if ($inflow <= 0) {
                    throw new RuntimeException("Clôture impossible : aucune indemnité assureur ni recouvrement tiers enregistré. Saisissez-le dans l'onglet Finance, ou indiquez un refus de l'assureur.");
                }
            }
        }
    }

    private function refusalMessage(string $current, string $target): string
    {
        $labels = [
            'declared'         => 'Déclaré',
            'documented'       => 'Documenté',
            'quoted'           => 'Devisé',
            'under_repair'     => 'En réparation',
            'repaired'         => 'Réparé',
            'invoiced_insurer' => 'Facturé assureur',
            'closed'           => 'Clôturé',
        ];
        $from = $labels[$current] ?? $current;
        $to = $labels[$target] ?? $target;
        $allowed = array_map(fn ($s) => $labels[$s] ?? $s, self::ALLOWED[$current] ?? []);
        $allowedFr = $allowed === [] ? 'aucune' : implode(', ', $allowed);

        return "Transition refusée : impossible de passer de « {$from} » à « {$to} ». Transitions possibles : {$allowedFr}.";
    }
}
