<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Contract;

/**
 * Résout le thème PDF d'un contrat à partir de son agence (`branch_id`).
 *
 * Le résultat fusionne la config historique `contract_form` (coordonnées
 * de base) avec les overrides du thème `contract_themes.<slug>`. Les blades
 * consomment uniquement `$conf` injecté via les données de rendu — elles
 * ne connaissent plus le slug du thème, seulement le tableau fusionné.
 */
class ContractThemeResolver
{
    /**
     * @return array{
     *     slug: string,
     *     facsimile_view: string,
     *     overlay_view: string,
     *     conf: array<string, mixed>
     * }
     */
    public function resolveForContract(?Contract $contract): array
    {
        $slug = 'default';
        if ($contract && $contract->branch_id) {
            $branch = Branch::query()->find($contract->branch_id);
            if ($branch && is_string($branch->contract_theme) && $branch->contract_theme !== '') {
                $slug = $branch->contract_theme;
            }
        }

        return $this->resolveForSlug($slug);
    }

    /**
     * @return array{
     *     slug: string,
     *     facsimile_view: string,
     *     overlay_view: string,
     *     conf: array<string, mixed>
     * }
     */
    public function resolveForSlug(string $slug): array
    {
        $themes = (array) config('contract_themes', []);
        $base = (array) config('contract_form', []);

        $theme = is_array($themes[$slug] ?? null) ? $themes[$slug] : [];
        if ($slug !== 'default' && empty($theme)) {
            // Slug inconnu : on retombe sur le défaut sans casser l'impression.
            $slug = 'default';
            $theme = is_array($themes['default'] ?? null) ? $themes['default'] : [];
        }

        $conf = $base;
        foreach (['offset_x', 'offset_y', 'font_size'] as $key) {
            if (array_key_exists($key, $theme)) {
                $conf[$key] = $theme[$key];
            }
        }
        if (isset($theme['fields']) && is_array($theme['fields'])) {
            $fields = isset($conf['fields']) && is_array($conf['fields']) ? $conf['fields'] : [];
            foreach ($theme['fields'] as $fieldKey => $spec) {
                if (! is_array($spec)) {
                    continue;
                }
                $current = isset($fields[$fieldKey]) && is_array($fields[$fieldKey])
                    ? $fields[$fieldKey]
                    : [];
                $fields[$fieldKey] = array_replace($current, $spec);
            }
            $conf['fields'] = $fields;
        }

        return [
            'slug' => $slug,
            'facsimile_view' => (string) ($theme['facsimile_view'] ?? 'pdf.contract_facsimile'),
            'overlay_view' => (string) ($theme['overlay_view'] ?? 'pdf.contract_overlay'),
            'conf' => $conf,
        ];
    }

    /** @return array<int, array{slug: string, label: string}> */
    public function catalog(): array
    {
        $themes = (array) config('contract_themes', []);
        $out = [];
        foreach ($themes as $slug => $_cfg) {
            $out[] = [
                'slug' => (string) $slug,
                'label' => $this->prettyLabel((string) $slug),
            ];
        }

        return $out;
    }

    private function prettyLabel(string $slug): string
    {
        if ($slug === 'default') {
            return 'Formulaire Malysia (défaut)';
        }

        return ucwords(str_replace(['_', '-'], ' ', $slug));
    }
}
