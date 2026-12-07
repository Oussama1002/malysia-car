<?php

namespace App\Console\Commands;

use App\Models\VehicleAccident;
use App\Services\NotificationService;
use App\Support\CompanyDefaults;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Surveille les jalons administratifs d'un sinistre :
 *  - manque de documents > 1 jour après la déclaration,
 *  - pas de déclaration à l'assureur dans le délai légal (par défaut 5j),
 *  - pas de rapport d'expertise dans le délai configurable (par défaut 15j).
 *
 * Chaque run est idempotent : on s'appuie uniquement sur l'état courant, les
 * notifications sont dédupliquées côté NotificationService::notifyRoles.
 */
class CheckAccidentDeadlinesCommand extends Command
{
    protected $signature = 'driveflow:check-accident-deadlines';

    protected $description = 'Alertes documents / assureur / expertise sur les sinistres en cours';

    public function __construct(private readonly NotificationService $notifications)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $declDeadline = (int) CompanyDefaults::get(null, 'accidents.declaration_deadline_days', 5);
        $expertDeadline = (int) CompanyDefaults::get(null, 'accidents.expert_report_deadline_days', 15);

        $pendingDocs = 0;
        $missingInsurer = 0;
        $expertOverdue = 0;

        // 1) Sinistre déclaré il y a > 1j sans PV/constat.
        VehicleAccident::query()
            ->with('vehicle')
            ->where('status', 'declared')
            ->where('accident_date', '<=', now()->subDay()->toDateString())
            ->chunkById(100, function ($rows) use (&$pendingDocs) {
                foreach ($rows as $accident) {
                    $hasReport = $accident->documents()
                        ->whereIn('type', ['police_report', 'amicable_report'])
                        ->exists();
                    if ($hasReport) {
                        continue;
                    }
                    $this->notifications->notifyRoles(
                        roleCodes: ['GESTIONNAIRE_FLOTTE', 'DIRECTEUR'],
                        category: 'accident.documents_missing',
                        title: 'Sinistre : documents manquants',
                        body: "Aucun constat/PV sur le sinistre du véhicule {$accident->vehicle?->registration_number} déclaré le {$accident->accident_date->format('d/m/Y')}.",
                        module: 'fleet',
                        priority: 'high',
                        entity: $accident,
                        linkUrl: '/sinistres/'.$accident->id,
                    );
                    $pendingDocs++;
                }
            });

        // 2) Jamais déclaré à l'assureur dans le délai légal.
        $cutoff = now()->subDays($declDeadline);
        VehicleAccident::query()
            ->with('vehicle')
            ->whereNull('declared_to_insurer_at')
            ->whereIn('status', ['declared', 'documented', 'quoted'])
            ->where('accident_date', '<=', $cutoff->toDateString())
            ->chunkById(100, function ($rows) use (&$missingInsurer, $declDeadline) {
                foreach ($rows as $accident) {
                    $priority = Carbon::parse($accident->accident_date)->diffInDays(now()) >= ($declDeadline + 2)
                        ? 'critical' : 'high';
                    $this->notifications->notifyRoles(
                        roleCodes: ['GESTIONNAIRE_FLOTTE', 'DIRECTEUR'],
                        category: 'accident.deadline_approaching',
                        title: "Déclaration assureur en retard",
                        body: "Sinistre non déclaré à l'assureur (véhicule {$accident->vehicle?->registration_number}).",
                        module: 'fleet',
                        priority: $priority,
                        entity: $accident,
                        linkUrl: '/sinistres/'.$accident->id,
                    );
                    $missingInsurer++;
                }
            });

        // 3) Expert pas de rapport dans le délai.
        $expertCutoff = now()->subDays($expertDeadline);
        VehicleAccident::query()
            ->with('vehicle')
            ->whereIn('status', ['quoted', 'under_repair'])
            ->whereNotNull('expert_appointed_at')
            ->whereNull('expert_report_received_at')
            ->where('expert_appointed_at', '<=', $expertCutoff)
            ->chunkById(100, function ($rows) use (&$expertOverdue) {
                foreach ($rows as $accident) {
                    $this->notifications->notifyRoles(
                        roleCodes: ['DIRECTEUR', 'GESTIONNAIRE_FLOTTE'],
                        category: 'accident.expert_overdue',
                        title: 'Rapport expert en retard',
                        body: "Expert mandaté sans rapport (véhicule {$accident->vehicle?->registration_number}).",
                        module: 'fleet',
                        priority: 'high',
                        entity: $accident,
                        linkUrl: '/sinistres/'.$accident->id,
                    );
                    $expertOverdue++;
                }
            });

        $this->info("Sinistres — docs manquants: {$pendingDocs} · assureur en retard: {$missingInsurer} · expert en retard: {$expertOverdue}");

        return self::SUCCESS;
    }
}
