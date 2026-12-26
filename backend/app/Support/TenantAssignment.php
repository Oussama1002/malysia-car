<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Société / agence qu'un utilisateur a le droit d'écrire sur un enregistrement.
 *
 * Un utilisateur rattaché à une société ne peut créer ou déplacer un
 * enregistrement que dans SA société ; un utilisateur d'agence (hors ADMIN /
 * DIRECTEUR) que dans SON agence. La valeur envoyée par le client n'est
 * retenue que pour un compte sans rattachement (super-admin de plateforme).
 */
final class TenantAssignment
{
    public static function company(?Model $user, ?string $requested): ?string
    {
        $own = $user?->company_id ? (string) $user->company_id : null;

        return $own ?? ($requested ?: null);
    }

    public static function branch(?Model $user, ?string $requested, ?string $fallback = null): ?string
    {
        $role = strtoupper((string) ($user?->primaryRoleCode() ?? $user?->role ?? ''));
        $privileged = in_array($role, ['ADMIN', 'DIRECTEUR'], true);
        if (! $privileged && $user?->branch_id) {
            return (string) $user->branch_id;
        }

        return ($requested ?: null) ?? $fallback;
    }
}
