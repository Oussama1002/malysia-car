<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\EnsureRole;
use App\Models\User;
use App\Support\TenantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Isolation société / agence.
 *
 *  1. Garde-fou : tout modèle dont la table porte `company_id` doit utiliser
 *     TenantScope, sauf exemption justifiée ci-dessous.
 *  2. Pour chaque modèle filtré : un utilisateur de la société A ne voit pas
 *     les lignes de la société B (et garde les lignes sans société quand le
 *     modèle le prévoit).
 *  3. Les fuites corrigées, vérifiées sur les vrais endpoints.
 */
class TenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    /** Modèles volontairement sans TenantScope, et pourquoi. */
    private const EXEMPT = [
        'User' => "le filtre lit l'utilisateur connecté : filtrer User bouclerait pendant l'authentification — UserController filtre lui-même",
        'Role' => 'rôles système partagés (company_id vide) + rôles société, gérés par RoleController',
        'CompanySetting' => 'toujours lu avec un company_id explicite',
        'AuditLog' => 'écrit hors contexte utilisateur ; AuditLogController filtre la lecture',
        'Notification' => 'filtré par destinataire (user_id)',
        'ChatMessage' => 'filtré par appartenance à la conversation',
    ];

    /** Valeurs imposées par une contrainte CHECK, par table. */
    private const FIXTURE_VALUES = [
        'wallet_transactions' => ['direction' => 'credit'],
    ];

    private string $companyA;

    private string $companyB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([EnsurePermission::class, EnsureRole::class]);
        $this->companyA = $this->company('A');
        $this->companyB = $this->company('B');
    }

    private function company(string $name): string
    {
        $id = (string) Str::uuid();
        DB::table('companies')->insert(['id' => $id, 'legal_name' => 'Co '.$name, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function branch(string $companyId): string
    {
        $id = (string) Str::uuid();
        DB::table('branches')->insert([
            'id' => $id, 'company_id' => $companyId, 'code' => 'B'.Str::random(5), 'name' => 'Agence',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function user(string $role, string $companyId, ?string $branchId = null): User
    {
        return User::query()->create([
            'id' => (string) Str::uuid(),
            'name' => $role,
            'email' => strtolower($role).'.'.Str::random(8).'@test.com',
            'password' => Hash::make('password'),
            'role' => $role,
            'company_id' => $companyId,
            'branch_id' => $branchId,
        ]);
    }

    /** @return list<class-string<Model>> */
    private function modelsWithCompanyColumn(): array
    {
        $out = [];
        foreach (File::files(app_path('Models')) as $file) {
            $class = 'App\\Models\\'.$file->getFilenameWithoutExtension();
            if (! class_exists($class) || ! is_subclass_of($class, Model::class) || (new \ReflectionClass($class))->isAbstract()) {
                continue;
            }
            $table = (new $class)->getTable();
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'company_id')) {
                $out[] = $class;
            }
        }

        return $out;
    }

    /**
     * Insère une ligne minimale : chaque colonne NOT NULL sans défaut reçoit
     * une valeur factice de son type (clés étrangères désactivées).
     */
    private function insertRow(string $table, array $overrides): string
    {
        $row = [];
        foreach (DB::select("PRAGMA table_info('{$table}')") as $col) {
            if (array_key_exists($col->name, $overrides)) {
                continue;
            }
            if ($col->notnull && $col->dflt_value === null && ! $col->pk) {
                $type = strtolower((string) $col->type);
                $row[$col->name] = match (true) {
                    str_contains($type, 'int') || str_contains($type, 'numeric') || str_contains($type, 'decimal') || str_contains($type, 'real') || str_contains($type, 'float') || str_contains($type, 'double') => 0,
                    str_contains($type, 'date') || str_contains($type, 'time') => now()->toDateTimeString(),
                    $col->name === 'id' || str_ends_with($col->name, '_id') => (string) Str::uuid(),
                    default => 'x'.Str::random(10),
                };
            }
            if ($col->pk) {
                $row[$col->name] = str_contains(strtolower((string) $col->type), 'int') ? null : (string) Str::uuid();
            }
        }
        $row = array_merge($row, self::FIXTURE_VALUES[$table] ?? [], $overrides);
        if (array_key_exists('id', $row) && $row['id'] === null) {
            unset($row['id']);

            return (string) DB::table($table)->insertGetId($row);
        }
        DB::table($table)->insert($row);

        return (string) $row['id'];
    }

    // ── 1. Garde-fou ──────────────────────────────────────────────────────

    public function test_every_model_with_company_id_is_tenant_scoped_or_explicitly_exempt(): void
    {
        $missing = [];
        foreach ($this->modelsWithCompanyColumn() as $class) {
            $short = class_basename($class);
            if (isset(self::EXEMPT[$short])) {
                continue;
            }
            if (! in_array(TenantScope::class, class_uses_recursive($class), true)) {
                $missing[] = $short;
            }
        }

        $this->assertSame([], $missing, 'Modèles avec company_id sans TenantScope : '.implode(', ', $missing)
            .'. Ajoutez le trait (avec tenantScopeOptions() si besoin) ou une exemption justifiée.');
    }

    // ── 2. Chaque modèle filtré isole les sociétés ────────────────────────

    public function test_each_scoped_model_hides_other_company_rows(): void
    {
        DB::statement('PRAGMA defer_foreign_keys = ON');
        $userA = $this->user('COMPTABLE', $this->companyA);
        $failures = [];
        $checked = 0;

        foreach ($this->modelsWithCompanyColumn() as $class) {
            if (! in_array(TenantScope::class, class_uses_recursive($class), true)) {
                continue;
            }
            $model = new $class;
            $table = $model->getTable();
            $opts = $model->tenantScopeOptions();
            $extra = Schema::hasColumn($table, 'branch_id') ? ['branch_id' => null] : [];

            try {
                $own = $this->insertRow($table, ['company_id' => $this->companyA] + $extra);
                $foreign = $this->insertRow($table, ['company_id' => $this->companyB] + $extra);
                $nullable = collect(DB::select("PRAGMA table_info('{$table}')"))->firstWhere('name', 'company_id')?->notnull == 0;
                $orphan = $nullable ? $this->insertRow($table, ['company_id' => null] + $extra) : null;
            } catch (\Throwable $e) {
                $failures[] = class_basename($class).' (insertion impossible : '.Str::limit($e->getMessage(), 120).')';

                continue;
            }

            $this->actingAs($userA, 'sanctum');
            // Modèles à SoftDeletes : la ligne factice n'a pas deleted_at → visible.
            $visible = $class::query()->pluck($model->getKeyName())->map(fn ($v) => (string) $v)->all();
            $checked++;

            if (! in_array($own, $visible, true)) {
                $failures[] = class_basename($class).' masque une ligne de sa propre société';
            }
            if (in_array($foreign, $visible, true)) {
                $failures[] = class_basename($class).' laisse voir une ligne d\'une autre société';
            }
            if ($orphan !== null && $opts['include_null'] && ! in_array($orphan, $visible, true)) {
                $failures[] = class_basename($class).' masque une ligne sans société alors que include_null est actif';
            }
        }

        $this->assertGreaterThan(30, $checked, 'Trop peu de modèles vérifiés.');
        $this->assertSame([], $failures, implode("\n", $failures));
    }

    private function customer(string $companyId, ?string $branchId = null): string
    {
        $id = (string) Str::uuid();
        DB::table('customers')->insert([
            'id' => $id, 'company_id' => $companyId, 'branch_id' => $branchId,
            'customer_code' => 'CL-'.Str::random(6), 'customer_type' => 'PARTICULIER',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    public function test_company_level_data_stays_visible_across_branches(): void
    {
        DB::statement('PRAGMA defer_foreign_keys = ON');
        $branch1 = $this->branch($this->companyA);
        $branch2 = $this->branch($this->companyA);
        $entry = $this->insertRow('accounting_entries', ['company_id' => $this->companyA, 'branch_id' => $branch2]);
        $line = $this->insertRow('accounting_entry_lines', ['entry_id' => $entry, 'branch_id' => $branch2]);
        $case = $this->insertRow('legal_cases', ['customer_id' => $this->customer($this->companyA, $branch2)]);

        $this->actingAs($this->user('COMPTABLE', $this->companyA, $branch1), 'sanctum');

        // Comptabilité : niveau société → visible depuis une autre agence.
        $this->assertTrue(\App\Models\AccountingEntry::query()->whereKey($entry)->exists());
        $this->assertTrue(\App\Models\AccountingEntryLine::query()->whereKey($line)->exists());
        // Dossier contentieux : suit le client, donc son agence → masqué ailleurs.
        $this->assertFalse(\App\Models\LegalCase::query()->whereKey($case)->exists());
    }

    public function test_models_without_company_column_follow_their_parent(): void
    {
        DB::statement('PRAGMA defer_foreign_keys = ON');
        $entryB = $this->insertRow('accounting_entries', ['company_id' => $this->companyB, 'branch_id' => null]);
        $lineB = $this->insertRow('accounting_entry_lines', ['entry_id' => $entryB, 'branch_id' => null]);
        $vehB = $this->insertRow('vehicles', ['company_id' => $this->companyB, 'branch_id' => null]);
        $vehA = $this->insertRow('vehicles', ['company_id' => $this->companyA, 'branch_id' => null]);
        $transferB = $this->insertRow('vehicle_ownership_transfers', ['vehicle_id' => $vehB]);
        $transferA = $this->insertRow('vehicle_ownership_transfers', ['vehicle_id' => $vehA]);
        // Véhicule A vendu puis supprimé (soft delete) : son transfert reste visible.
        DB::table('vehicles')->where('id', $vehA)->update(['deleted_at' => now()]);

        $this->actingAs($this->user('COMPTABLE', $this->companyA), 'sanctum');

        $this->assertFalse(\App\Models\AccountingEntryLine::query()->whereKey($lineB)->exists());
        $this->assertFalse(\App\Models\VehicleOwnershipTransfer::query()->whereKey($transferB)->exists());
        $this->assertTrue(\App\Models\VehicleOwnershipTransfer::query()->whereKey($transferA)->exists());
    }

    // ── 3. Endpoints corrigés ─────────────────────────────────────────────

    public function test_legal_cases_list_and_detail_are_company_isolated(): void
    {
        DB::statement('PRAGMA defer_foreign_keys = ON');
        $mine = $this->insertRow('legal_cases', ['customer_id' => $this->customer($this->companyA)]);
        $theirs = $this->insertRow('legal_cases', ['customer_id' => $this->customer($this->companyB)]);
        $userA = $this->user('CONTENTIEUX', $this->companyA);

        $ids = collect($this->actingAs($userA, 'sanctum')->getJson('/api/v1/legal-cases')->assertOk()->json('data'))
            ->pluck('id')->all();
        $this->assertContains($mine, $ids);
        $this->assertNotContains($theirs, $ids);

        $this->actingAs($userA, 'sanctum')->getJson('/api/v1/legal-cases/'.$theirs)->assertNotFound();
    }

    public function test_gps_device_cannot_be_created_in_another_company(): void
    {
        $userA = $this->user('GESTIONNAIRE_FLOTTE', $this->companyA);

        $this->actingAs($userA, 'sanctum')->postJson('/api/v1/gps/devices', [
            'device_imei' => '356938035643809',
            'company_id' => $this->companyB,
        ])->assertCreated();

        $this->assertSame($this->companyA, DB::table('gps_devices')->where('device_imei', '356938035643809')->value('company_id'));
    }

    public function test_users_of_another_company_are_hidden(): void
    {
        $adminA = $this->user('ADMIN', $this->companyA);
        $userB = $this->user('AGENT_COMMERCIAL', $this->companyB);

        $emails = collect($this->actingAs($adminA, 'sanctum')->getJson('/api/v1/users?per_page=100')->assertOk()->json('data'))
            ->pluck('email')->all();
        $this->assertContains($adminA->email, $emails);
        $this->assertNotContains($userB->email, $emails);

        $this->actingAs($adminA, 'sanctum')->getJson('/api/v1/users/'.$userB->id)->assertNotFound();
    }
}
