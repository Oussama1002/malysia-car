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
        $groups = ['reservations', 'contracts', 'invoicing', 'payments', 'notifications', 'branding', 'gps', 'clients'];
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
                ->map(fn ($v) => $v === null ? null : (string) $v)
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
        $input = collect($settings)->only($allowed)->map(fn ($v) => $v === null ? null : (string) $v)->toArray();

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

    private function allowedKeys(string $group): array
    {
        return match ($group) {
            'contracts' => [
                'default_km_per_day',
                'default_km_per_month',
                'default_deposit_mad',
                'default_payment_day',
                'default_payment_terms',
                'lld_min_days',
                'lld_max_days',
                'lcd_min_days',
                'lcd_max_days',
                'loa_min_days',
                'loa_max_days',
                'credit_min_days',
                'credit_max_days',
                'default_tax_rate',
                'default_penalty_per_km',
                'default_daily_rate_mad',
                'default_monthly_rate_mad',
                // Comma-separated whitelist of contract types the wizard
                // offers (LLD, LOCATION_COURTE, LOA, CREDIT_AUTO, VENTE_VO).
                // Empty / unset = default (LLD + LOCATION_COURTE only), so a
                // migrated DB without this key keeps the business rule the
                // user asked for.
                'enabled_contract_types',
            ],
            'reservations' => [
                'default_reservation_type',
                'auto_confirm',
                'max_reservation_days',
                'min_reservation_hours',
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
            default => [],
        };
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
