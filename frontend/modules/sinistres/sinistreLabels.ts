import type {
  InsurerDecision,
  ResponsibleParty,
  SinistreDocType,
  SinistreSeverity,
  SinistreStatus,
} from '@/services/sinistresApi';

type Tone = 'default' | 'success' | 'warning' | 'danger' | 'info';

/** French UI, English DB — backend enums mapped at render time (AGENTS.md §8). */
export const STATUS_FR: Record<SinistreStatus, string> = {
  declared: 'Déclaré',
  documented: 'Documenté',
  quoted: 'Devisé',
  under_repair: 'En réparation',
  repaired: 'Réparé',
  invoiced_insurer: 'Facturé assureur',
  closed: 'Clôturé',
};

export const STATUS_TONE: Record<SinistreStatus, Tone> = {
  declared: 'danger',
  documented: 'warning',
  quoted: 'warning',
  under_repair: 'info',
  repaired: 'info',
  invoiced_insurer: 'info',
  closed: 'success',
};

export const STATUS_ORDER: SinistreStatus[] = [
  'declared',
  'documented',
  'quoted',
  'under_repair',
  'repaired',
  'invoiced_insurer',
  'closed',
];

/** Mirror of AccidentService::ALLOWED (spec §1). The backend stays the judge. */
export const NEXT_STATUSES: Record<SinistreStatus, Exclude<SinistreStatus, 'declared'>[]> = {
  declared: ['documented'],
  documented: ['quoted'],
  quoted: ['under_repair'],
  under_repair: ['repaired'],
  repaired: ['invoiced_insurer', 'closed'],
  invoiced_insurer: ['closed'],
  closed: [],
};

/** What each step needs, shown under the transition button (spec §1 garde-fous). */
export const TRANSITION_HINT: Partial<Record<SinistreStatus, string>> = {
  documented: 'PV de police ou constat amiable + photos minimum (Paramètres → Sinistres).',
  quoted: 'Devis réparateur + coût estimé > 0.',
  under_repair: 'Le véhicule passe en Réparation.',
  repaired: 'Facture réparateur + coût final > 0.',
  invoiced_insurer: 'Responsable ≠ client et n° de dossier assureur renseigné.',
  closed: 'Flux financiers soldés (franchise, indemnité ou recouvrement).',
};

export const SEVERITY_FR: Record<SinistreSeverity, string> = {
  minor: 'Mineur',
  major: 'Majeur',
  total_loss: 'Perte totale',
};

export const SEVERITY_TONE: Record<SinistreSeverity, Tone> = {
  minor: 'default',
  major: 'warning',
  total_loss: 'danger',
};

export const RESPONSIBLE_FR: Record<ResponsibleParty, string> = {
  client: 'Client',
  third_party: 'Tiers',
  company: 'Agence',
  insurance: 'Assurance',
};

export const DECISION_FR: Record<InsurerDecision, string> = {
  pending: 'En attente',
  approved: 'Accepté',
  rejected: 'Refusé',
  partial: 'Partiel',
};

export const DOC_TYPE_FR: Record<SinistreDocType, string> = {
  photo: 'Photo',
  amicable_report: 'Constat amiable',
  police_report: 'PV de police',
  expert_report: "Rapport d'expert",
  repair_quote: 'Devis réparateur',
  repair_invoice: 'Facture réparateur',
  insurer_decision: 'Décision assureur',
  other: 'Autre',
};

export const PAYMENT_METHODS: { value: string; label: string }[] = [
  { value: 'bank_transfer', label: 'Virement' },
  { value: 'check', label: 'Chèque' },
  { value: 'cash', label: 'Espèces' },
  { value: 'card', label: 'Carte' },
  { value: 'compensation', label: 'Compensation' },
];

/** Montants en MAD, fr-MA, 2 décimales (spec §9.6). */
export function mad(n: number | null | undefined): string {
  if (n === null || n === undefined || Number.isNaN(n)) return '—';
  return `${n.toLocaleString('fr-MA', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} MAD`;
}
