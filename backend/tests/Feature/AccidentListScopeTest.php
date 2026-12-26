<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\EnsureRole;
use App\Models\User;
use App\Models\VehicleAccident;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Sinistre slice 7 — GET /v1/accidents?mine=1 : l'agent mobile ne voit que
 * ses sinistres (déclarés par lui, où il conduit, ou sur ses contrats).
 */
class AccidentListScopeTest extends TestCase
{
    use RefreshDatabase;

    private string $companyId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([EnsurePermission::class, EnsureRole::class]);
        $this->companyId = (string) Str::uuid();
        DB::table('companies')->insert([
            'id' => $this->companyId, 'legal_name' => 'T', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function user(): User
    {
        return User::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Agent',
            'email' => 'a.'.Str::random(8).'@test.com',
            'password' => Hash::make('password'),
            'role' => 'AGENT_COMMERCIAL',
            'company_id' => $this->companyId,
        ]);
    }

    private function vehicle(): string
    {
        $id = (string) Str::uuid();
        DB::table('vehicles')->insert([
            'id' => $id, 'company_id' => $this->companyId,
            'registration_number' => 'R-'.Str::random(6), 'status' => 'AVAILABLE',
            'ownership_status' => 'owned', 'year' => 2022,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function contract(string $vehicleId, string $createdBy): string
    {
        $customerId = (string) Str::uuid();
        DB::table('customers')->insert([
            'id' => $customerId, 'company_id' => $this->companyId,
            'customer_code' => 'CL-'.Str::random(5), 'customer_type' => 'PARTICULIER',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = (string) Str::uuid();
        DB::table('contracts')->insert([
            'id' => $id, 'company_id' => $this->companyId,
            'contract_number' => 'CTR-'.Str::random(6), 'contract_type' => 'LOCATION_COURTE',
            'customer_id' => $customerId, 'vehicle_id' => $vehicleId, 'status' => 'active',
            'start_date' => now()->toDateString(), 'end_date' => now()->addDays(3)->toDateString(),
            'created_by' => $createdBy,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function accident(array $attrs): VehicleAccident
    {
        return VehicleAccident::query()->create(array_merge([
            'vehicle_id' => $this->vehicle(),
            'accident_date' => now()->toDateString(),
            'severity' => 'minor',
            'status' => 'declared',
        ], $attrs));
    }

    public function test_mine_limits_the_list_to_the_agents_sinistres(): void
    {
        $agent = $this->user();
        $other = $this->user();

        $declared = $this->accident(['created_by' => $agent->id]);
        $driven = $this->accident(['created_by' => $other->id, 'driver_user_id' => $agent->id]);
        $vehicleId = $this->vehicle();
        $onContract = $this->accident([
            'vehicle_id' => $vehicleId,
            'created_by' => $other->id,
            'contract_id' => $this->contract($vehicleId, $agent->id),
        ]);
        $foreign = $this->accident(['created_by' => $other->id]);

        $mine = $this->actingAs($agent, 'sanctum')->getJson('/api/v1/accidents?mine=1')
            ->assertOk()->json('data');
        $ids = collect($mine)->pluck('id')->sort()->values()->all();
        $this->assertSame(
            collect([$declared->id, $driven->id, $onContract->id])->sort()->values()->all(),
            $ids,
        );

        $all = $this->actingAs($agent, 'sanctum')->getJson('/api/v1/accidents')
            ->assertOk()->json('data');
        $this->assertContains($foreign->id, collect($all)->pluck('id')->all());
    }
}
