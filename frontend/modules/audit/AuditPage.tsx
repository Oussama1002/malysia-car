import React, { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { auditApi, type AuditFilters, type AuditLogDto } from '@/services/auditApi';
import { getApiBase } from '@/services/apiClient';
import { DataTable } from '@/modules/shared/components/DataTable';
import { formatDate } from '@/modules/shared/formatters';

function formatDateTimeSec(iso: string | Date): string {
  const d = iso instanceof Date ? iso : new Date(iso);
  if (isNaN(d.getTime())) return String(iso);
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${formatDate(d)} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
}
import { DateField } from '@/modules/shared/components/DateField';

const MODULE_OPTIONS = [
  '',
  'auth',
  'admin',
  'customers',
  'kyc',
  'fleet',
  'contracts',
  'credit',
  'finance',
  'legal',
  'signature',
  'documents',
  'document_reader',
  'rentals',
  'gps',
  'used_cars',
  'mobile_ops',
  'notifications',
  'general',
  'system',
];

const MODULE_FR: Record<string, string> = {
  auth: 'Authentification',
  admin: 'Administration',
  customers: 'Clients',
  kyc: 'KYC',
  fleet: 'Flotte',
  contracts: 'Contrats',
  credit: 'Crédit',
  finance: 'Finance',
  legal: 'Juridique',
  signature: 'Signature',
  documents: 'Documents',
  document_reader: 'Lecture documents',
  rentals: 'Réservations',
  gps: 'GPS',
  used_cars: 'Véhicules occasion',
  // QA 2026-11-24 M9 — these two were stored but missing from the French map,
  // so the MODULE column showed raw snake_case like `mobile_ops`.
  mobile_ops: 'Opérations mobile',
  notifications: 'Notifications',
  general: 'Général',
  system: 'Système',
};

const ACTION_FR: Record<string, string> = {
  status_changed: 'Changement de statut',
  created: 'Création',
  updated: 'Modification',
  deleted: 'Suppression',
  approved: 'Approbation',
  rejected: 'Rejet',
  activated: 'Activation',
  terminated: 'Résiliation',
  login: 'Connexion',
  logout: 'Déconnexion',
  password_changed: 'Changement mot de passe',
  blacklist_added: 'Ajout liste noire',
  blacklist_removed: 'Retrait liste noire',
  document_uploaded: 'Document uploadé',
  document_extracted: 'Extraction OCR',
  vehicle_swap_requested: 'Demande changement véhicule',
  vehicle_swap_approved: 'Changement véhicule validé',
  vehicle_swap_approved_instant: 'Changement véhicule immédiat',
  reservation_deleted: 'Réservation supprimée',
  vehicle_swap_rejected: 'Changement véhicule refusé',
  critical_notification_created: 'Notification critique',
  pdf_generated: 'PDF généré',
  document_downloaded: 'Accès document',
  document_generated: 'Document généré',
  document_linked: 'Document lié',
  signature_requested: 'Signature demandée',
  signature_completed: 'Signature complétée',
  payment_received: 'Paiement reçu',
  payment_created: 'Paiement créé',
  schedule_generated: 'Échéancier généré',
};

const STATUS_FR: Record<string, string> = {
  draft: 'brouillon',
  reserved: 'réservé',
  confirmed: 'confirmé',
  pickup_scheduled: 'remise planifiée',
  handed_over: 'remis',
  active: 'en cours',
  extension_requested: 'prolongation demandée',
  return_scheduled: 'retour planifié',
  returned: 'retourné',
  inspection_pending: 'inspection en attente',
  damage_pending: 'dommages en attente',
  billing_pending: 'facturation en attente',
  closed: 'clôturé',
  cancelled: 'annulé',
  pending: 'en attente',
  pending_approval: 'en attente approbation',
  approved: 'approuvé',
  terminated: 'résilié',
  processing: 'en traitement',
  extracted: 'extrait',
  failed: 'échoué',
  validated: 'validé',
};

/** Translate an action_label that contains status transitions like "Statut reserved → cancelled" */
function translateActionLabel(label: string | null | undefined, action: string): string {
  if (!label) return ACTION_FR[action] ?? action;
  // Translate "Statut X → Y" patterns
  const m = label.match(/^Statut\s+(\w+)\s*[→→]\s*(\w+)$/i);
  if (m) {
    const from = STATUS_FR[m[1]] ?? m[1];
    const to = STATUS_FR[m[2]] ?? m[2];
    return `Statut ${from} → ${to}`;
  }
  // Backend parfois renvoie un libellé humanisé en anglais (ex. "Vehicle Swap
  // Approved Instant") qui n'est pas une clé d'ACTION_FR. On préfère la
  // traduction française de l'action brute si on la connaît, sinon on
  // retombe sur le libellé fourni.
  if (ACTION_FR[action]) return ACTION_FR[action];
  return ACTION_FR[label] ?? label;
}

const ENTITY_FR: Record<string, string> = {
  Contract: 'Contrat',
  Customer: 'Client',
  Vehicle: 'Véhicule',
  Invoice: 'Facture',
  Payment: 'Paiement',
  Reservation: 'Réservation',
  Mission: 'Mission',
  Expense: 'Dépense',
  Document: 'Document',
  CreditApplication: 'Demande crédit',
  LegalCase: 'Dossier juridique',
  ArrearsCase: 'Dossier impayé',
  Envelope: 'Enveloppe signature',
  AccountingEntry: 'Écriture comptable',
  VehicleRepair: 'Réparation',
  VehicleMaintenanceEvent: 'Maintenance',
  VehicleAccident: 'Accident',
  VehicleInsurancePolicy: 'Assurance',
  VehicleTechnicalInspection: 'Contrôle technique',
  SubRentalContract: 'Contrat sous-location',
  VehicleSwapRequest: 'Changement de véhicule',
  User: 'Utilisateur',
  Notification: 'Notification',
  // document sub-types
  pdf_generated: 'PDF généré',
  document_downloaded: 'Document téléchargé',
  entity_attachment: 'Pièce jointe',
  generated: 'Document généré',
  contract_pdf: 'PDF contrat',
  invoice_pdf: 'PDF facture',
  // lowercase short-aliases the morph map registers
  contract: 'Contrat',
  customer: 'Client',
  vehicle: 'Véhicule',
  invoice: 'Facture',
  payment: 'Paiement',
  reservation: 'Réservation',
  mission: 'Mission',
  user: 'Utilisateur',
  notification: 'Notification',
  website_lead: 'Demande site',
  kyc_case: 'Dossier KYC',
  credit_application: 'Demande crédit',
  arrears_case: 'Dossier impayé',
  signature_envelope: 'Enveloppe signature',
  mobile_login_request: 'Connexion mobile',
  company_settings: 'Paramètres',
};

function translateEntity(raw: string | null | undefined): string {
  if (!raw) return '—';
  const short = raw.includes('\\') ? raw.split('\\').pop()! : raw;
  return ENTITY_FR[short] ?? short;
}

const ENTITY_OPTIONS = [
  '',
  'contract',
  'customer',
  'vehicle',
  'invoice',
  'payment',
  'kyc',
  'credit_application',
  'legal_case',
  'arrears_case',
  'envelope',
  'accounting_entry',
  'document',
];

export const AuditPage: React.FC = () => {
  const apiReady = !!getApiBase();
  const [filters, setFilters] = useState<AuditFilters>({ per_page: 50 });
  const [exporting, setExporting] = useState(false);
  const [exportError, setExportError] = useState<string | null>(null);
  const [selected, setSelected] = useState<AuditLogDto | null>(null);

  const q = useQuery({
    queryKey: ['audit', filters],
    queryFn: () => auditApi.list(filters),
    enabled: apiReady,
  });

  if (!apiReady) {
    return (
      <div className="rounded-2xl border border-slate-200 bg-white p-6 text-sm text-slate-600">
        Backend non configuré. Renseignez <span className="font-mono">VITE_API_BASE</span> pour activer le journal d'audit.
      </div>
    );
  }

  const rows = q.data?.data ?? [];

  const handleExport = async () => {
    setExporting(true);
    setExportError(null);
    try {
      await auditApi.exportCsv(filters);
    } catch (e) {
      setExportError(e instanceof Error ? e.message : 'Échec export');
    } finally {
      setExporting(false);
    }
  };

  const setField = <K extends keyof AuditFilters>(k: K, v: AuditFilters[K]) =>
    setFilters((s) => ({ ...s, [k]: (v as AuditFilters[K]) || undefined }));

  return (
    <div className="space-y-6">
      <header className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="text-2xl font-black text-slate-900">Audit & traçabilité</h1>
        </div>
        <div className="flex flex-col items-end gap-1">
          <button
            type="button"
            onClick={handleExport}
            disabled={exporting}
            className="rounded-xl bg-slate-900 px-4 py-2 text-xs font-black text-white disabled:opacity-50"
          >
            {exporting ? 'Export…' : 'Exporter CSV'}
          </button>
          {exportError && <span className="text-[11px] text-rose-600">{exportError}</span>}
        </div>
      </header>

      <div className="grid grid-cols-1 gap-3 md:grid-cols-4">
        <input
          className="rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm font-semibold md:col-span-2"
          placeholder="Recherche libre (libellé ou type d'action)"
          value={filters.q ?? ''}
          onChange={(e) => setField('q', e.target.value)}
        />
        <select
          className="rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm font-semibold"
          value={filters.module ?? ''}
          onChange={(e) => setField('module', e.target.value)}
        >
          {MODULE_OPTIONS.map((m) => (
            <option key={m || 'all'} value={m}>
              {m ? m : 'Tous modules'}
            </option>
          ))}
        </select>
        <input
          className="rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm font-semibold"
          placeholder="Action (ex. updated)"
          value={filters.action ?? ''}
          onChange={(e) => setField('action', e.target.value)}
        />
        <select
          className="rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm font-semibold"
          value={filters.entity_type ?? ''}
          onChange={(e) => setField('entity_type', e.target.value)}
        >
          {ENTITY_OPTIONS.map((m) => (
            <option key={m || 'all'} value={m}>
              {m ? `Entité: ${m}` : 'Toutes entités'}
            </option>
          ))}
        </select>
        <input
          className="rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm font-semibold"
          placeholder="ID entité (UUID)"
          value={filters.entity_id ?? ''}
          onChange={(e) => setField('entity_id', e.target.value)}
        />
        <input
          className="rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm font-semibold"
          placeholder="Utilisateur (UUID)"
          value={filters.user_id ?? ''}
          onChange={(e) => setField('user_id', e.target.value)}
        />
        <DateField
          className="rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm font-semibold"
          value={filters.from ?? ''}
          onChange={(dfValue) => setField('from', dfValue)}
        />
        <DateField
          className="rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm font-semibold"
          value={filters.to ?? ''}
          onChange={(dfValue) => setField('to', dfValue)}
        />
      </div>

      <DataTable
        loading={q.isLoading}
        columns={[
          {
            key: 'm',
            header: 'Module',
            render: (r) => <span className="text-xs font-semibold">{MODULE_FR[r.module] ?? r.module}</span>,
          },
          {
            key: 'a',
            header: 'Action',
            render: (r) => (
              <span className="font-semibold">{translateActionLabel(r.action_label, r.action)}</span>
            ),
          },
          {
            key: 'actor',
            header: 'Acteur',
            render: (r) => r.actor_email ?? r.user_id ?? '—',
          },
          {
            key: 'ip',
            header: 'IP',
            render: (r) => (
              <span className="font-mono text-xs text-slate-500">{r.ip_address ?? '—'}</span>
            ),
          },
          { key: 't', header: 'Date', render: (r) => formatDate(r.occurred_at) },
          {
            key: 'open',
            header: '',
            render: (r) => (
              <button
                type="button"
                onClick={() => setSelected(r)}
                className="text-xs font-bold text-indigo-600"
              >
                Diff →
              </button>
            ),
          },
        ]}
        rows={rows}
        rowKey={(r) => r.id}
        onRowClick={(r) => setSelected(r)}
        emptyTitle="Aucun log"
      />

      {selected && <DiffDrawer log={selected} onClose={() => setSelected(null)} />}
    </div>
  );
};

const DIFF_FIELD_FR: Record<string, string> = {
  old_vehicle_id: 'Ancien véhicule',
  new_vehicle_id: 'Nouveau véhicule',
  vehicle_id: 'Véhicule',
  customer_id: 'Client',
  contract_id: 'Contrat',
  reservation_id: 'Réservation',
  status: 'Statut',
  reason: 'Motif',
  requested_by: 'Demandé par',
  resolved_by: 'Résolu par',
  requested_at: 'Demandé le',
  resolved_at: 'Résolu le',
  financial_action: 'Action financière',
  note: 'Note',
  base_amount: 'Montant de base',
  monthly_payment: 'Mensualité',
  start_date: 'Date de début',
  end_date: 'Date de fin',
  duration_months: 'Durée (mois)',
  payment_method: 'Mode de paiement',
  target_user: 'Utilisateur',
  target_user_id: 'Utilisateur',
  target_email: 'E-mail',
  target_role: 'Rôle',
  device_name: 'Appareil',
  ip_address: 'Adresse IP',
  user_agent: 'Navigateur / client',
  expires_at: 'Expire le',
  decided_at: 'Décidé le',
  // Identité utilisateur
  first_name: 'Prénom',
  last_name: 'Nom',
  email: 'E-mail',
  phone: 'Téléphone',
  locale: 'Langue',
  avatar_path: 'Avatar',
  avatar: 'Avatar',
  employee_code: 'Code employé',
  timezone: 'Fuseau horaire',
  branch_id: 'Agence',
  last_login_at: 'Dernière connexion',
  // Plage de connexion
  login_window_start: 'Début plage connexion',
  login_window_end: 'Fin plage connexion',
  // Divers
  description: 'Description',
  code: 'Code',
  name: 'Nom',
  active: 'Actif',
  is_active: 'Actif',
  company_id: 'Société',
  role_ids: 'Rôles',
  branch_ids: 'Agences',
  // Notifications & outbound
  channels: 'Canaux',
  category: 'Catégorie',
  module: 'Module',
  priority: 'Priorité',
  template: 'Modèle',
  template_id: 'Modèle',
  subject: 'Objet',
  title: 'Titre',
  body: 'Contenu',
  recipient: 'Destinataire',
  recipient_email: 'Destinataire e-mail',
  recipient_phone: 'Destinataire téléphone',
  recipient_user_id: 'Destinataire',
  sent_at: 'Envoyé le',
  scheduled_at: 'Planifié le',
  delivered_at: 'Livré le',
  read_at: 'Lu le',
  // Finance
  amount: 'Montant',
  payment_type: 'Type de paiement',
  deposit_amount: "Franchise d'assurance",
  deposit_type: 'Type de franchise',
  invoice_id: 'Facture',
  payment_id: 'Paiement',
  due_date: "Date d'échéance",
  issue_date: 'Date d\'émission',
  paid_at: 'Payé le',
  // Flotte / rentals
  pickup_at: 'Prise en charge',
  return_at: 'Restitution',
  mileage_out: 'Kilométrage départ',
  mileage_in: 'Kilométrage retour',
  fuel_level_out: 'Carburant départ',
  fuel_level_in: 'Carburant retour',
  registration_number: 'Immatriculation',
  notes: 'Notes',
  internal_notes: 'Notes internes',
  cancellation_reason: "Motif d'annulation",
  source: 'Origine',
};

/** Codes catégorie des notifications (ex. invoice.overdue → Facture en retard). */
const CATEGORY_FR: Record<string, string> = {
  'kyc.pending_validation': 'KYC – validation en attente',
  'kyc.document_uploaded': 'KYC – document téléversé',
  'kyc.document_verified': 'KYC – document vérifié',
  'kyc.document_rejected': 'KYC – document rejeté',
  'kyc.approved': 'KYC – approuvé',
  'kyc.rejected': 'KYC – rejeté',
  'contract.pending_approval': 'Contrat – en attente d\'approbation',
  'contract.approved': 'Contrat – approuvé',
  'contract.activated': 'Contrat – activé',
  'contract.terminated': 'Contrat – résilié',
  'invoice.overdue': 'Facture en retard',
  'payment.received': 'Paiement reçu',
  'arrears.detected': 'Impayé détecté',
  'arrears.escalated': 'Impayé escaladé',
  'gps.alert': 'Alerte GPS',
  'gps.unknown_device': 'GPS – appareil inconnu',
  'fleet.accident_declared': 'Accident déclaré',
  'signature.sent': 'Signature envoyée',
  'signature.voided': 'Signature annulée',
  'signature.signed': 'Signature signée',
  'signature.declined': 'Signature refusée',
};

/** Canaux d'envoi stockés en anglais. */
const CHANNEL_FR: Record<string, string> = {
  in_app: 'In-app',
  email: 'E-mail',
  sms: 'SMS',
  push: 'Push',
  whatsapp: 'WhatsApp',
};
const UUID_PATTERN = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
function translateScalar(key: string, raw: unknown): string {
  if (raw === null || raw === undefined || raw === '') return '—';
  if (typeof raw === 'boolean') return raw ? 'Oui' : 'Non';
  const s = String(raw);
  if (UUID_PATTERN.test(s)) {
    const k = key.toLowerCase();
    const prefix = k.includes('vehicle') ? 'VHL' : k.includes('customer') ? 'CLT' : k.includes('contract') ? 'CTR' : k.includes('reservation') ? 'RSV' : k.includes('user') ? 'USR' : 'ID';
    return `${prefix}-${s.replace(/-/g, '').slice(0, 8).toUpperCase()}`;
  }
  const k = key.toLowerCase();
  if (k === 'category' && CATEGORY_FR[s]) return CATEGORY_FR[s];
  if ((k === 'channels' || k === 'channel') && CHANNEL_FR[s]) return CHANNEL_FR[s];
  if (STATUS_FR[s]) return STATUS_FR[s];
  return s;
}
function formatDiffValue(key: string, val: unknown): string {
  if (val === null || val === undefined) return '—';
  if (Array.isArray(val)) {
    if (val.length === 0) return '—';
    return val.map((item) => translateScalar(key, item)).join(', ');
  }
  if (typeof val === 'object') {
    // Un objet JSON brut n'a pas de sens pour l'agent : on l'évite.
    try {
      return JSON.stringify(val);
    } catch {
      return String(val);
    }
  }
  return translateScalar(key, val);
}
function formatDiffData(data: Record<string, unknown>): React.ReactNode {
  const entries = Object.entries(data).filter(([k]) => !['id', 'company_id', 'created_at', 'updated_at', 'deleted_at'].includes(k));
  if (entries.length === 0) return '—';
  return (
    <table className="w-full text-[11px]">
      <tbody>
        {entries.map(([k, v]) => (
          <tr key={k} className="border-b border-slate-100 last:border-0">
            <td className="py-1 pr-2 font-semibold text-slate-600 whitespace-nowrap">{DIFF_FIELD_FR[k] ?? k.replace(/_/g, ' ')}</td>
            <td className="py-1 font-mono text-slate-800">{formatDiffValue(k, v)}</td>
          </tr>
        ))}
      </tbody>
    </table>
  );
}

const DiffDrawer: React.FC<{ log: AuditLogDto; onClose: () => void }> = ({ log, onClose }) => {
  return (
    <div className="fixed inset-0 z-50 flex">
      <div className="flex-1 bg-slate-900/40" onClick={onClose} />
      <aside className="w-full max-w-2xl overflow-auto bg-white p-6 shadow-2xl">
        <div className="flex items-start justify-between">
          <div>
            <h2 className="text-lg font-black">{translateActionLabel(log.action_label, log.action)}</h2>
            <div className="text-xs text-slate-500">
              {MODULE_FR[log.module] ?? log.module} · {translateEntity(log.entity_type)} ·{' '}
              {log.actor_email ?? log.user_id ?? '—'} · {formatDateTimeSec(log.occurred_at)}
            </div>
          </div>
          <button onClick={onClose} className="text-slate-400 hover:text-slate-700">
            ✕
          </button>
        </div>

        <div className="mt-6 grid grid-cols-1 gap-4 md:grid-cols-2">
          <div>
            <div className="mb-1 text-xs font-black uppercase text-slate-500">Avant</div>
            <div className="overflow-auto rounded-xl bg-slate-50 p-3 text-[11px]">
              {log.before_data ? formatDiffData(log.before_data as Record<string, unknown>) : '—'}
            </div>
          </div>
          <div>
            <div className="mb-1 text-xs font-black uppercase text-slate-500">Après</div>
            <div className="overflow-auto rounded-xl bg-slate-50 p-3 text-[11px]">
              {log.after_data ? formatDiffData(log.after_data as Record<string, unknown>) : '—'}
            </div>
          </div>
        </div>
      </aside>
    </div>
  );
};
