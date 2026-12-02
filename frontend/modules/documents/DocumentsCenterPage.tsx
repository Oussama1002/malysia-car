import React, { useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Link, useSearchParams } from 'react-router-dom';
import { documentCenterApi, type DocumentCenterItem } from '@/services/documentCenterApi';
import { EmptyState } from '@/modules/shared/components/EmptyState';
import { formatDate } from '@/modules/shared/formatters';
import { DateField } from '@/modules/shared/components/DateField';

/**
 * Centre documentaire v2 — hub par module.
 *
 * Sans query string : tuile par module (Clients, Véhicules, Contrats,
 * Réservations, Missions, Factures, Accidents, KYC, Autres) montrant
 * le nombre total et le nombre de documents qui expirent sous 30j.
 *
 * Avec ?module=<key> : vue focalisée sur UN module, avec filtres et
 * liste, exactement comme avant mais filtrée en dur sur `entity_type`.
 */

type ModuleKey =
  | 'customer'
  | 'vehicle'
  | 'contract'
  | 'reservation'
  | 'mission'
  | 'invoice'
  | 'accident'
  | 'kyc_case'
  | 'other';

type ModuleMeta = {
  key: ModuleKey;
  entityTypes: string[]; // what to filter the API on (first entry used)
  label: string;
  hint: string;
  color: string;
  icon: React.ReactNode;
};

const MODULES: ModuleMeta[] = [
  {
    key: 'customer',
    entityTypes: ['customer'],
    label: 'Clients',
    hint: 'CIN, permis, justificatifs KYC',
    color: 'emerald',
    icon: (
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="h-6 w-6">
        <path strokeLinecap="round" strokeLinejoin="round" d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2" />
        <circle cx="9" cy="7" r="4" />
      </svg>
    ),
  },
  {
    key: 'vehicle',
    entityTypes: ['vehicle'],
    label: 'Véhicules',
    hint: 'Carte grise, assurance, vignette, visite',
    color: 'amber',
    icon: (
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="h-6 w-6">
        <path strokeLinecap="round" strokeLinejoin="round" d="M4 14v4h3m13-4v4h-3M4 14l1.8-5.2A2 2 0 0 1 7.7 7.4h8.6a2 2 0 0 1 1.9 1.4L20 14M4 14h16" />
      </svg>
    ),
  },
  {
    key: 'contract',
    entityTypes: ['contract'],
    label: 'Contrats',
    hint: 'Contrats signés, avenants, PV',
    color: 'indigo',
    icon: (
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="h-6 w-6">
        <path strokeLinecap="round" strokeLinejoin="round" d="M9 12h6m-6 4h6M7 4h7l5 5v11a2 2 0 01-2 2H7a2 2 0 01-2-2V6a2 2 0 012-2z" />
      </svg>
    ),
  },
  {
    key: 'reservation',
    entityTypes: ['reservation'],
    label: 'Réservations',
    hint: 'Bons de commande, pièces jointes',
    color: 'violet',
    icon: (
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="h-6 w-6">
        <rect x="3" y="4" width="18" height="18" rx="2" />
        <path strokeLinecap="round" strokeLinejoin="round" d="M16 2v4M8 2v4M3 10h18" />
      </svg>
    ),
  },
  {
    key: 'mission',
    entityTypes: ['mission'],
    label: 'Missions',
    hint: 'Check-lists, photos, signatures',
    color: 'rose',
    icon: (
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="h-6 w-6">
        <path strokeLinecap="round" strokeLinejoin="round" d="M12 2a7 7 0 017 7c0 5-7 13-7 13S5 14 5 9a7 7 0 017-7z" />
        <circle cx="12" cy="9" r="2.5" />
      </svg>
    ),
  },
  {
    key: 'invoice',
    entityTypes: ['invoice'],
    label: 'Factures',
    hint: 'Factures émises, reçus',
    color: 'sky',
    icon: (
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="h-6 w-6">
        <path strokeLinecap="round" strokeLinejoin="round" d="M19 21l-7-3-7 3V5a2 2 0 012-2h10a2 2 0 012 2z" />
      </svg>
    ),
  },
  {
    key: 'accident',
    entityTypes: ['accident'],
    label: 'Accidents',
    hint: 'Constats, photos sinistres',
    color: 'rose',
    icon: (
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="h-6 w-6">
        <path strokeLinecap="round" strokeLinejoin="round" d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" />
      </svg>
    ),
  },
  {
    key: 'kyc_case',
    entityTypes: ['kyc_case'],
    label: 'KYC',
    hint: 'Dossiers de conformité',
    color: 'cyan',
    icon: (
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="h-6 w-6">
        <path strokeLinecap="round" strokeLinejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
      </svg>
    ),
  },
];

const TONE_CLASSES: Record<string, { bg: string; text: string; hover: string; badge: string }> = {
  indigo:  { bg: 'bg-indigo-50',  text: 'text-indigo-600',  hover: 'group-hover:bg-indigo-100',  badge: 'bg-indigo-100 text-indigo-700' },
  amber:   { bg: 'bg-amber-50',   text: 'text-amber-700',   hover: 'group-hover:bg-amber-100',   badge: 'bg-amber-100 text-amber-800' },
  violet:  { bg: 'bg-violet-50',  text: 'text-violet-700',  hover: 'group-hover:bg-violet-100',  badge: 'bg-violet-100 text-violet-800' },
  emerald: { bg: 'bg-emerald-50', text: 'text-emerald-700', hover: 'group-hover:bg-emerald-100', badge: 'bg-emerald-100 text-emerald-800' },
  rose:    { bg: 'bg-rose-50',    text: 'text-rose-700',    hover: 'group-hover:bg-rose-100',    badge: 'bg-rose-100 text-rose-800' },
  sky:     { bg: 'bg-sky-50',     text: 'text-sky-700',     hover: 'group-hover:bg-sky-100',     badge: 'bg-sky-100 text-sky-800' },
  cyan:    { bg: 'bg-cyan-50',    text: 'text-cyan-700',    hover: 'group-hover:bg-cyan-100',    badge: 'bg-cyan-100 text-cyan-800' },
  slate:   { bg: 'bg-slate-50',   text: 'text-slate-700',   hover: 'group-hover:bg-slate-100',   badge: 'bg-slate-100 text-slate-700' },
};

export const DocumentsCenterPage: React.FC = () => {
  const [params] = useSearchParams();
  const moduleKey = (params.get('module') ?? '') as ModuleKey | '';
  const current = MODULES.find((m) => m.key === moduleKey) ?? null;
  if (current) return <ModuleView meta={current} />;
  return <HubView />;
};

// ---------------------------------------------------------------------------
// Hub — grid of tiles
// ---------------------------------------------------------------------------

const HubView: React.FC = () => {
  const listQ = useQuery({
    queryKey: ['documents-center', 'all'],
    queryFn: () => documentCenterApi.list({ per_page: 500 }),
  });
  const expiringQ = useQuery({
    queryKey: ['documents-expiring'],
    queryFn: () => documentCenterApi.expiring(30),
  });

  const all = listQ.data?.data ?? [];
  const expiring = expiringQ.data?.data?.items ?? [];

  const bucket = useMemo(() => {
    const totals: Record<string, number> = {};
    const expCounts: Record<string, number> = {};
    for (const d of all) {
      const k = d.entityType || 'other';
      totals[k] = (totals[k] ?? 0) + 1;
    }
    for (const d of expiring) {
      const k = d.entityType || 'other';
      expCounts[k] = (expCounts[k] ?? 0) + 1;
    }
    return { totals, expCounts, totalAll: all.length, totalExpiring: expiring.length };
  }, [all, expiring]);

  return (
    <div className="space-y-6">
      <header className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-black text-slate-900">Centre documentaire</h1>
          <p className="mt-1 max-w-xl text-sm text-slate-500">
            Chaque module a sa propre bibliothèque de documents. Ouvrez une tuile
            pour parcourir les fichiers d'une seule entité à la fois.
          </p>
        </div>
        <Link
          to="/documents/reader"
          className="inline-flex items-center gap-2 rounded-xl bg-indigo-600 px-4 py-2.5 text-[13px] font-bold text-white shadow-sm transition hover:bg-indigo-700"
        >
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="h-4 w-4">
            <path strokeLinecap="round" strokeLinejoin="round" d="M4 8V6a2 2 0 0 1 2-2h2M4 16v2a2 2 0 0 0 2 2h2m8-16h2a2 2 0 0 1 2 2v2m0 8v2a2 2 0 0 1-2 2h-2M9 12h6" />
          </svg>
          Softnovation Document Reader
        </Link>
      </header>

      <section className="grid grid-cols-1 gap-3 sm:grid-cols-3 lg:grid-cols-5">
        <StatCard label="Total documents" value={listQ.isLoading ? '…' : bucket.totalAll} />
        <StatCard
          label="Expirent < 30j"
          value={expiringQ.isLoading ? '…' : bucket.totalExpiring}
          tone="amber"
        />
      </section>

      <section>
        <h2 className="mb-3 text-[11px] font-black uppercase tracking-widest text-slate-500">Par module</h2>
        <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
          {MODULES.map((m) => (
            <ModuleCard
              key={m.key}
              meta={m}
              total={bucket.totals[m.entityTypes[0]] ?? 0}
              expiring={bucket.expCounts[m.entityTypes[0]] ?? 0}
            />
          ))}
        </div>
      </section>
    </div>
  );
};

const ModuleCard: React.FC<{ meta: ModuleMeta; total: number; expiring: number }> = ({ meta, total, expiring }) => {
  const t = TONE_CLASSES[meta.color] ?? TONE_CLASSES.slate;
  return (
    <Link
      to={`/documents?module=${meta.key}`}
      className="group flex items-start gap-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm transition hover:border-indigo-300 hover:shadow-md"
    >
      <div className={`flex h-11 w-11 shrink-0 items-center justify-center rounded-xl transition-colors ${t.bg} ${t.text} ${t.hover}`}>
        {meta.icon}
      </div>
      <div className="min-w-0 flex-1">
        <div className="flex items-center gap-2">
          <span className="text-[15px] font-black text-slate-900 transition-colors group-hover:text-indigo-700">{meta.label}</span>
          <span className="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-bold text-slate-700">{total}</span>
          {expiring > 0 && (
            <span className="rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-bold text-amber-800">
              ⏳ {expiring}
            </span>
          )}
        </div>
        <div className="mt-0.5 text-sm text-slate-500">{meta.hint}</div>
      </div>
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="mt-1 h-4 w-4 shrink-0 text-slate-300 transition-colors group-hover:text-indigo-400">
        <path strokeLinecap="round" strokeLinejoin="round" d="M9 18l6-6-6-6" />
      </svg>
    </Link>
  );
};

const StatCard: React.FC<{ label: string; value: React.ReactNode; tone?: 'amber' }> = ({ label, value, tone }) => {
  const toneCls = tone === 'amber'
    ? 'border-amber-200 bg-amber-50 text-amber-900'
    : 'border-slate-200 bg-white text-slate-900';
  return (
    <div className={`rounded-2xl border px-4 py-3 shadow-sm ${toneCls}`}>
      <div className="text-[11px] font-black uppercase tracking-widest opacity-70">{label}</div>
      <div className="mt-1 text-2xl font-black">{value}</div>
    </div>
  );
};

// ---------------------------------------------------------------------------
// Module view — filtered list for one entity type
// ---------------------------------------------------------------------------

const EXPIRY_OPTIONS = ['', 'expired', 'expiring_30', 'missing_expiry', 'ok'];

const ModuleView: React.FC<{ meta: ModuleMeta }> = ({ meta }) => {
  const [category, setCategory] = useState('');
  const [expiryStatus, setExpiryStatus] = useState('');
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');

  const filters = useMemo(
    () => ({
      entity_type: meta.entityTypes[0],
      category: category || undefined,
      expiry_status: expiryStatus || undefined,
      date_from: dateFrom || undefined,
      date_to: dateTo || undefined,
      per_page: 200,
    }),
    [meta.entityTypes, category, expiryStatus, dateFrom, dateTo],
  );

  const listQ = useQuery({
    queryKey: ['documents-center', meta.key, filters],
    queryFn: () => documentCenterApi.list(filters),
  });
  const rows = listQ.data?.data ?? [];

  const expiringCount = rows.filter((d) => {
    if (!d.expiryDate) return false;
    const exp = new Date(d.expiryDate).getTime();
    return exp - Date.now() < 30 * 24 * 60 * 60 * 1000;
  }).length;

  return (
    <div className="space-y-5">
      <header>
        <Link to="/documents" className="text-xs font-bold text-indigo-600">← Centre documentaire</Link>
        <div className="mt-2 flex flex-wrap items-start justify-between gap-3">
          <div>
            <h1 className="text-2xl font-black text-slate-900">Documents · {meta.label}</h1>
            <p className="mt-1 max-w-xl text-sm text-slate-500">{meta.hint}</p>
          </div>
          <div className="flex items-center gap-2">
            <span className="rounded-full bg-slate-100 px-3 py-1 text-xs font-bold text-slate-700">{rows.length} élément(s)</span>
            {expiringCount > 0 && (
              <span className="rounded-full bg-amber-100 px-3 py-1 text-xs font-bold text-amber-800">⏳ {expiringCount} expire bientôt</span>
            )}
          </div>
        </div>
      </header>

      <section className="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
        <div className="mb-3 text-xs font-black uppercase tracking-wider text-slate-500">Filtres</div>
        <div className="grid grid-cols-1 gap-3 md:grid-cols-2 lg:grid-cols-4">
          <TextFilter label="Catégorie" value={category} onChange={setCategory} placeholder="ex: assurance" />
          <SelectFilter label="Statut expiration" value={expiryStatus} onChange={setExpiryStatus} options={EXPIRY_OPTIONS} />
          <DateFilter label="Date début" value={dateFrom} onChange={setDateFrom} />
          <DateFilter label="Date fin" value={dateTo} onChange={setDateTo} />
        </div>
      </section>

      <section className="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
        {listQ.isLoading ? (
          <p className="text-sm text-slate-500">Chargement…</p>
        ) : rows.length === 0 ? (
          <EmptyState title="Aucun document" description={`Aucun fichier attaché aux ${meta.label.toLowerCase()} avec ces filtres.`} />
        ) : (
          <div className="space-y-2">
            {rows.map((d) => (
              <DocumentLine key={d.id} doc={d} />
            ))}
          </div>
        )}
      </section>
    </div>
  );
};

// ---------------------------------------------------------------------------
// Shared pieces
// ---------------------------------------------------------------------------

/** Entities that get a 'Détail' link in the Centre documentaire. Clients
 *  and KYC are intentionally omitted — their documents already carry the
 *  owner's name in the title. */
const DETAIL_ENTITIES = new Set([
  'contract', 'reservation', 'mission', 'invoice', 'accident', 'vehicle',
]);

const DocumentLine: React.FC<{ doc: DocumentCenterItem }> = ({ doc }) => {
  const [downloadError, setDownloadError] = useState<string | null>(null);
  const [opening, setOpening] = useState(false);

  const titled = enrichTitle(doc);
  const showDetail = !!doc.entityType && !!doc.entityId && DETAIL_ENTITIES.has(doc.entityType);

  const open = async () => {
    setDownloadError(null);
    setOpening(true);
    try {
      await documentCenterApi.openInNewTab(doc.id);
    } catch (e) {
      setDownloadError(e instanceof Error ? e.message : 'Téléchargement impossible.');
    } finally {
      setOpening(false);
    }
  };

  return (
    <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 px-3 py-2">
      <div className="min-w-0 flex-1">
        <div className="text-sm font-semibold text-slate-900">{titled}</div>
        <div className="text-xs text-slate-500">
          {categoryFr(doc.category)} · {sourceFr(doc.source)}
        </div>
        {downloadError && (
          <div className="mt-1 text-xs font-bold text-rose-700">{downloadError}</div>
        )}
      </div>
      <div className="flex items-center gap-2 text-xs">
        {doc.expiryDate && <span className="rounded-full bg-slate-100 px-2 py-0.5 font-bold text-slate-700">Expire: {formatDate(doc.expiryDate)}</span>}
        <button
          type="button"
          onClick={open}
          disabled={opening}
          className="font-bold text-indigo-600 hover:underline disabled:opacity-50"
        >
          {opening ? 'Ouverture…' : 'Ouvrir'}
        </button>
        {showDetail && (
          <Link
            className="font-bold text-slate-600 hover:underline"
            to={entityLink(doc.entityType!, doc.entityId!)}
          >
            Détail
          </Link>
        )}
      </div>
    </div>
  );
};

/** Pour un permis / une CIN / une assurance côté client, ajoute « de <nom> »
 *  au titre, comme demandé. Sinon on garde le titre tel quel. */
function enrichTitle(doc: DocumentCenterItem): string {
  const raw = doc.title && doc.title.trim() !== '' ? doc.title : categoryFr(doc.category);
  const name = (doc.entityName ?? '').trim();
  if (!name) return raw;
  // Pour les personnes (client / KYC), on injecte « de <Nom> » dans le titre.
  if (doc.entityType === 'customer' || doc.entityType === 'kyc_case') {
    const catLabel = categoryFr(doc.category);
    // Si la catégorie est connue et le titre n'est qu'un numéro / libellé
    // brut, on reconstruit « <Catégorie> de <Nom> ».
    const base = catLabel && catLabel !== '—' ? catLabel : raw;
    return `${base} de ${name}`;
  }
  return raw;
}

function entityLink(entityType: string, entityId: string): string {
  if (entityType === 'vehicle') return `/fleet/${entityId}`;
  if (entityType === 'customer') return `/customers/${entityId}`;
  if (entityType === 'contract') return `/contracts/${entityId}`;
  if (entityType === 'mission') return '/missions';
  if (entityType === 'reservation') return `/reservations/${entityId}`;
  if (entityType === 'invoice') return `/finance/invoices/${entityId}`;
  return '/dashboard';
}

/** French labels for document categories, aligned with EntityDocuments. */
const CATEGORY_FR: Record<string, string> = {
  cin: 'CIN',
  passport: 'Passeport',
  driving_license: 'Permis de conduire',
  vehicle_registration: 'Carte grise',
  rental_contract: 'Contrat de location',
  proof_of_address: 'Justificatif de domicile',
  payslip: 'Fiche de paie',
  identity_document: "Pièce d'identité",
  insurance: 'Assurance',
  general: 'Document',
  // Catégories côté véhicule / contrat
  technical_inspection: 'Visite technique',
  vignette: 'Vignette',
  carte_grise: 'Carte grise',
  tax_sticker: 'Vignette',
  rib: 'RIB',
  income_proof: 'Justificatif de revenus',
  address_proof: 'Justificatif de domicile',
  financial_statements: 'Bilans financiers',
  rc_cert: 'Attestation RC',
  ice_cert: 'Attestation ICE',
  cnss_cert: 'Attestation CNSS',
  invoice: 'Facture',
  receipt: 'Reçu',
  contract_pdf: 'Contrat (PDF)',
  invoice_pdf: 'Facture (PDF)',
  accident_report: 'Constat d\'accident',
};
function categoryFr(code: string | null | undefined): string {
  if (!code) return '—';
  return CATEGORY_FR[code] ?? code.replace(/_/g, ' ');
}
function sourceFr(code: string | null | undefined): string {
  switch ((code ?? '').toLowerCase()) {
    case 'upload':
      return 'Téléversé';
    case 'generated':
      return 'Généré';
    case '':
    case null:
    case undefined:
      return '—';
    default:
      return String(code);
  }
}

const SelectFilter: React.FC<{ label: string; value: string; onChange: (v: string) => void; options: string[] }> = ({ label, value, onChange, options }) => (
  <label className="text-xs font-bold text-slate-600">
    <span className="mb-1 block">{label}</span>
    <select className="w-full rounded-lg border border-slate-300 px-2 py-1.5 text-sm" value={value} onChange={(e) => onChange(e.target.value)}>
      {options.map((o) => (
        <option key={o || 'all'} value={o}>
          {o || 'Tous'}
        </option>
      ))}
    </select>
  </label>
);

const TextFilter: React.FC<{ label: string; value: string; onChange: (v: string) => void; placeholder?: string }> = ({ label, value, onChange, placeholder }) => (
  <label className="text-xs font-bold text-slate-600">
    <span className="mb-1 block">{label}</span>
    <input className="w-full rounded-lg border border-slate-300 px-2 py-1.5 text-sm" value={value} placeholder={placeholder} onChange={(e) => onChange(e.target.value)} />
  </label>
);

const DateFilter: React.FC<{ label: string; value: string; onChange: (v: string) => void }> = ({ label, value, onChange }) => (
  <label className="text-xs font-bold text-slate-600">
    <span className="mb-1 block">{label}</span>
    <DateField className="w-full rounded-lg border border-slate-300 px-2 py-1.5 text-sm" value={value} onChange={(dfValue) => onChange(dfValue)} />
  </label>
);
