<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\CompanySetting;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CompanySettingsController extends Controller
{
    /**
     * Agrégat de tous les groupes de réglages. L'écran /settings/parameters
     * (ParametersPage, ContractSettingsPage) consomme cette route pour peupler
     * tous les onglets en une seule requête — plus simple que de requêter
     * chaque groupe séparément. Les intégrations (SMTP) ne sont incluses que
     * pour les admins ; sinon le groupe est renvoyé vide pour que l'UI puisse
     * cacher cette section sans erreur.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $companyId = optional($user)->company_id;
        $groups = ['reservations', 'contracts', 'invoicing', 'payments', 'notifications', 'branding', 'gps', 'clients', 'accidents'];
        $codes = $user?->roleCodes() ?? [];
        $canReadIntegrations = (bool) array_intersect(['ADMIN', 'DIRECTEUR'], $codes);
        if ($canReadIntegrations) {
            $groups[] = 'integrations';
        }
        $out = [];
        foreach ($groups as $group) {
            $settings = CompanySetting::getAll($group, $companyId);
            if ($group === 'integrations' && $canReadIntegrations) {
                $hasPwd = ! empty($settings['smtp_password']);
                $settings['smtp_password'] = '';
                $settings['smtp_password_set'] = $hasPwd ? '1' : '0';
            }
            if ($group === 'accidents') {
                // Nouveau groupe : sans ligne enregistrée, l'onglet Sinistres
                // doit montrer les valeurs réellement appliquées.
                $settings = array_replace(self::defaults()['accidents'], $settings);
            }
            $out[$group] = $settings;
        }

        return ApiResponse::success($out);
    }

    /**
     * Met à jour plusieurs groupes de réglages en un seul PUT. Payload
     * attendu : { contracts: {key:value,…}, reservations: {…}, … }.
     * Chaque groupe est validé via allowedKeys() comme sur update() et
     * audité à part pour que l'historique reste granulaire.
     */
    public function updateAll(Request $request): JsonResponse
    {
        $user = $request->user();
        $companyId = optional($user)->company_id;
        $codes = $user?->roleCodes() ?? [];
        $canWriteIntegrations = (bool) array_intersect(['ADMIN', 'DIRECTEUR'], $codes);

        $payload = $request->validate([
            '*' => ['sometimes', 'array'],
        ]);
        // Laravel validation on wildcard preserves top-level structure.
        $groups = is_array($payload) ? $payload : [];

        $result = [];
        foreach ($groups as $group => $settings) {
            if (! is_array($settings)) continue;
            $allowed = $this->allowedKeys((string) $group);
            if (empty($allowed)) continue;
            if ($group === 'integrations' && ! $canWriteIntegrations) continue;

            $input = collect($settings)
                ->only($allowed)
                ->map(fn ($v) => $this->normalizeValue((string) $group, $v))
                ->toArray();

            if ($group === 'integrations' &&
                (! isset($input['smtp_password']) || trim((string) $input['smtp_password']) === '')) {
                unset($input['smtp_password']);
            }

            $before = CompanySetting::getAll((string) $group, $companyId);
            CompanySetting::setAll((string) $group, $companyId, $input);
            $after = CompanySetting::getAll((string) $group, $companyId);

            AuditLogger::record(
                action: 'settings_updated',
                user: $user,
                entityType: 'company_settings',
                entityId: (string) $group,
                before: $before,
                after: $after,
                module: 'admin',
                label: 'Paramètres modifiés : '.$group,
                request: $request,
            );

            $result[$group] = $after;
        }

        return ApiResponse::success($result);
    }

    public function show(Request $request, string $group): JsonResponse
    {
        // Les réglages opérationnels (contracts, reservations…) sont lisibles
        // par tout utilisateur authentifié — les pages Réservations/Contrats en
        // ont besoin. Les intégrations (SMTP) restent réservées aux admins.
        if ($group === 'integrations') {
            $codes = $request->user()?->roleCodes() ?? [];
            if (! array_intersect(['ADMIN', 'DIRECTEUR'], $codes)) {
                abort(403);
            }
        }

        $companyId = optional($request->user())->company_id;
        $settings = CompanySetting::getAll($group, $companyId);

        // Ne jamais renvoyer le mot de passe SMTP en clair : on expose
        // seulement un indicateur « déjà renseigné ».
        if ($group === 'integrations') {
            $hasPwd = ! empty($settings['smtp_password']);
            $settings['smtp_password'] = '';
            $settings['smtp_password_set'] = $hasPwd ? '1' : '0';
        }

        return ApiResponse::success(['group' => $group, 'settings' => $settings]);
    }

    public function update(Request $request, string $group): JsonResponse
    {
        $allowed = $this->allowedKeys($group);
        $data = $request->validate([
            'settings' => ['present', 'array'],
            'settings.*' => ['nullable', 'max:500'],
        ]);

        $settings = $data['settings'] ?? [];
        $input = collect($settings)->only($allowed)->map(fn ($v) => $this->normalizeValue($group, $v))->toArray();

        // Mot de passe SMTP : on ne l'écrase que si une nouvelle valeur est
        // fournie (l'UI envoie vide quand l'admin ne change pas le secret).
        if ($group === 'integrations' &&
            (! isset($input['smtp_password']) || trim((string) $input['smtp_password']) === '')) {
            unset($input['smtp_password']);
        }

        $companyId = optional($request->user())->company_id;

        $before = CompanySetting::getAll($group, $companyId);
        CompanySetting::setAll($group, $companyId, $input);
        $after = CompanySetting::getAll($group, $companyId);

        AuditLogger::record(
            action: 'settings_updated',
            user: $request->user(),
            entityType: 'company_settings',
            entityId: $group,
            before: $before,
            after: $after,
            module: 'admin',
            label: 'Paramètres modifiés : '.$group,
            request: $request,
        );

        return ApiResponse::success(['group' => $group, 'settings' => $after]);
    }

    /**
     * Valeurs stockées en chaîne. Pour `accidents`, un booléen faux devient
     * '0' et non '' : CompanyDefaults::get() remplace '' par le défaut ('1'),
     * ce qui rendrait une case décochée sans effet. Les autres groupes
     * gardent l'ancien comportement (leurs écrans lisent '' comme faux).
     */
    private function normalizeValue(string $group, mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        if ($group === 'accidents' && is_bool($v)) {
            return $v ? '1' : '0';
        }

        return (string) $v;
    }

    /**
     * Allowed keys per group — MUST mirror CompanySettingsPayload in
     * frontend/services/companySettingsApi.ts (the DTO is the source of truth).
     * Any key not listed here is silently dropped by updateAll/update, so an
     * entry missing here = an UI field whose Save is discarded.
     */
    private function allowedKeys(string $group): array
    {
        return match ($group) {
            'contracts' => [
                'default_km_per_month',
                'default_deposit_mad',
                'default_deposit_pct',
                'default_expected_day',
                'default_payment_terms',
                'approval_threshold_mad',
                'default_penalty_per_day',
                'contract_number_prefix',
                'contract_number_padding',
                'auto_generate_pdf',
                // Comma-separated whitelist of contract types the wizard
                // offers (LLD, LOCATION_COURTE, LOA, CREDIT_AUTO, VENTE_VO).
                // Empty / unset = default (LLD + LOCATION_COURTE only).
                'enabled_contract_types',
            ],
            'reservations' => [
                'auto_cancel_hours',
                'confirmation_lead_hours',
                'allow_same_day_pickup',
                'default_type',
                'require_deposit',
                'lld_threshold_months',
            ],
            'clients' => [
                // Required documents — CSV of document codes that MUST be on
                // file before a contract can be generated. Codes are the same
                // keys the mobile Annexes step and the web EntityDocuments
                // picker already use (cin, driving_license, income_proof,
                // address_proof, rib, passport, financial_statements,
                // rc_cert, ice_cert, cnss_cert).
                'required_documents_individual',
                'required_documents_entreprise',
                // Validity / compliance policy
                'min_client_age',                   // years, individual
                'min_driving_license_months',       // months since issue
                'document_expiry_warning_days',     // alert N days before expiry
                'require_compliance_before_contract', // bool-ish '1'/'0'
                'block_contract_if_documents_missing', // bool-ish
                'require_second_driver_license',    // bool-ish
                // KYC / dossier
                'kyc_manual_approval_required',     // bool-ish
                'max_active_contracts_per_client',  // 0 = illimité
                'blacklist_blocks_new_reservations', // bool-ish
                // Numérotation client
                'customer_code_prefix',
                'customer_code_padding',
                'customer_code_auto_generate',      // bool-ish
                // Defaults
                'default_customer_type',            // 'individual' | 'entreprise'
                'default_customer_language',        // 'fr' | 'ar' | 'en'
            ],
            'integrations' => [
                'smtp_host',
                'smtp_port',
                'smtp_user',
                'smtp_password',
                'smtp_encryption',
                'smtp_sender_name',
                'smtp_from_address',
            ],
            'invoicing' => [
                'invoice_number_prefix',
                'invoice_number_padding',
                'default_tva_pct',
                'default_net_days',
                'due_date_source',
                'legal_footer',
                'currency_code',
                // DGI e-facturation (Maroc) : identifiant de l'émetteur dans
                // la télédéclaration. Repli sur `branding.company_ice` si
                // vide. `dgi_type_operation` par défaut : 1 = Ventes.
                'dgi_declarer_ice',
                'dgi_type_operation',
            ],
            'payments' => [
                'default_currency',
                'accept_partial',
                'cheque_grace_days',
                'payment_number_prefix',
            ],
            'notifications' => [
                'insurance_warning_days',
                'tech_control_warning_days',
                'vignette_warning_days',
                'maintenance_warning_km',
                'contract_expiry_warning_days',
                'send_whatsapp_confirmation',
                'send_email_reminders',
            ],
            'branding' => [
                'company_display_name',
                'company_ice',
                'company_rc',
                'company_if',
                'company_cnss',
                'default_language',
                'timezone',
            ],
            'gps' => [
                'provider',
                'api_base_url',
                'api_key',
                'api_secret',
                'account_id',
                'refresh_interval_seconds',
                'live_tracking_enabled',
                'trip_recording_enabled',
                'geofences_enabled',
                'idle_alert_minutes',
                'speed_alert_kmh',
                'position_retention_days',
            ],
            // Sinistres (spec §7). Lu par AccidentService,
            // AccidentFinanceService et driveflow:check-accident-deadlines.
            'accidents' => [
                'declaration_deadline_days',      // délai de déclaration à l'assureur
                'expert_report_deadline_days',    // alerte si pas de rapport d'expert
                'auto_block_vehicle',             // bool-ish : véhicule en MAINTENANCE si major/total_loss
                'auto_swap_on_major',             // bool-ish : alerter pour un véhicule de remplacement
                'require_photos_min',             // photos minimum pour « Documenté »
                'deductible_applies_to_client',   // bool-ish : franchise retenue sur la caution client
                'recovery_invoice_prefix',
                'recovery_invoice_padding',
            ],
            default => [],
        };
    }

    /**
     * Defaults merged under the saved row-per-key values by CompanyDefaults.
     * MUST mirror the TS DTO (CompanySettingsPayload) key-for-key so that a
     * fresh install already honours sensible business values. All values are
     * stored as strings in `company_settings.value` and cast at read sites.
     *
     * @return array<string, array<string, string>>
     */
    public static function defaults(): array
    {
        return [
            'reservations' => [
                'auto_cancel_hours' => '48',
                'confirmation_lead_hours' => '24',
                'allow_same_day_pickup' => '1',
                'default_type' => 'LOCATION_COURTE',
                'require_deposit' => '1',
                'lld_threshold_months' => '3',
            ],
            'contracts' => [
                'default_km_per_month' => '2500',
                'default_deposit_mad' => '3000',
                'default_deposit_pct' => '0',
                'default_expected_day' => '1',
                'default_payment_terms' => 'monthly',
                'approval_threshold_mad' => '0',
                'default_penalty_per_day' => '0',
                'contract_number_prefix' => 'CT-',
                'contract_number_padding' => '4',
                'auto_generate_pdf' => '1',
                'enabled_contract_types' => 'LLD,LOCATION_COURTE',
            ],
            'invoicing' => [
                'invoice_number_prefix' => 'INV-',
                'invoice_number_padding' => '4',
                'default_tva_pct' => '20',
                'default_net_days' => '30',
                'due_date_source' => 'reservation_end',
                'legal_footer' => '',
                'currency_code' => 'MAD',
                'dgi_declarer_ice' => '',
                'dgi_type_operation' => '1',
            ],
            'payments' => [
                'default_currency' => 'MAD',
                'accept_partial' => '1',
                'cheque_grace_days' => '3',
                'payment_number_prefix' => 'PAY-',
            ],
            'notifications' => [
                'insurance_warning_days' => '30',
                'tech_control_warning_days' => '30',
                'vignette_warning_days' => '30',
                'maintenance_warning_km' => '1000',
                'contract_expiry_warning_days' => '15',
                'send_whatsapp_confirmation' => '0',
                'send_email_reminders' => '1',
            ],
            'branding' => [
                'company_display_name' => '',
                'company_ice' => '',
                'company_rc' => '',
                'company_if' => '',
                'company_cnss' => '',
                'default_language' => 'fr',
                'timezone' => 'Africa/Casablanca',
            ],
            'gps' => [
                'provider' => '',
                'api_base_url' => '',
                'api_key' => '',
                'api_secret' => '',
                'account_id' => '',
                'refresh_interval_seconds' => '60',
                'live_tracking_enabled' => '0',
                'trip_recording_enabled' => '0',
                'geofences_enabled' => '0',
                'idle_alert_minutes' => '15',
                'speed_alert_kmh' => '120',
                'position_retention_days' => '90',
            ],
            'clients' => [
                'required_documents_individual' => 'cin,driving_license',
                'required_documents_entreprise' => 'rc_cert,ice_cert',
                'min_client_age' => '21',
                'min_driving_license_months' => '12',
                'document_expiry_warning_days' => '30',
                'require_compliance_before_contract' => '0',
                'block_contract_if_documents_missing' => '0',
                'require_second_driver_license' => '0',
                'kyc_manual_approval_required' => '0',
                'max_active_contracts_per_client' => '0',
                'blacklist_blocks_new_reservations' => '1',
                'customer_code_prefix' => 'CL',
                'customer_code_padding' => '4',
                'customer_code_auto_generate' => '1',
                'default_customer_type' => 'individual',
                'default_customer_language' => 'fr',
            ],
            'accidents' => [
                'declaration_deadline_days' => '5',
                'expert_report_deadline_days' => '15',
                'auto_block_vehicle' => '1',
                'auto_swap_on_major' => '1',
                'require_photos_min' => '4',
                'deductible_applies_to_client' => '1',
                'recovery_invoice_prefix' => 'REC-',
                'recovery_invoice_padding' => '6',
            ],
        ];
    }

    /**
     * Envoie un email de test via le SMTP configuré (Paramètres →
     * Intégrations) à l'adresse de l'utilisateur courant, pour valider les
     * réglages avant de compter dessus pour les resets de mot de passe.
     */
    public function testEmail(Request $request): JsonResponse
    {
        $user = $request->user();
        // Par défaut, on envoie le test à l'adresse SMTP configurée
        // (smtp_from_address ou smtp_user), pas à l'email de login de l'admin.
        $integrations = CompanySetting::getAll('integrations', optional($user)->company_id);
        $configured = trim((string) ($integrations['smtp_from_address'] ?? ''))
            ?: trim((string) ($integrations['smtp_user'] ?? ''));
        $to = $request->input('to') ?: ($configured ?: optional($user)->email);
        if (! $to) {
            return ApiResponse::message('Aucune adresse de destination.', 422);
        }

        try {
            \App\Services\CompanyMailer::send(
                optional($user)->company_id,
                (string) $to,
                new \App\Mail\TestEmailMail((string) $to),
            );
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('smtp test failed', ['error' => $e->getMessage()]);
            // L'endpoint est réservé aux admins : on renvoie l'erreur SMTP
            // brute (tronquée) en plus du message traduit pour diagnostiquer.
            $raw = trim($e->getMessage());
            if (mb_strlen($raw) > 300) {
                $raw = mb_substr($raw, 0, 300).'…';
            }
            $msg = \App\Services\CompanyMailer::translateError($e).' — '.$raw;

            return ApiResponse::message($msg, 422);
        }

        return ApiResponse::success(['message' => "Email de test envoyé à {$to}."]);
    }
}
