<?php

namespace App\Services;

use App\Models\ReservationDriver;
use App\Models\User;
use App\Models\VehicleAccident;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Rapports Sinistres (spec §4.4) :
 *  - monthly    : sinistres survenus dans le mois + totaux financiers ;
 *  - byVehicle  : sinistralité par véhicule (et modèle) sur une période ;
 *  - byDriver   : sinistralité par conducteur — données personnelles,
 *                 réservé à `reports.sensitive`.
 *
 * Le périmètre société / agence passe par le véhicule (Vehicle::forTenant),
 * appliqué explicitement : le scope global est inactif en console.
 */
class SinistreReportService
{
    public function __construct(private readonly AccidentFinanceService $finance) {}

    /**
     * @return array{period: array{from: string, to: string, label: string}, rows: list<array<string, mixed>>, totals: array<string, float|int>, by_status: array<string, int>, by_severity: array<string, int>}
     */
    public function monthly(?User $user, string $month): array
    {
        $from = Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfDay();
        $to = $from->copy()->endOfMonth();

        $accidents = $this->query($user, $from, $to)->get();
        $rows = $accidents->map(fn (VehicleAccident $a) => $this->row($a))->values()->all();

        return [
            'period' => [
                'from'  => $from->toDateString(),
                'to'    => $to->toDateString(),
                'label' => ucfirst($from->locale('fr')->translatedFormat('F Y')),
            ],
            'rows'        => $rows,
            'totals'      => $this->totals($rows),
            'by_status'   => $accidents->countBy('status')->all(),
            'by_severity' => $accidents->countBy('severity')->all(),
        ];
    }

    /** @return array{rows: list<array<string, mixed>>, totals: array<string, float|int>} */
    public function byVehicle(?User $user, Carbon $from, Carbon $to): array
    {
        $rows = $this->query($user, $from, $to)->get()
            ->groupBy('vehicle_id')
            ->map(function (Collection $group) {
                /** @var VehicleAccident $first */
                $first = $group->first();
                $v = $first->vehicle;
                $lines = $group->map(fn (VehicleAccident $a) => $this->row($a));

                return [
                    'vehicle_id'   => $first->vehicle_id,
                    'registration' => $v?->registration_number,
                    'model'        => trim(($v?->brand?->name ?? '').' '.($v?->model?->name ?? '')) ?: null,
                    'count'        => $group->count(),
                    'major_count'  => $group->whereIn('severity', ['major', 'total_loss'])->count(),
                    'last_date'    => $group->max(fn ($a) => $a->accident_date?->toDateString()),
                ] + $this->sums($lines);
            })
            ->sortByDesc('count')
            ->values()
            ->all();

        return ['rows' => $rows, 'totals' => $this->totals($rows)];
    }

    /** @return array{rows: list<array<string, mixed>>, totals: array<string, float|int>} */
    public function byDriver(?User $user, Carbon $from, Carbon $to): array
    {
        $rows = $this->query($user, $from, $to)->get()
            ->map(fn (VehicleAccident $a) => ['driver' => $this->driverIdentity($a), 'line' => $this->row($a)])
            ->groupBy(fn ($x) => $x['driver']['key'])
            ->map(function (Collection $group) {
                $driver = $group->first()['driver'];
                $lines = $group->pluck('line');

                return [
                    'driver_name'      => $driver['name'],
                    'driver_id_number' => $driver['id_number'],
                    'source'           => $driver['source'],
                    'count'            => $group->count(),
                    'client_responsible_count' => $lines->where('responsible_party', 'client')->count(),
                    'last_date'        => $lines->max('accident_date'),
                ] + $this->sums($lines);
            })
            ->sortByDesc('count')
            ->values()
            ->all();

        return ['rows' => $rows, 'totals' => $this->totals($rows)];
    }

    private function query(?User $user, Carbon $from, Carbon $to)
    {
        return VehicleAccident::query()
            ->whereHas('vehicle', fn ($q) => $user ? $q->forTenant($user) : $q)
            ->with([
                'vehicle.brand',
                'vehicle.model',
                'driver',
                'contract.customer.individualProfile',
                'contract.customer.companyProfile',
            ])
            ->whereDate('accident_date', '>=', $from->toDateString())
            ->whereDate('accident_date', '<=', $to->toDateString())
            ->orderBy('accident_date');
    }

    /** @return array<string, mixed> */
    private function row(VehicleAccident $a): array
    {
        $f = $this->finance->summary($a);
        $v = $a->vehicle;

        return [
            'id'                 => $a->id,
            'reference'          => 'SIN-'.str_pad((string) $a->id, 6, '0', STR_PAD_LEFT),
            'accident_date'      => $a->accident_date?->toDateString(),
            'registration'       => $v?->registration_number,
            'model'              => trim(($v?->brand?->name ?? '').' '.($v?->model?->name ?? '')) ?: null,
            'contract_number'    => $a->contract?->contract_number,
            'customer'           => $a->contract?->customer?->displayName(),
            'location'           => $a->location,
            'severity'           => $a->severity,
            'responsible_party'  => $a->responsible_party,
            'status'             => $a->status,
            'insurance_claim_number' => $a->insurance_claim_number,
            'estimated'          => $f['estimated'],
            'final'              => $f['final'],
            'deductible'         => $f['deductibleWithheld'],
            'reimbursement'      => $f['reimbursementReceived'],
            'recovery_ht'        => $f['thirdPartyRecoveryPaidHt'],
            'net_cost'           => $f['netCost'],
        ];
    }

    /** @param Collection<int, array<string, mixed>> $lines */
    private function sums(Collection $lines): array
    {
        $out = [];
        foreach (['estimated', 'final', 'deductible', 'reimbursement', 'recovery_ht', 'net_cost'] as $k) {
            $out[$k] = round((float) $lines->sum($k), 2);
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $rows */
    private function totals(array $rows): array
    {
        $c = collect($rows);
        $count = $c->has(0) && array_key_exists('count', $rows[0]) ? (int) $c->sum('count') : $c->count();

        return ['count' => $count] + $this->sums($c);
    }

    /**
     * Même ordre que le PDF de déclaration : conducteur principal de la
     * réservation → client particulier → utilisateur interne.
     *
     * @return array{key: string, name: string, id_number: ?string, source: string}
     */
    private function driverIdentity(VehicleAccident $a): array
    {
        $reservationId = $a->contract?->reservation_id;
        if ($reservationId) {
            $rd = ReservationDriver::query()
                ->where('reservation_id', $reservationId)
                ->orderByRaw("CASE WHEN driver_type = 'primary' THEN 0 ELSE 1 END")
                ->first();
            if ($rd) {
                $name = trim(($rd->first_name ?? '').' '.($rd->last_name ?? '')) ?: '—';
                $id = $rd->cin_passport ?: null;

                return ['key' => 'rd:'.mb_strtolower($id ?: $name), 'name' => $name, 'id_number' => $id, 'source' => 'Conducteur'];
            }
        }
        $customer = $a->contract?->customer;
        if ($customer) {
            $p = $customer->individualProfile;
            $id = $customer->customer_type === 'ENTREPRISE'
                ? $customer->companyProfile?->ice
                : ($p?->national_id_number ?: $p?->passport_number);

            return ['key' => 'cu:'.$customer->id, 'name' => $customer->displayName(), 'id_number' => $id ?: null, 'source' => 'Client'];
        }
        if ($a->driver) {
            return ['key' => 'us:'.$a->driver->id, 'name' => $a->driver->name ?? $a->driver->email, 'id_number' => null, 'source' => 'Agent interne'];
        }

        return ['key' => 'none', 'name' => 'Non renseigné', 'id_number' => null, 'source' => '—'];
    }
}
