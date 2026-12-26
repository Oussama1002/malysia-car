import { type AppRole } from '@/domain/appRole';

/**
 * Aligned with `api/config/erp.php` `permission_roles`. Extend in lockstep with backend.
 */
const PERMISSION_ROLES: Record<string, AppRole[]> = {
  view_fleet: [
    'ADMIN',
    'DIRECTEUR',
    'GESTIONNAIRE_FLOTTE',
    'AGENT_COMMERCIAL',
    'AGENT',
    'AGENT_LIVRAISON',
  ],
  view_customers: [
    'ADMIN',
    'DIRECTEUR',
    'AGENT_COMMERCIAL',
    'ANALYSTE_CREDIT',
    'CONTENTIEUX',
    'AGENT',
  ],
  view_contracts: [
    'ADMIN',
    'DIRECTEUR',
    'AGENT_COMMERCIAL',
    'COMPTABLE',
    'CONTENTIEUX',
    'CLIENT_PORTAL',
    'AGENT',
  ],
  view_finance: ['ADMIN', 'DIRECTEUR', 'COMPTABLE'],
  view_credit: ['ADMIN', 'DIRECTEUR', 'ANALYSTE_CREDIT'],
  // Sinistres — mirror of accidents.* in backend config/erp.php + grants.
  accidents_view: ['ADMIN', 'DIRECTEUR', 'GESTIONNAIRE_FLOTTE', 'COMPTABLE', 'AGENT_COMMERCIAL'],
  accidents_manage: ['ADMIN', 'DIRECTEUR', 'GESTIONNAIRE_FLOTTE'],
  accidents_transition: ['ADMIN', 'DIRECTEUR', 'GESTIONNAIRE_FLOTTE'],
  accidents_finance: ['ADMIN', 'DIRECTEUR', 'COMPTABLE'],
  // Rapports avec données personnelles — backend reports.sensitive.
  reports_sensitive: ['ADMIN', 'DIRECTEUR'],
};

export type ErpPermission = keyof typeof PERMISSION_ROLES;

export function canPerform(role: AppRole, permission: ErpPermission): boolean {
  // ASSISTANT a l'accès opérationnel complet (tout sauf admin
  // utilisateurs / rôles / paramètres), donc il passe toutes les
  // portes « view_* » grossières au même titre qu'ADMIN / DIRECTEUR.
  if (role === 'ADMIN' || role === 'DIRECTEUR' || role === 'ASSISTANT') {
    return true;
  }
  return (PERMISSION_ROLES[permission] ?? []).includes(role);
}
