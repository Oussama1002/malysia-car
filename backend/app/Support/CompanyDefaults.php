<?php

namespace App\Support;

use App\Http\Controllers\Api\V1\CompanySettingsController;
use App\Models\CompanySetting;

/**
 * Values the agency sets once in Paramètres and expects everywhere:
 * the default VAT rate, the kilometres included per month, cheque grace
 * delay… Reads the row-per-key schema (`company_settings.group/key/value`)
 * and merges the saved rows over the hardcoded defaults from
 * CompanySettingsController::defaults() so consumers can `get('invoicing.
 * default_tva_pct')` and always get a value.
 */
class CompanyDefaults
{
    /** @var array<string, array<string, mixed>> */
    private static array $cache = [];

    public static function get(?string $companyId, string $path, mixed $default = null): mixed
    {
        $key = $companyId ?: '__none__';

        if (! array_key_exists($key, self::$cache)) {
            $effectiveCompanyId = $companyId;
            if (! $effectiveCompanyId) {
                // Invoices and contracts do not always carry a company_id
                // (CLI jobs, backfills). With a single tenant — the usual
                // case — resolve it from the one company_id present.
                $distinct = CompanySetting::query()->distinct()->pluck('company_id');
                if ($distinct->count() === 1) {
                    $effectiveCompanyId = $distinct->first();
                }
            }

            $merged = CompanySettingsController::defaults();
            foreach (array_keys($merged) as $group) {
                $saved = CompanySetting::getAll($group, $effectiveCompanyId);
                if (! empty($saved)) {
                    $merged[$group] = array_replace($merged[$group] ?? [], $saved);
                }
            }

            self::$cache[$key] = $merged;
        }

        $value = data_get(self::$cache[$key], $path);

        return $value === null || $value === '' ? $default : $value;
    }

    /** Taux de TVA par défaut, en pourcentage. */
    public static function vatRate(?string $companyId): float
    {
        return (float) self::get($companyId, 'invoicing.default_tva_pct', 0);
    }

    /** Km inclus par mois. */
    public static function kmPerMonth(?string $companyId): int
    {
        return (int) self::get($companyId, 'contracts.default_km_per_month', 0);
    }

    public static function flush(): void
    {
        self::$cache = [];
    }
}
