<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Models\VehicleAccident;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Sinistre slice 8 — rapports §4.4 (mensuel JSON/CSV/PDF, par véhicule,
 * par conducteur derrière reports.sensitive) et périmètre société.
 */
class SinistreReportTest extends TestCase
{
    use RefreshDatabase;

    private string $companyId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacSeeder::class);
        Storage::fake('local');
        config(['filesystems.default' => 'local']);
        $this->companyId = $this->company();
    }

    private function company(): string
    {
        $id = (string) Str::uuid();
        DB::table('companies')->insert(['id' => $id, 'legal_name' => 'Co', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function user(string $role, ?string $companyId = null): User
    {
        $u = User::query()->create([
            'id' => (string) Str::uuid(),
            'name' => $role,
            'email' => strtolower($role).'.'.Str::random(6).'@test.com',
            'password' => Hash::make('password'),
            'role' => $role,
            'company_id' => $companyId ?? $this->companyId,
        ]);
        $roleId = Role::query()->where('code', $role)->value('id');
        if ($roleId) {
            $u->roles()->syncWithoutDetaching([$roleId]);
        }

        return $u;
    }

    private function vehicle(string $plate, ?string $companyId = null): string
    {
        $id = (string) Str::uuid();
        DB::table('vehicles')->insert([
            'id' => $id, 'company_id' => $companyId ?? $this->companyId,
            'registration_number' => $plate, 'status' => 'AVAILABLE',
            'ownership_status' => 'owned', 'year' => 2022,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function accident(string $vehicleId, string $date, float $final, string $severity = 'minor'): VehicleAccident
    {
        return VehicleAccident::query()->create([
            'vehicle_id' => $vehicleId,
            'accident_date' => $date,
            'severity' => $severity,
            'responsible_party' => 'client',
            'final_cost' => $final,
            'reimbursement_received_mad' => 1000,
            'status' => 'repaired',
        ]);
    }

    public function test_monthly_report_covers_the_month_only_and_sums_costs(): void
    {
        $v1 = $this->vehicle('11111-A-1');
        $v2 = $this->vehicle('22222-B-2');
        $this->accident($v1, '2026-11-03', 5000, 'major');
        $this->accident($v2, '2026-11-28', 3000);
        $this->accident($v1, '2026-10-30', 9000); // hors mois
        $other = $this->vehicle('99999-Z-9', $this->company());
        $this->accident($other, '2026-11-10', 7000); // autre société

        $comptable = $this->user('COMPTABLE');
        $res = $this->actingAs($comptable, 'sanctum')
            ->getJson('/api/v1/reports/sinistres/monthly?month=2026-11')
            ->assertOk();

        $this->assertSame(2, $res->json('data.totals.count'));
        $this->assertEquals(8000, $res->json('data.totals.final'));
        $this->assertEquals(6000, $res->json('data.totals.net_cost'));
        $this->assertSame(1, $res->json('data.by_severity.major'));
    }

    public function test_monthly_report_exports_csv_and_pdf(): void
    {
        $this->accident($this->vehicle('11111-A-1'), '2026-11-03', 5000);
        $admin = $this->user('ADMIN');

        $csv = $this->actingAs($admin, 'sanctum')
            ->get('/api/v1/reports/sinistres/monthly?month=2026-11&format=csv');
        $csv->assertOk();
        $body = $csv->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
        $this->assertStringContainsString('Immatriculation', $body);
        $this->assertStringContainsString('11111-A-1', $body);
        $this->assertStringContainsString('5000,00', $body);

        $pdf = $this->actingAs($admin, 'sanctum')
            ->get('/api/v1/reports/sinistres/monthly?month=2026-11&format=pdf');
        $pdf->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->streamedContent());
    }

    public function test_by_vehicle_groups_accidents(): void
    {
        $v1 = $this->vehicle('11111-A-1');
        $this->accident($v1, now()->subDays(5)->toDateString(), 2000);
        $this->accident($v1, now()->subDays(3)->toDateString(), 1000, 'total_loss');
        $this->accident($this->vehicle('22222-B-2'), now()->subDays(2)->toDateString(), 500);

        $rows = $this->actingAs($this->user('ADMIN'), 'sanctum')
            ->getJson('/api/v1/reports/sinistres/by-vehicle')
            ->assertOk()
            ->json('data.rows');

        $this->assertSame('11111-A-1', $rows[0]['registration']);
        $this->assertSame(2, $rows[0]['count']);
        $this->assertSame(1, $rows[0]['major_count']);
        $this->assertEquals(3000, $rows[0]['final']);
    }

    public function test_by_driver_requires_reports_sensitive(): void
    {
        $this->accident($this->vehicle('11111-A-1'), now()->subDays(5)->toDateString(), 2000);

        $this->actingAs($this->user('COMPTABLE'), 'sanctum')
            ->getJson('/api/v1/reports/sinistres/by-driver')
            ->assertStatus(403);

        $this->actingAs($this->user('DIRECTEUR'), 'sanctum')
            ->getJson('/api/v1/reports/sinistres/by-driver')
            ->assertOk()
            ->assertJsonPath('data.rows.0.driver_name', 'Non renseigné');
    }
}
