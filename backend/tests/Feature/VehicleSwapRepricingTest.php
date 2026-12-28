<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\EnsureRole;
use App\Models\Contract;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Changement de véhicule avec nouveau tarif journalier : le montant TOTAL
 * du contrat (base_amount) est recalculé — jours écoulés à l'ancien tarif,
 * jours restants au nouveau. Le tarif ne doit jamais écraser le total.
 */
class VehicleSwapRepricingTest extends TestCase
{
    use RefreshDatabase;

    private string $companyId;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        // Location du 1er au 11 : 10 jours à 300 MAD = 3 000 MAD.
        // « Aujourd'hui » = le 5 → 4 jours écoulés, 6 restants.
        Carbon::setTestNow('2026-12-05 10:00:00');
        $this->companyId = (string) Str::uuid();
        DB::table('companies')->insert([
            'id' => $this->companyId, 'legal_name' => 'DriveFlow Test',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->withoutMiddleware([EnsurePermission::class, EnsureRole::class]);
        $this->user = User::query()->create([
            'id' => (string) Str::uuid(), 'name' => 'Admin', 'email' => 'admin.'.Str::random(6).'@test.com',
            'password' => Hash::make('password'), 'role' => 'ADMIN', 'company_id' => $this->companyId,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function vehicle(): string
    {
        $id = (string) Str::uuid();
        DB::table('vehicles')->insert([
            'id' => $id, 'company_id' => $this->companyId,
            'registration_number' => 'A-'.Str::random(6).'-B',
            'status' => 'AVAILABLE', 'ownership_status' => 'owned', 'year' => 2022,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** @return array{0: Reservation, 1: Contract, 2: string} */
    private function rental(?float $baseAmount = 3000, ?float $reservationDailyRate = null): array
    {
        $customerId = (string) Str::uuid();
        DB::table('customers')->insert([
            'id' => $customerId, 'company_id' => $this->companyId,
            'customer_code' => 'CL-'.Str::random(5), 'customer_type' => 'PARTICULIER',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $vehicleId = $this->vehicle();
        $reservation = Reservation::query()->create([
            'id' => (string) Str::uuid(), 'company_id' => $this->companyId,
            'reservation_number' => 'RSV-'.Str::random(6),
            'customer_id' => $customerId, 'vehicle_id' => $vehicleId,
            'reservation_type' => 'SHORT_RENTAL', 'status' => 'confirmed',
            'desired_start_at' => '2026-12-01 10:00:00', 'desired_end_at' => '2026-12-11 10:00:00',
            'daily_rate' => $reservationDailyRate,
        ]);
        $contract = Contract::query()->create([
            'id' => (string) Str::uuid(), 'company_id' => $this->companyId,
            'contract_number' => 'CTR-'.Str::random(6), 'contract_type' => 'LOCATION_COURTE',
            'customer_id' => $customerId, 'vehicle_id' => $vehicleId,
            'reservation_id' => $reservation->id, 'status' => 'active',
            'start_date' => '2026-12-01', 'end_date' => '2026-12-11',
            'base_amount' => $baseAmount, 'monthly_payment' => $baseAmount === null ? 6000 : null,
        ]);

        return [$reservation, $contract, $vehicleId];
    }

    private function doSwap(array $payload)
    {
        return $this->actingAs($this->user, 'sanctum')->postJson('/api/v1/vehicle-swaps/instant', $payload);
    }

    public function test_new_daily_rate_reprices_remaining_days_only(): void
    {
        [$reservation, $contract] = $this->rental();

        $this->doSwap([
            'reservation_id' => $reservation->id,
            'new_vehicle_id' => $this->vehicle(),
            'new_daily_rate' => 500,
            'financial_action' => 'charge',
        ])->assertCreated();

        // 4 × 300 + 6 × 500 = 4 200 (et surtout pas 500).
        $this->assertSame(4200.0, (float) $contract->fresh()->base_amount);
        $this->assertDatabaseHas('audit_logs', ['action_type' => 'contract_repriced_after_swap', 'entity_id' => $contract->id, 'legal_significance' => true]);
    }

    public function test_mobile_new_rate_field_is_a_daily_rate_too(): void
    {
        [, $contract] = $this->rental();

        $this->doSwap([
            'contract_id' => $contract->id,
            'new_vehicle_id' => $this->vehicle(),
            'new_rate' => 200,
            'financial_action' => 'refund',
        ])->assertCreated();

        // 4 × 300 + 6 × 200 = 2 400.
        $this->assertSame(2400.0, (float) $contract->fresh()->base_amount);
    }

    public function test_reservation_daily_rate_is_used_for_elapsed_days_when_set(): void
    {
        [$reservation, $contract] = $this->rental(3000, 280);

        $this->doSwap([
            'reservation_id' => $reservation->id,
            'new_vehicle_id' => $this->vehicle(),
            'new_daily_rate' => 400,
            'financial_action' => 'charge',
        ])->assertCreated();

        // 4 × 280 + 6 × 400 = 3 520.
        $this->assertSame(3520.0, (float) $contract->fresh()->base_amount);
    }

    public function test_free_upgrade_and_ignore_keep_the_amount(): void
    {
        foreach (['free_upgrade', 'ignore'] as $action) {
            [$reservation, $contract] = $this->rental();

            $this->doSwap([
                'reservation_id' => $reservation->id,
                'new_vehicle_id' => $this->vehicle(),
                'new_daily_rate' => 900,
                'financial_action' => $action,
            ])->assertCreated();

            $this->assertSame(3000.0, (float) $contract->fresh()->base_amount, $action);
            $this->assertStringContainsString('non appliqué', (string) DB::table('vehicle_swap_requests')
                ->where('contract_id', $contract->id)->value('reason'));
        }
    }

    public function test_no_rate_or_monthly_contract_leaves_amount_untouched(): void
    {
        [$reservation, $contract, $oldVehicle] = $this->rental();
        $newVehicle = $this->vehicle();
        $this->doSwap(['reservation_id' => $reservation->id, 'new_vehicle_id' => $newVehicle])->assertCreated();
        $this->assertSame(3000.0, (float) $contract->fresh()->base_amount);
        $this->assertSame($newVehicle, (string) $contract->fresh()->vehicle_id);

        // LLD au mensuel : pas de montant total → rien n'est écrasé.
        [, $monthly] = $this->rental(null);
        $this->doSwap([
            'contract_id' => $monthly->id,
            'new_vehicle_id' => $this->vehicle(),
            'new_daily_rate' => 350,
            'financial_action' => 'charge',
        ])->assertCreated();
        $this->assertNull($monthly->fresh()->base_amount);
        $this->assertStringContainsString('ajuster manuellement', (string) DB::table('vehicle_swap_requests')
            ->where('contract_id', $monthly->id)->value('reason'));
    }
}
