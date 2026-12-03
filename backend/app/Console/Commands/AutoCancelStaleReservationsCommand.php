<?php

namespace App\Console\Commands;

use App\Models\Reservation;
use App\Services\AuditLogger;
use Illuminate\Console\Command;

/**
 * Cancel reservations that are still in draft/reserved past the admin-defined
 * window (Paramètres → Réservations → `auto_cancel_hours`, défaut 48h). The
 * window is counted from the reservation's created_at, not the requested
 * pickup, to protect late-created but imminent bookings.
 */
class AutoCancelStaleReservationsCommand extends Command
{
    protected $signature = 'driveflow:auto-cancel-stale-reservations {--hours= : Window override, else reservations.auto_cancel_hours}';

    protected $description = 'Auto-cancel reservations still in draft after the admin-defined lead window';

    public function handle(): int
    {
        $override = (int) $this->option('hours');
        $hours = $override > 0
            ? $override
            : (int) \App\Support\CompanyDefaults::get(null, 'reservations.auto_cancel_hours', 48);

        if ($hours <= 0) {
            $this->info('auto_cancel_hours désactivé (0) — rien à faire.');
            return self::SUCCESS;
        }

        $cutoff = now()->subHours($hours);
        $cancelled = 0;

        Reservation::query()
            ->whereIn('status', ['draft'])
            ->where('created_at', '<', $cutoff)
            ->chunkById(200, function ($rows) use (&$cancelled) {
                foreach ($rows as $reservation) {
                    $from = (string) $reservation->status;
                    $reservation->status = 'cancelled';
                    $reservation->save();
                    AuditLogger::statusChanged(
                        subject: $reservation,
                        fromStatus: $from,
                        toStatus: 'cancelled',
                        user: null,
                        request: null,
                        module: 'rentals',
                        label: 'Réservation annulée automatiquement (fenêtre dépassée).',
                    );
                    $cancelled++;
                }
            });

        $this->info("Réservations annulées automatiquement : {$cancelled}.");
        return self::SUCCESS;
    }
}
