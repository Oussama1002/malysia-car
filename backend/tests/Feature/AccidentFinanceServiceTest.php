<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\EnsureRole;
use App\Models\Contract;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\User;
use App\Models\VehicleAccident;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Sinistre slice 3 — flux financiers : franchise retenue sur la caution,
 * indemnité assureur, recouvrement tiers, auto-clôture.
 */
class AccidentFinanceServiceTest extends TestCase
{
    use RefreshDatabase;

    private string $companyId;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->companyId = (string) Str::uuid();
        DB::table('companies')->insert([
            'id' => $this->companyId,
            'legal_name' => 'DriveFlow Test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->withoutMiddleware([EnsurePermission::class, EnsureRole::class]);

        $this->user = User::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Comptable Test',
            'email' => 'compta.'.Str::random(6).'@test.com',
            'password' => Hash::make('password'),
            'role' => 'ADMIN',
            'company_id' => $this->companyId,
        ]);
    }

    // ── Fixtures ──────────────────────────────────────────────────────────

    private function makeVehicle(): string
    {
        $brandId = (string) Str::uuid();
        DB::table('vehicle_brands')->insert([
            'id' => $brandId, 'name' => 'Dacia '.Str::random(4),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $modelId = (string) Str::uuid();
        DB::table('vehicle_models')->insert([
            'id' => $modelId, 'brand_id' => $brandId,
            'name' => 'Logan '.Str::random(4), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = (string) Str::uuid();
        DB::table('vehicles')->insert([
            'id' => $id,
            'company_id' => $this->companyId,
            'brand_id' => $brandId,
            'model_id' => $modelId,
            'registration_number' => 'A-'.Str::random(6).'-B',
            'status' => 'REPAIR',
            'ownership_status' => 'owned',
            'year' => 2022,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    /** @return array{0: Reservation, 1: Contract} */
    private function makeRental(): array
    {
        $customerId = (string) Str::uuid();
        DB::table('customers')->insert([
            'id' => $customerId,
            'company_id' => $this->companyId,
            'customer_code' => 'CL-'.Str::random(5),
            'customer_type' => 'PARTICULIER',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $vehicleId = $this->makeVehicle();

        $reservation = Reservation::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $this->companyId,
            'reservation_number' => 'RSV-'.Str::random(6),
            'customer_id' => $customerId,
            'vehicle_id' => $vehicleId,
            'reservation_type' => 'SHORT_RENTAL',
            'status' => 'active',
            'desired_start_at' => now()->toDateTimeString(),
            'desired_end_at' => now()->addDays(3)->toDateTimeString(),
            'estimated_price' => 3000,
        ]);

        $contract = Contract::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $this->companyId,
            'contract_number' => 'CTR-'.Str::random(6),
            'contract_type' => 'LOCATION_COURTE',
            'customer_id' => $customerId,
            'vehicle_id' => $vehicleId,
            'reservation_id' => $reservation->id,
            'status' => 'active',
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(3)->toDateString(),
            'base_amount' => 3000,
            'deposit_amount' => 5000,
        ]);

        return [$reservation, $contract];
    }

    private function makePayment(Contract $contract, string $type, float $amount): Payment
    {
        return Payment::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $this->companyId,
            'payment_number' => 'PAY-T'.Str::random(8),
            'customer_id' => $contract->customer_id,
            'contract_id' => $contract->id,
            'reservation_id' => $contract->reservation_id,
            'payment_method' => 'cash',
            'payment_type' => $type,
            'payment_direction' => 'incoming',
            'amount' => $amount,
            'currency_code' => 'MAD',
            'status' => 'received',
            'payment_date' => now()->toDateString(),
        ]);
    }

    private function makeAccident(array $overrides = []): VehicleAccident
    {
        return VehicleAccident::query()->create(array_merge([
            'vehicle_id' => $this->makeVehicle(),
            'accident_date' => now()->subDays(10)->toDateString(),
            'severity' => 'minor',
            'responsible_party' => 'client',
            'final_cost' => 10000,
            'status' => 'repaired',
        ], $overrides));
    }

    private function api(): self
    {
        return $this->actingAs($this->user, 'sanctum');
    }

    // ── Franchise retenue ─────────────────────────────────────────────────

    public function test_withholdings_cannot_exceed_what_is_left_of_the_caution(): void
    {
        [, $contract] = $this->makeRental();
        $this->makePayment($contract, 'caution', 5000);
        $accident = $this->makeAccident(['contract_id' => $contract->id]);

        $this->api()->postJson("/api/v1/accidents/{$accident->id}/deductible-withholding", ['amount_mad' => 3000])
            ->assertStatus(201)
            ->assertJsonPath('data.summary.cautionAvailable', 2000);

        // Avant le correctif : 3000 ≤ 5000 passait une deuxième fois.
        $res = $this->api()->postJson("/api/v1/accidents/{$accident->id}/deductible-withholding", ['amount_mad' => 3000]);
        $res->assertStatus(422);
        $this->assertStringContainsString('encore disponible', (string) $res->json('message'));

        $this->api()->postJson("/api/v1/accidents/{$accident->id}/deductible-withholding", ['amount_mad' => 2000])
            ->assertStatus(201)
            ->assertJsonPath('data.summary.cautionAvailable', 0);

        $this->assertSame(5000.0, (float) $accident->fresh()->deductible_withheld_mad);
    }

    public function test_the_caution_pool_is_shared_by_every_accident_of_the_contract(): void
    {
        [, $contract] = $this->makeRental();
        $this->makePayment($contract, 'caution', 5000);
        $first = $this->makeAccident(['contract_id' => $contract->id]);
        $second = $this->makeAccident(['contract_id' => $contract->id]);

        $this->api()->postJson("/api/v1/accidents/{$first->id}/deductible-withholding", ['amount_mad' => 4000])
            ->assertStatus(201);
        $this->api()->postJson("/api/v1/accidents/{$second->id}/deductible-withholding", ['amount_mad' => 1500])
            ->assertStatus(422);
    }

    public function test_a_source_caution_from_another_contract_is_refused(): void
    {
        [, $contract] = $this->makeRental();
        [, $other] = $this->makeRental();
        $this->makePayment($contract, 'caution', 5000);
        $foreign = $this->makePayment($other, 'caution', 5000);
        $accident = $this->makeAccident(['contract_id' => $contract->id]);

        $this->api()->postJson("/api/v1/accidents/{$accident->id}/deductible-withholding", [
            'amount_mad' => 1000,
            'payment_id' => $foreign->id,
        ])->assertStatus(422);
    }

    public function test_a_withheld_deductible_is_not_counted_as_rent_paid(): void
    {
        [$reservation, $contract] = $this->makeRental();
        $this->makePayment($contract, 'caution', 5000);
        $this->makePayment($contract, 'paiement_location', 3000);
        $accident = $this->makeAccident(['contract_id' => $contract->id]);

        $this->api()->postJson("/api/v1/accidents/{$accident->id}/deductible-withholding", ['amount_mad' => 2000])
            ->assertStatus(201);

        $res = $this->api()->getJson("/api/v1/reservations/{$reservation->id}");
        $res->assertOk();
        $this->assertSame(3000.0, (float) $res->json('data.totals.paid'));
        $this->assertSame(5000.0, (float) $res->json('data.totals.deposit_paid'));
        $this->assertSame(2000.0, (float) $res->json('data.totals.deposit_withheld'));
    }

    // ── Indemnité assureur ────────────────────────────────────────────────

    public function test_a_reimbursement_covering_the_cost_closes_the_accident_and_keeps_the_claim_amount(): void
    {
        $accident = $this->makeAccident([
            'responsible_party' => 'third_party',
            'insurance_claim_number' => 'CLM-'.Str::random(6),
            'status' => 'invoiced_insurer',
        ]);
        DB::table('insurance_claims')->insert([
            'id' => (string) Str::uuid(),
            'accident_id' => $accident->id,
            'vehicle_id' => $accident->vehicle_id,
            'insurer_name' => 'Wafa',
            'claim_number' => $accident->insurance_claim_number,
            'declared_at' => now(),
            'status' => 'under_review',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->api()->postJson("/api/v1/accidents/{$accident->id}/insurer-reimbursement", [
            'amount_mad' => 10000,
            'received_on' => now()->toDateString(),
            'payment_method' => 'bank_transfer',
        ])->assertStatus(201);

        $this->assertSame('closed', $accident->fresh()->status);
        $this->assertDatabaseHas('accident_history', ['accident_id' => $accident->id, 'to_status' => 'closed']);
        // Avant le correctif, la clôture remettait reimbursed_amount à null.
        $this->assertSame(10000.0, (float) DB::table('insurance_claims')->where('accident_id', $accident->id)->value('reimbursed_amount'));
    }

    public function test_a_payment_without_customer_can_be_stored(): void
    {
        $accident = $this->makeAccident([
            'responsible_party' => 'insurance',
            'insurance_claim_number' => 'CLM-'.Str::random(6),
            'status' => 'invoiced_insurer',
        ]);

        $this->api()->postJson("/api/v1/accidents/{$accident->id}/insurer-reimbursement", [
            'amount_mad' => 4000,
            'received_on' => now()->toDateString(),
            'payment_method' => 'check',
        ])->assertStatus(201);

        $this->assertSame('invoiced_insurer', $accident->fresh()->status, 'couverture partielle : pas de clôture');
        $this->assertDatabaseHas('payments', [
            'accident_id' => $accident->id,
            'payment_type' => 'insurer_reimbursement',
            'customer_id' => null,
        ]);
    }

    // ── Recouvrement tiers ────────────────────────────────────────────────

    public function test_a_recovery_needs_an_issued_recovery_invoice(): void
    {
        $accident = $this->makeAccident(['responsible_party' => 'third_party', 'status' => 'invoiced_insurer']);

        $res = $this->api()->postJson("/api/v1/accidents/{$accident->id}/third-party-recovery", [
            'amount_mad' => 1000,
            'received_on' => now()->toDateString(),
            'payment_method' => 'bank_transfer',
        ]);
        $res->assertStatus(422);
        $this->assertStringContainsString('facture de recouvrement', (string) $res->json('message'));
    }

    public function test_a_recovery_settles_the_invoice_counts_ht_and_auto_closes(): void
    {
        $accident = $this->makeAccident([
            'responsible_party' => 'third_party',
            'third_party_name' => 'Karim B.',
            'insurance_claim_number' => 'CLM-'.Str::random(6),
            'status' => 'invoiced_insurer',
        ]);

        $invoice = $this->api()->postJson("/api/v1/accidents/{$accident->id}/third-party-invoice", ['tax_rate' => 20])
            ->assertStatus(201)
            ->json('data.invoice');
        $this->assertSame(12000.0, (float) $invoice['totalAmount']);

        // Plus que le reste dû : refusé.
        $this->api()->postJson("/api/v1/accidents/{$accident->id}/third-party-recovery", [
            'amount_mad' => 12500,
            'received_on' => now()->toDateString(),
            'payment_method' => 'bank_transfer',
        ])->assertStatus(422);

        $res = $this->api()->postJson("/api/v1/accidents/{$accident->id}/third-party-recovery", [
            'amount_mad' => 12000,
            'received_on' => now()->toDateString(),
            'payment_method' => 'bank_transfer',
            'reference' => 'VIR-889',
        ]);
        $res->assertStatus(201);

        $summary = $res->json('data.summary');
        $this->assertSame(12000.0, (float) $summary['thirdPartyRecoveryPaid']);
        $this->assertSame(10000.0, (float) $summary['thirdPartyRecoveryPaidHt'], 'la TVA collectée ne réduit pas le coût');
        $this->assertSame(0.0, (float) $summary['netCost']);

        $this->assertDatabaseHas('invoices', ['id' => $invoice['id'], 'status' => 'paid', 'amount_due' => 0]);
        $this->assertSame('closed', $accident->fresh()->status);
    }

    public function test_the_recovery_invoice_renders_its_own_pdf(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Storage::fake(config('filesystems.default'));

        $accident = $this->makeAccident([
            'responsible_party' => 'third_party',
            'third_party_name' => 'Karim B.',
            'third_party_insurer' => 'AXA Maroc',
            'status' => 'invoiced_insurer',
        ]);
        $invoiceId = $this->api()->postJson("/api/v1/accidents/{$accident->id}/third-party-invoice", [])
            ->assertStatus(201)
            ->json('data.invoice.id');

        $this->api()->postJson("/api/v1/invoices/{$invoiceId}/generate-pdf")
            ->assertStatus(201);

        $html = view('pdf.recovery_invoice', [
            'invoice' => \App\Models\Invoice::with('lines')->find($invoiceId),
            'customer' => null,
            'lines' => \App\Models\Invoice::find($invoiceId)->lines,
            'accident' => $accident->fresh('vehicle'),
            'company' => null,
            'legalFooter' => '',
        ])->render();
        $this->assertStringContainsString('Facture de recouvrement', $html);
        $this->assertStringContainsString('Karim B.', $html);
        $this->assertStringContainsString('AXA Maroc', $html);
        $this->assertStringContainsString('MAD', $html);
    }

    // ── Garde-fous de clôture ─────────────────────────────────────────────

    public function test_closing_from_invoiced_insurer_without_any_inflow_is_refused(): void
    {
        $accident = $this->makeAccident([
            'responsible_party' => 'third_party',
            'insurance_claim_number' => 'CLM-'.Str::random(6),
            'status' => 'invoiced_insurer',
        ]);

        $this->api()->postJson("/api/v1/accidents/{$accident->id}/transition", ['to_status' => 'closed'])
            ->assertStatus(422);

        $accident->update(['insurer_decision' => 'rejected']);
        $this->api()->postJson("/api/v1/accidents/{$accident->id}/transition", ['to_status' => 'closed'])
            ->assertOk();
    }

    public function test_a_third_party_accident_cannot_skip_invoiced_insurer(): void
    {
        $accident = $this->makeAccident(['responsible_party' => 'third_party', 'status' => 'repaired']);

        $this->api()->postJson("/api/v1/accidents/{$accident->id}/transition", ['to_status' => 'closed'])
            ->assertStatus(422);
    }
}
