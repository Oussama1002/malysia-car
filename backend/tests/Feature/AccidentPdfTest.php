<?php

namespace Tests\Feature;

use App\Models\AccidentDocument;
use App\Models\GeneratedDocument;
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
 * Sinistre slice 6 — PDFs (déclaration + dossier) et accès aux pièces /
 * PDFs d'un sinistre pour les rôles qui voient la fiche.
 */
class AccidentPdfTest extends TestCase
{
    use RefreshDatabase;

    private string $companyId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacSeeder::class);
        Storage::fake('local');
        config(['filesystems.default' => 'local']);

        $this->companyId = (string) Str::uuid();
        DB::table('companies')->insert([
            'id' => $this->companyId,
            'legal_name' => 'DriveFlow Test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeUser(string $role, ?string $companyId = null): User
    {
        $user = User::query()->create([
            'id' => (string) Str::uuid(),
            'name' => $role.' Test',
            'email' => strtolower($role).'.'.Str::random(6).'@test.com',
            'password' => Hash::make('password'),
            'role' => $role,
            'company_id' => $companyId ?? $this->companyId,
        ]);
        $roleRow = Role::query()->where('code', $role)->first();
        if ($roleRow) {
            $user->roles()->syncWithoutDetaching([$roleRow->id]);
        }

        return $user;
    }

    private function grant(string $roleCode, string $perm): void
    {
        $roleId = Role::query()->where('code', $roleCode)->value('id');
        $permId = DB::table('permissions')->where('code', $perm)->value('id');
        if (! DB::table('role_permissions')->where(['role_id' => $roleId, 'permission_id' => $permId])->exists()) {
            DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permId]);
        }
    }

    private function makeAccident(?string $companyId = null): VehicleAccident
    {
        $brandId = (string) Str::uuid();
        DB::table('vehicle_brands')->insert(['id' => $brandId, 'name' => 'Dacia', 'created_at' => now(), 'updated_at' => now()]);
        $modelId = (string) Str::uuid();
        DB::table('vehicle_models')->insert(['id' => $modelId, 'brand_id' => $brandId, 'name' => 'Logan', 'created_at' => now(), 'updated_at' => now()]);
        $vehicleId = (string) Str::uuid();
        DB::table('vehicles')->insert([
            'id' => $vehicleId,
            'company_id' => $companyId ?? $this->companyId,
            'brand_id' => $brandId,
            'model_id' => $modelId,
            'registration_number' => '12345-A-6',
            'status' => 'REPAIR',
            'ownership_status' => 'owned',
            'year' => 2022,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $accident = VehicleAccident::query()->create([
            'vehicle_id' => $vehicleId,
            'accident_date' => now()->subDays(3)->toDateString(),
            'location' => 'Bd Zerktouni, Casablanca',
            'description' => 'Choc arrière au feu rouge.',
            'severity' => 'major',
            'responsible_party' => 'third_party',
            'third_party_name' => 'Karim Tiers',
            'third_party_insurer' => 'Wafa Assurance',
            'final_cost' => 8000,
            'status' => 'documented',
        ]);
        Storage::disk('local')->put('accidents/constat.pdf', '%PDF-1.4 test');
        AccidentDocument::query()->create([
            'accident_id' => $accident->id,
            'type' => 'amicable_report',
            'filename' => 'constat.pdf',
            'disk' => 'local',
            'path' => 'accidents/constat.pdf',
            'size_bytes' => 13,
            'mime_type' => 'application/pdf',
        ]);

        return $accident;
    }

    public function test_declaration_and_summary_pdfs_are_generated_and_archived(): void
    {
        $admin = $this->makeUser('ADMIN');
        $accident = $this->makeAccident();

        foreach (['declaration' => 'accident_declaration', 'summary' => 'accident_summary'] as $layout => $type) {
            $res = $this->actingAs($admin, 'sanctum')
                ->get('/api/v1/accidents/'.$accident->id.'/pdf?layout='.$layout);
            $res->assertOk();
            $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
            $this->assertStringStartsWith('%PDF', $res->streamedContent());

            $doc = GeneratedDocument::query()->findOrFail($res->headers->get('X-Document-Id'));
            $this->assertSame($type, $doc->document_type);
            $this->assertSame(VehicleAccident::class, $doc->entity_type);
            $this->assertSame((string) $accident->id, (string) $doc->entity_id);
            $this->assertSame('legal', $doc->classification);
            $this->assertSame($this->companyId, $doc->company_id);
        }
    }

    public function test_unknown_layout_is_rejected(): void
    {
        $admin = $this->makeUser('ADMIN');
        $accident = $this->makeAccident();

        $this->actingAs($admin, 'sanctum')
            ->get('/api/v1/accidents/'.$accident->id.'/pdf?layout=bogus')
            ->assertStatus(422);
    }

    public function test_role_with_accidents_view_can_download_accident_documents_and_pdfs(): void
    {
        $this->grant('COMPTABLE', 'accidents.view');
        $this->grant('COMPTABLE', 'documents.view');
        $comptable = $this->makeUser('COMPTABLE');
        $accident = $this->makeAccident();

        $res = $this->actingAs($comptable, 'sanctum')
            ->get('/api/v1/accidents/'.$accident->id.'/pdf?layout=summary');
        $res->assertOk();
        $docId = $res->headers->get('X-Document-Id');

        $this->actingAs($comptable, 'sanctum')
            ->get('/api/v1/generated-documents/'.$docId.'/download')
            ->assertOk();

        $upload = $accident->documents()->firstOrFail();
        $this->actingAs($comptable, 'sanctum')
            ->get('/api/v1/documents/acd-'.$upload->id.'/download')
            ->assertOk();
    }

    public function test_other_company_cannot_download_accident_pdf(): void
    {
        $otherCompany = (string) Str::uuid();
        DB::table('companies')->insert([
            'id' => $otherCompany, 'legal_name' => 'Autre', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $admin = $this->makeUser('ADMIN');
        $accident = $this->makeAccident();
        $docId = $this->actingAs($admin, 'sanctum')
            ->get('/api/v1/accidents/'.$accident->id.'/pdf')
            ->headers->get('X-Document-Id');

        $this->grant('COMPTABLE', 'accidents.view');
        $this->grant('COMPTABLE', 'documents.view');
        $outsider = $this->makeUser('COMPTABLE', $otherCompany);

        // 404 si le filtre société masque déjà le véhicule, 403 sinon : refus dans les deux cas.
        $status = $this->actingAs($outsider, 'sanctum')
            ->get('/api/v1/generated-documents/'.$docId.'/download')
            ->status();
        $this->assertContains($status, [403, 404]);
    }
}
