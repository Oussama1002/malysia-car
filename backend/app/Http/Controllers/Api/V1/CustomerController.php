<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Customers\StoreCustomerRequest;
use App\Http\Requests\Api\V1\Customers\UpdateCustomerRequest;
use App\Http\Resources\CustomerResource;
use App\Http\Responses\ApiResponse;
use App\Models\Customer;
use App\Models\CustomerKycCase;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CustomerController extends Controller
{
    /**
     * Un document déjà scanné appartient peut-être à un client existant : on le
     * dit avant que l'agent ne recrée la même fiche en double.
     */
    public function lookup(Request $request): JsonResponse
    {
        $nationalId = $this->normalizeId($request->query('national_id_number'));
        $license = $this->normalizeId($request->query('driving_license_number'));

        if ($nationalId === null && $license === null) {
            return ApiResponse::success(null);
        }

        $customer = Customer::query()
            ->with(['individualProfile'])
            ->whereHas('individualProfile', function ($p) use ($nationalId, $license) {
                $p->where(function ($w) use ($nationalId, $license) {
                    if ($nationalId !== null) {
                        $w->orWhereRaw($this->normalizedColumn('national_id_number').' = ?', [$nationalId]);
                    }
                    if ($license !== null) {
                        $w->orWhereRaw($this->normalizedColumn('driving_license_number').' = ?', [$license]);
                    }
                });
            })
            ->first();

        if (! $customer) {
            return ApiResponse::success(null);
        }

        $profile = $customer->individualProfile;

        return ApiResponse::success([
            'id' => $customer->id,
            'customer_code' => $customer->customer_code,
            'name' => trim(($profile?->first_name ?? '').' '.($profile?->last_name ?? '')) ?: $customer->customer_code,
            'matched_on' => $nationalId !== null
                && $this->normalizeId($profile?->national_id_number) === $nationalId
                    ? 'cin'
                    : 'permis',
        ]);
    }

    /** Un numéro se lit pareil avec ou sans espaces, tirets, points ou barres. */
    private function normalizeId(mixed $value): ?string
    {
        $value = strtoupper(str_replace([' ', '-', '.', '/'], '', trim((string) $value)));

        return $value !== '' ? $value : null;
    }

    /** La même normalisation, côté base, pour comparer ce qui est comparable. */
    private function normalizedColumn(string $column): string
    {
        $expression = $column;
        foreach ([' ', '-', '.', '/'] as $char) {
            $expression = "REPLACE({$expression}, '{$char}', '')";
        }

        return "UPPER({$expression})";
    }

    public function index(Request $request): JsonResponse
    {
        $q = Customer::query()->with(['individualProfile', 'companyProfile', 'latestKycCase']);

        if ($s = $request->query('search')) {
            $q->where(function ($w) use ($s) {
                $w->where('customer_code', 'like', "%{$s}%")
                    ->orWhereHas('individualProfile', fn ($p) => $p->where('first_name', 'like', "%{$s}%")->orWhere('last_name', 'like', "%{$s}%")->orWhere('national_id_number', 'like', "%{$s}%"))
                    ->orWhereHas('companyProfile', fn ($p) => $p->where('legal_name', 'like', "%{$s}%")->orWhere('trade_name', 'like', "%{$s}%")->orWhere('ice', 'like', "%{$s}%"));
            });
        }
        if ($t = $request->query('type')) {
            $q->where('customer_type', $t);
        }
        if ($st = $request->query('status')) {
            $q->where('status', $st);
        }
        if ($rl = $request->query('risk_level')) {
            $q->where('risk_level', $rl);
        }
        if ($request->has('is_blacklisted')) {
            $q->where('is_blacklisted', filter_var($request->query('is_blacklisted'), FILTER_VALIDATE_BOOLEAN));
        }
        if ($kyc = $request->query('kyc_status')) {
            $q->whereHas('latestKycCase', fn ($k) => $k->where('kyc_status', $kyc));
        }
        if ($b = $request->query('branch_id')) {
            $q->where('branch_id', $b);
        }

        $per = min(100, max(1, (int) $request->query('per_page', 25)));
        $page = $q->orderByDesc('created_at')->paginate($per);

        return ApiResponse::success(
            CustomerResource::collection($page->items())->resolve($request),
            [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ]
        );
    }

    public function show(Customer $customer, Request $request): JsonResponse
    {
        $customer->load(['individualProfile', 'companyProfile', 'addresses', 'contacts', 'bankAccounts', 'latestKycCase']);

        return ApiResponse::success((new CustomerResource($customer))->resolve($request));
    }

    public function store(StoreCustomerRequest $request): JsonResponse
    {
        $data = $request->validated();

        // Idempotency : un replay de la file d'écritures hors ligne du
        // mobile renvoie la même ligne au lieu d'en créer une seconde.
        if (! empty($data['id'])) {
            $existing = Customer::query()
                ->with(['individualProfile', 'companyProfile', 'addresses', 'contacts', 'bankAccounts', 'latestKycCase'])
                ->find($data['id']);
            if ($existing) {
                return ApiResponse::success((new CustomerResource($existing))->resolve($request));
            }
        }

        // Dé-doublonnage : une demande du site convertie en réservation crée
        // un client. Si le même visiteur revient (ou si l'agent relance la
        // conversion), on retombait sur un nouveau CL-00xx à chaque fois
        // parce que la liste clients ne charge pas les contacts côté front.
        // On vérifie donc ici, par téléphone (8 derniers chiffres), qu'un
        // particulier identique n'existe pas déjà dans la même société —
        // si oui on le renvoie tel quel au lieu d'en créer un doublon.
        $primaryPhone = collect($data['contacts'] ?? [])
            ->first(fn ($c) => in_array(($c['contact_type'] ?? ''), ['mobile', 'phone'], true));
        $phoneDigits = $primaryPhone ? preg_replace('/\D+/', '', (string) ($primaryPhone['value'] ?? '')) : '';
        if ($phoneDigits !== '' && strlen($phoneDigits) >= 6) {
            $tail = substr($phoneDigits, -8);
            $companyId = $data['company_id'] ?? $request->user()?->company_id;
            $existing = Customer::query()
                ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                ->where('is_blacklisted', false)
                ->whereHas('contacts', function ($q) use ($tail) {
                    $q->whereIn('contact_type', ['mobile', 'phone'])
                      ->whereRaw("RIGHT(REGEXP_REPLACE(COALESCE(value, ''), '[^0-9]', ''), 8) = ?", [$tail]);
                })
                ->with(['individualProfile', 'companyProfile', 'addresses', 'contacts', 'bankAccounts', 'latestKycCase'])
                ->orderBy('created_at')
                ->first();
            if ($existing) {
                return ApiResponse::success((new CustomerResource($existing))->resolve($request), ['message' => 'Client existant réutilisé.']);
            }
        }

        // Garde âge minimum pour les particuliers : Paramètres → Clients
        // fixe `min_client_age`. 0 = pas de limite. Le profil arrive dans
        // `individual_profile.date_of_birth` (web + mobile) — on refuse
        // avant d'ouvrir la transaction si la date est présente et trop
        // récente, sans casser la création quand la DOB n'est pas renseignée.
        $dob = $data['individual_profile']['date_of_birth'] ?? null;
        if ($dob) {
            $companyIdForAgeCheck = $data['company_id'] ?? optional($request->user())->company_id;
            $minAge = (int) \App\Support\CompanyDefaults::get($companyIdForAgeCheck, 'clients.min_client_age', 0);
            if ($minAge > 0) {
                try {
                    $age = \Carbon\Carbon::parse($dob)->age;
                    if ($age < $minAge) {
                        return ApiResponse::error(
                            'Le client doit avoir au moins '.$minAge.' ans (âge calculé : '.$age.').',
                            422,
                            ['individual_profile.date_of_birth' => ['min_client_age']],
                        );
                    }
                } catch (\Throwable) {
                    // Date illisible : on laisse passer, la validation
                    // standard du champ attrape déjà les formats invalides.
                }
            }
        }

        $customer = DB::transaction(function () use ($data, $request) {
            $c = new Customer;
            $c->id = $data['id'] ?? (string) Str::uuid();
            // La génération auto honore Paramètres → Clients
            // (customer_code_prefix / _padding). Le toggle
            // `customer_code_auto_generate` existe pour que l'admin
            // puisse rendre la saisie du code obligatoire côté UI ;
            // côté backend on retombe quand même sur la séquence si le
            // code n'est pas fourni, sinon la ligne serait sans
            // identifiant visible.
            $companyId = $data['company_id'] ?? optional($request->user())->company_id;
            $c->customer_code = $data['customer_code'] ?? $this->generateCustomerCode($companyId);
            $c->customer_type = $data['customer_type'];
            $c->status = $data['status'] ?? 'active';
            $c->risk_level = $data['risk_level'] ?? 'normal';
            $c->preferred_language = $data['preferred_language'] ?? 'fr';
            $c->source_channel = $data['source_channel'] ?? null;
            $c->branch_id = $data['branch_id'] ?? null;
            $c->company_id = $data['company_id'] ?? $request->user()?->company_id;
            $c->assigned_to_user_id = $data['assigned_to_user_id'] ?? null;
            $c->save();

            if ($c->customer_type === 'PARTICULIER' && ! empty($data['individual_profile'])) {
                $c->individualProfile()->create(array_merge($data['individual_profile'], ['customer_id' => $c->id]));
            }
            if ($c->customer_type === 'ENTREPRISE' && ! empty($data['company_profile'])) {
                $c->companyProfile()->create(array_merge($data['company_profile'], ['customer_id' => $c->id]));
            }

            foreach ($data['contacts'] ?? [] as $cc) {
                $c->contacts()->create($cc);
            }
            foreach ($data['addresses'] ?? [] as $ad) {
                $c->addresses()->create($ad);
            }

            // Always open a pending KYC case on creation.
            CustomerKycCase::create([
                'id' => (string) Str::uuid(),
                'customer_id' => $c->id,
                'kyc_status' => 'pending',
                'verification_level' => 'basic',
            ]);

            return $c->load(['individualProfile', 'companyProfile', 'addresses', 'contacts', 'bankAccounts', 'latestKycCase']);
        });

        AuditLogger::created($customer, $request->user(), request: $request);

        return ApiResponse::success((new CustomerResource($customer))->resolve($request), null, null, 201);
    }

    public function update(UpdateCustomerRequest $request, Customer $customer): JsonResponse
    {
        $data = $request->validated();
        $before = $customer->getOriginal();
        DB::transaction(function () use ($customer, $data) {
            foreach (['customer_code', 'customer_type', 'status', 'risk_level', 'preferred_language', 'source_channel', 'branch_id', 'assigned_to_user_id'] as $k) {
                if (array_key_exists($k, $data)) {
                    $customer->{$k} = $data[$k];
                }
            }
            $customer->save();

            if (! empty($data['individual_profile']) && $customer->customer_type === 'PARTICULIER') {
                $customer->individualProfile()->updateOrCreate(
                    ['customer_id' => $customer->id],
                    $data['individual_profile']
                );
            }
            if (! empty($data['company_profile']) && $customer->customer_type === 'ENTREPRISE') {
                $customer->companyProfile()->updateOrCreate(
                    ['customer_id' => $customer->id],
                    $data['company_profile']
                );
            }
        });
        AuditLogger::updated($customer, $request->user(), before: $before, after: $customer->getChanges(), request: $request);
        $customer->load(['individualProfile', 'companyProfile', 'addresses', 'contacts', 'bankAccounts', 'latestKycCase']);

        return ApiResponse::success((new CustomerResource($customer))->resolve($request));
    }

    public function destroy(Customer $customer, Request $request): JsonResponse
    {
        AuditLogger::deleted($customer, $request->user(), request: $request);
        $customer->delete();

        return ApiResponse::message('Customer deleted', 200);
    }

    /**
     * Aggregated dossier endpoint — identity + contacts + documents + contracts + payments + KYC + risk.
     */
    public function dossier(Customer $customer, Request $request): JsonResponse
    {
        $customer->load([
            'individualProfile',
            'companyProfile',
            'employmentProfile',
            'addresses',
            'contacts',
            'bankAccounts',
            'kycCases' => fn ($q) => $q->orderByDesc('created_at')->with('documents'),
            'blacklistEntries' => fn ($q) => $q->orderByDesc('added_at'),
            'notes' => fn ($q) => $q->orderByDesc('created_at')->limit(50),
        ]);

        $contracts = [];
        $payments = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('contracts')) {
            $contracts = DB::table('contracts')
                ->where('customer_id', $customer->id)
                ->orderByDesc('created_at')
                ->limit(50)
                ->get();
        }
        if (\Illuminate\Support\Facades\Schema::hasTable('payments')) {
            $contractIds = collect($contracts)->pluck('id')->all();
            if (! empty($contractIds)) {
                $payments = DB::table('payments')
                    ->whereIn('contract_id', $contractIds)
                    ->orderByDesc('payment_date')
                    ->limit(100)
                    ->get();
            }
        }

        return ApiResponse::success([
            'customer' => (new CustomerResource($customer))->resolve($request),
            'identity' => [
                'individual_profile' => $customer->individualProfile,
                'company_profile' => $customer->companyProfile,
                'employment_profile' => $customer->employmentProfile,
            ],
            'addresses' => $customer->addresses,
            'contacts' => $customer->contacts,
            'bank_accounts' => $customer->bankAccounts,
            'kyc' => [
                'cases' => $customer->kycCases,
                'latest_status' => optional($customer->kycCases->first())->kyc_status ?? 'pending',
            ],
            'blacklist' => [
                'active' => $customer->blacklistEntries->whereNull('removed_at')->values(),
                'history' => $customer->blacklistEntries,
            ],
            'notes' => $customer->notes,
            'contracts' => $contracts,
            'payments' => $payments,
            'risk' => [
                'level' => $customer->risk_level,
                'is_blacklisted' => (bool) $customer->is_blacklisted,
                'score' => optional($customer->kycCases->first())->risk_score,
            ],
        ]);
    }

    /**
     * Génère un code séquentiel honorant Paramètres → Clients
     * (customer_code_prefix / _padding). Défauts historiques : « CL- »
     * + 4 chiffres, pour que les clients existants restent bien ordonnés.
     */
    private function generateCustomerCode(?string $companyId = null): string
    {
        $prefix = (string) \App\Support\CompanyDefaults::get($companyId, 'clients.customer_code_prefix', 'CL-');
        $padding = (int) \App\Support\CompanyDefaults::get($companyId, 'clients.customer_code_padding', 4);
        $prefix = \App\Support\NumberingPrefix::normalize($prefix, 'CL-');
        $padding = max(3, min(10, $padding));

        $latest = Customer::query()
            ->where('customer_code', 'like', $prefix . '%')
            ->orderByRaw('CAST(SUBSTRING(customer_code, ?) AS UNSIGNED) DESC', [strlen($prefix) + 1])
            ->value('customer_code');

        $seq = 1;
        if ($latest && preg_match('/^' . preg_quote($prefix, '/') . '(\d+)$/', $latest, $m)) {
            $seq = (int) $m[1] + 1;
        }

        return $prefix . str_pad((string) $seq, $padding, '0', STR_PAD_LEFT);
    }

    /** GET /v1/customers/export.xlsx — honors the same filters as index(). */
    public function export(Request $request)
    {
        $q = Customer::query()->with(['individualProfile', 'companyProfile', 'latestKycCase']);

        if ($s = $request->query('search')) {
            $q->where(function ($w) use ($s) {
                $w->where('customer_code', 'like', "%{$s}%")
                    ->orWhereHas('individualProfile', fn ($p) => $p->where('first_name', 'like', "%{$s}%")->orWhere('last_name', 'like', "%{$s}%")->orWhere('national_id_number', 'like', "%{$s}%"))
                    ->orWhereHas('companyProfile', fn ($p) => $p->where('legal_name', 'like', "%{$s}%")->orWhere('trade_name', 'like', "%{$s}%")->orWhere('ice', 'like', "%{$s}%"));
            });
        }
        if ($t = $request->query('type')) {
            $q->where('customer_type', $t);
        }
        if ($st = $request->query('status')) {
            $q->where('status', $st);
        }
        if ($rl = $request->query('risk_level')) {
            $q->where('risk_level', $rl);
        }
        if ($request->has('is_blacklisted')) {
            $q->where('is_blacklisted', filter_var($request->query('is_blacklisted'), FILTER_VALIDATE_BOOLEAN));
        }
        if ($kyc = $request->query('kyc_status')) {
            $q->whereHas('latestKycCase', fn ($k) => $k->where('kyc_status', $kyc));
        }
        if ($b = $request->query('branch_id')) {
            $q->where('branch_id', $b);
        }

        $rows = [];
        $q->orderByDesc('created_at')->limit(10000)->chunk(500, function ($chunk) use (&$rows) {
            foreach ($chunk as $c) {
                $ind = $c->individualProfile;
                $comp = $c->companyProfile;
                $name = $ind
                    ? trim(($ind->first_name ?? '').' '.($ind->last_name ?? ''))
                    : (($comp->trade_name ?? null) ?: ($comp->legal_name ?? ''));
                $cin = $ind->national_id_number ?? '';
                $ice = $comp->ice ?? '';
                $rows[] = [
                    $c->customer_code,
                    $name,
                    $c->customer_type === 'individual' ? 'Particulier' : 'Entreprise',
                    $cin,
                    $ice,
                    $c->status,
                    $c->risk_level ?? '',
                    $c->is_blacklisted ? 'Oui' : 'Non',
                    optional($c->latestKycCase)->kyc_status ?? '',
                    optional($c->created_at)->format('Y-m-d H:i'),
                ];
            }
        });

        $path = \App\Services\SimpleXlsxWriter::make('Clients', [
            'Code',
            'Nom',
            'Type',
            'CIN',
            'ICE',
            'Statut',
            'Risque',
            'Blacklist',
            'KYC',
            'Créé le',
        ], $rows);

        $filename = 'clients-'.now()->format('Ymd-His').'.xlsx';

        return response()->download($path, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }
}
