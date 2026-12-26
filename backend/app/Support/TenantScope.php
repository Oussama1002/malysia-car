<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/**
 * Filtre société / agence / client portail appliqué à toute requête Eloquent
 * faite au nom d'un utilisateur connecté.
 *
 * Un modèle peut régler le filtre en surchargeant tenantScopeOptions() :
 *  - `branch`       : false pour les données de niveau société (comptabilité,
 *                     banque, paramètres) que tout le personnel de la société
 *                     doit voir quelle que soit son agence ;
 *  - `include_null` : true pour garder visibles les lignes sans société /
 *                     sans agence (données saisies avant le multi-agence, ou
 *                     communes à toutes les agences) ;
 *  - `via`          : pour une table SANS company_id, nom d'une relation
 *                     belongsTo vers un modèle déjà filtré (client, véhicule,
 *                     écriture…) : la ligne n'est visible que si son parent
 *                     l'est. Les parents supprimés (soft delete) comptent.
 */
trait TenantScope
{
    /** @var array<string,array<string,bool>> */
    private static array $tenantScopeColumns = [];

    public static function bootTenantScope(): void
    {
        static::addGlobalScope('tenant_scope', function (Builder $builder): void {
            // Commandes artisan / cron : pas d'utilisateur, pas de filtre.
            // Les tests passent aussi par la console mais doivent voir le
            // filtre, sinon aucune fuite inter-société n'y est détectable.
            if (app()->runningInConsole() && ! app()->runningUnitTests()) {
                return;
            }

            $user = Auth::user();
            if (! $user) {
                return;
            }

            static::applyTenantFilter($builder, $builder->getModel(), $user, strictPortal: false);
        });
    }

    public function scopeForTenant(Builder $query, Model $user): Builder
    {
        static::applyTenantFilter($query, $this, $user, strictPortal: true);

        return $query;
    }

    /**
     * Réglages du filtre pour ce modèle (voir l'en-tête du trait).
     *
     * @return array{branch?: bool, include_null?: bool, via?: string|null}
     */
    public function tenantScopeOptions(): array
    {
        return ['branch' => true, 'include_null' => false, 'via' => null];
    }

    private static function applyTenantFilter(Builder $builder, Model $model, Model $user, bool $strictPortal): void
    {
        $table = $model->getTable();
        $role = strtoupper((string) ($user->primaryRoleCode() ?? ''));
        $opts = $model->tenantScopeOptions() + ['branch' => true, 'include_null' => false, 'via' => null];

        $match = function (string $column, string $value) use ($builder, $table, $opts): void {
            if ($opts['include_null']) {
                $builder->where(fn ($w) => $w->where($table.'.'.$column, $value)->orWhereNull($table.'.'.$column));
            } else {
                $builder->where($table.'.'.$column, $value);
            }
        };

        if (self::hasColumnCached($table, 'company_id') && ! empty($user->company_id)) {
            $match('company_id', (string) $user->company_id);
        } elseif ($opts['via'] && ! empty($user->company_id)) {
            $via = (string) $opts['via'];
            $fk = $table.'.'.$model->{$via}()->getForeignKeyName();
            // Mode explicite (forTenant) : le parent est filtré explicitement
            // aussi, le filtre global pouvant être inactif (console).
            $parentVisible = function ($q) use ($strictPortal, $user) {
                $q->withoutGlobalScope(\Illuminate\Database\Eloquent\SoftDeletingScope::class);
                if ($strictPortal && method_exists($q->getModel(), 'scopeForTenant')) {
                    $q->forTenant($user);
                }
            };
            if ($opts['include_null']) {
                $builder->where(fn ($w) => $w->whereHas($via, $parentVisible)->orWhereNull($fk));
            } else {
                $builder->whereHas($via, $parentVisible);
            }
        }

        $isPrivileged = in_array($role, ['ADMIN', 'DIRECTEUR'], true);
        if ($opts['branch'] && ! $isPrivileged && self::hasColumnCached($table, 'branch_id') && ! empty($user->branch_id)) {
            $match('branch_id', (string) $user->branch_id);
        }

        if ($role === 'CLIENT_PORTAL' && self::hasColumnCached($table, 'customer_id')) {
            if ($strictPortal) {
                $builder->where($table.'.customer_id', (string) ($user->customer_id ?? '__none__'));
            } elseif (self::hasColumnCached('users', 'customer_id') && ! empty($user->customer_id)) {
                $builder->where($table.'.customer_id', $user->customer_id);
            } else {
                $builder->whereRaw('1 = 0');
            }
        }
    }

    private static function hasColumnCached(string $table, string $column): bool
    {
        if (! isset(self::$tenantScopeColumns[$table][$column])) {
            self::$tenantScopeColumns[$table][$column] = Schema::hasTable($table) && Schema::hasColumn($table, $column);
        }

        return self::$tenantScopeColumns[$table][$column];
    }
}
