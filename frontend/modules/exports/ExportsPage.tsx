import React, { useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { DataTable, type Column } from '@/modules/shared/components/DataTable';
import { DateField } from '@/modules/shared/components/DateField';
import { formatDate } from '@/modules/shared/formatters';
import { useAuthSession } from '@/modules/auth/AuthContext';
import { canAccessModule, type ModuleKey } from '@/domain/appRole';
import { ApiError } from '@/services/apiClient';
import { downloadExcel, exportApi } from '@/services/exportApi';
import {
  sinistreReportsApi,
  type SinistreDriverReportRow,
  type SinistreReportRow,
  type SinistreVehicleReportRow,
} from '@/services/sinistresApi';
import { RESPONSIBLE_FR, SEVERITY_FR, STATUS_FR, mad } from '@/modules/sinistres/sinistreLabels';

/**
 * Exports (spec sinistres §4.4 + slice 8) : rapports sinistres (mensuel PDF /
 * CSV, sinistralité par véhicule, par conducteur) et raccourcis vers les
 * exports Excel existants des autres modules.
 */

const errMsg = (e: unknown, fallback: string) => (e instanceof ApiError ? e.message : e instanceof Error ? e.message : fallback);
const iso = (d: Date) => d.toISOString().slice(0, 10);

/** Les 24 derniers mois, du plus récent au plus ancien : [YYYY-MM, libellé]. */
function lastMonths(n = 24): [string, string][] {
  const out: [string, string][] = [];
  const now = new Date();
  for (let i = 0; i < n; i++) {
    const d = new Date(now.getFullYear(), now.getMonth() - i, 1);
    const value = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
    const label = d.toLocaleDateString('fr-FR', { month: 'long', year: 'numeric' });
    out.push([value, label.charAt(0).toUpperCase() + label.slice(1)]);
  }
  return out;
}

const btn = 'rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-bold text-slate-700 shadow-sm hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50';
const primaryBtn = 'rounded-xl bg-indigo-600 px-3 py-2 text-xs font-bold text-white shadow-sm hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-50';

const Section: React.FC<{ title: string; subtitle?: string; actions?: React.ReactNode; children: React.ReactNode }> = ({ title, subtitle, actions, children }) => (
  <section className="space-y-3 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
    <div className="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h2 className="text-base font-black text-slate-900">{title}</h2>
        {subtitle && <p className="text-xs text-slate-500">{subtitle}</p>}
      </div>
      {actions}
    </div>
    {children}
  </section>
);

const Kpi: React.FC<{ label: string; value: string }> = ({ label, value }) => (
  <div className="rounded-xl bg-slate-50 px-4 py-3">
    <div className="text-[10px] font-black uppercase tracking-wider text-slate-500">{label}</div>
    <div className="mt-0.5 text-lg font-black text-slate-900">{value}</div>
  </div>
);

/** Bouton de téléchargement avec état « en cours » et message d'erreur. */
const DownloadButton: React.FC<{ label: string; run: () => Promise<void>; primary?: boolean }> = ({ label, run, primary }) => {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  return (
    <span className="inline-flex flex-col items-start gap-1">
      <button
        type="button"
        className={primary ? primaryBtn : btn}
        disabled={busy}
        onClick={async () => {
          setBusy(true);
          setError(null);
          try {
            await run();
          } catch (e) {
            setError(errMsg(e, 'Téléchargement impossible.'));
          } finally {
            setBusy(false);
          }
        }}
      >
        {busy ? 'Préparation…' : label}
      </button>
      {error && <span className="text-[11px] font-semibold text-rose-700">{error}</span>}
    </span>
  );
};

const recovered = (r: { deductible: number; reimbursement: number; recovery_ht: number }) => r.deductible + r.reimbursement + r.recovery_ht;

/* ── Rapport mensuel ─────────────────────────────────────────────────── */

const MonthlySection: React.FC = () => {
  const months = useMemo(() => lastMonths(), []);
  const [month, setMonth] = useState(months[1]?.[0] ?? months[0][0]);
  const q = useQuery({
    queryKey: ['sinistre-reports', 'monthly', month],
    queryFn: async () => (await sinistreReportsApi.monthly(month)).data,
  });
  const r = q.data;

  const columns: Column<SinistreReportRow>[] = [
    { key: 'date', header: 'Date', render: (x) => formatDate(x.accident_date) },
    { key: 'ref', header: 'Réf.', render: (x) => x.reference },
    { key: 'veh', header: 'Véhicule', render: (x) => x.registration ?? '—' },
    { key: 'cust', header: 'Client', render: (x) => x.customer ?? '—' },
    { key: 'sev', header: 'Gravité', render: (x) => SEVERITY_FR[x.severity] ?? x.severity },
    { key: 'resp', header: 'Resp.', render: (x) => (x.responsible_party ? RESPONSIBLE_FR[x.responsible_party] : '—') },
    { key: 'status', header: 'Statut', render: (x) => STATUS_FR[x.status] ?? x.status },
    { key: 'final', header: 'Coût final', className: 'text-right', render: (x) => mad(x.final) },
    { key: 'net', header: 'Coût net', className: 'text-right', render: (x) => mad(x.net_cost) },
  ];

  return (
    <Section
      title="Rapport mensuel des sinistres"
      subtitle="Sinistres survenus dans le mois, avec le coût final, ce qui a été récupéré et le coût net pour l'agence."
      actions={
        <div className="flex flex-wrap items-start gap-2">
          <select
            value={month}
            onChange={(e) => setMonth(e.target.value)}
            className="rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-bold text-slate-700"
          >
            {months.map(([v, l]) => (
              <option key={v} value={v}>{l}</option>
            ))}
          </select>
          <DownloadButton primary label="PDF" run={() => downloadExcel('/v1/reports/sinistres/monthly', { month, format: 'pdf' }, `rapport-sinistres-${month}.pdf`)} />
          <DownloadButton label="CSV" run={() => downloadExcel('/v1/reports/sinistres/monthly', { month, format: 'csv' }, `sinistres-${month}.csv`)} />
        </div>
      }
    >
      {q.isError && <p className="text-sm font-semibold text-rose-700">{errMsg(q.error, 'Rapport indisponible.')}</p>}
      {r && (
        <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
          <Kpi label="Sinistres" value={String(r.totals.count)} />
          <Kpi label="Coût final" value={mad(r.totals.final)} />
          <Kpi label="Récupéré" value={mad(recovered(r.totals))} />
          <Kpi label="Coût net agence" value={mad(r.totals.net_cost)} />
        </div>
      )}
      <DataTable
        columns={columns}
        rows={r?.rows ?? []}
        rowKey={(x) => x.id}
        loading={q.isLoading}
        emptyTitle="Aucun sinistre ce mois-ci"
      />
    </Section>
  );
};

/* ── Sinistralité par véhicule / conducteur ──────────────────────────── */

const PeriodFields: React.FC<{ from: string; to: string; onFrom: (v: string) => void; onTo: (v: string) => void }> = ({ from, to, onFrom, onTo }) => (
  <div className="flex flex-wrap items-center gap-2 text-xs font-bold text-slate-600">
    <span>Du</span>
    <div className="w-36"><DateField value={from} onChange={onFrom} max={to || undefined} /></div>
    <span>au</span>
    <div className="w-36"><DateField value={to} onChange={onTo} min={from || undefined} /></div>
  </div>
);

function useDefaultPeriod() {
  const today = new Date();
  const yearAgo = new Date(today.getFullYear() - 1, today.getMonth(), today.getDate());
  const [from, setFrom] = useState(iso(yearAgo));
  const [to, setTo] = useState(iso(today));
  return { from, to, setFrom, setTo };
}

const ByVehicleSection: React.FC = () => {
  const { from, to, setFrom, setTo } = useDefaultPeriod();
  const q = useQuery({
    queryKey: ['sinistre-reports', 'by-vehicle', from, to],
    queryFn: async () => (await sinistreReportsApi.byVehicle(from, to)).data,
  });

  const columns: Column<SinistreVehicleReportRow>[] = [
    { key: 'veh', header: 'Véhicule', render: (x) => <span className="font-bold">{x.registration ?? '—'}</span> },
    { key: 'model', header: 'Modèle', render: (x) => x.model ?? '—' },
    { key: 'count', header: 'Sinistres', className: 'text-right', render: (x) => x.count },
    { key: 'major', header: 'Majeurs', className: 'text-right', render: (x) => x.major_count },
    { key: 'last', header: 'Dernier', render: (x) => formatDate(x.last_date) },
    { key: 'final', header: 'Coût final', className: 'text-right', render: (x) => mad(x.final) },
    { key: 'net', header: 'Coût net', className: 'text-right', render: (x) => mad(x.net_cost) },
  ];

  return (
    <Section
      title="Sinistralité par véhicule"
      subtitle="Véhicules les plus accidentés sur la période, avec leur coût cumulé."
      actions={
        <div className="flex flex-wrap items-start gap-2">
          <PeriodFields from={from} to={to} onFrom={setFrom} onTo={setTo} />
          <DownloadButton label="CSV" run={() => downloadExcel('/v1/reports/sinistres/by-vehicle', { from, to, format: 'csv' }, 'sinistralite-vehicules.csv')} />
        </div>
      }
    >
      {q.isError && <p className="text-sm font-semibold text-rose-700">{errMsg(q.error, 'Rapport indisponible.')}</p>}
      <DataTable
        columns={columns}
        rows={q.data?.rows ?? []}
        rowKey={(x) => x.vehicle_id}
        loading={q.isLoading}
        emptyTitle="Aucun sinistre sur la période"
      />
    </Section>
  );
};

/**
 * Données personnelles : rien n'est chargé tant que l'utilisateur ne le
 * demande pas, chaque consultation étant tracée au journal d'audit.
 */
const ByDriverSection: React.FC = () => {
  const { from, to, setFrom, setTo } = useDefaultPeriod();
  const [requested, setRequested] = useState<{ from: string; to: string } | null>(null);
  const q = useQuery({
    queryKey: ['sinistre-reports', 'by-driver', requested?.from, requested?.to],
    queryFn: async () => (await sinistreReportsApi.byDriver(requested!.from, requested!.to)).data,
    enabled: requested !== null,
  });

  const columns: Column<SinistreDriverReportRow>[] = [
    { key: 'name', header: 'Conducteur', render: (x) => <span className="font-bold">{x.driver_name}</span> },
    { key: 'id', header: 'CIN / ICE', render: (x) => x.driver_id_number ?? '—' },
    { key: 'src', header: 'Source', render: (x) => x.source },
    { key: 'count', header: 'Sinistres', className: 'text-right', render: (x) => x.count },
    { key: 'resp', header: 'Resp. client', className: 'text-right', render: (x) => x.client_responsible_count },
    { key: 'final', header: 'Coût final', className: 'text-right', render: (x) => mad(x.final) },
    { key: 'net', header: 'Coût net', className: 'text-right', render: (x) => mad(x.net_cost) },
  ];

  return (
    <Section
      title="Sinistralité par conducteur"
      subtitle="Données personnelles — chaque consultation et chaque export sont enregistrés au journal d'audit."
      actions={
        <div className="flex flex-wrap items-start gap-2">
          <PeriodFields from={from} to={to} onFrom={setFrom} onTo={setTo} />
          <button type="button" className={primaryBtn} onClick={() => setRequested({ from, to })}>
            Afficher
          </button>
          <DownloadButton label="CSV" run={() => downloadExcel('/v1/reports/sinistres/by-driver', { from, to, format: 'csv' }, 'sinistralite-conducteurs.csv')} />
        </div>
      }
    >
      {q.isError && <p className="text-sm font-semibold text-rose-700">{errMsg(q.error, 'Rapport indisponible.')}</p>}
      {requested ? (
        <DataTable
          columns={columns}
          rows={q.data?.rows ?? []}
          rowKey={(x) => `${x.source}-${x.driver_name}-${x.driver_id_number ?? ''}`}
          loading={q.isLoading}
          emptyTitle="Aucun sinistre sur la période"
        />
      ) : (
        <p className="text-sm text-slate-500">Choisissez une période puis cliquez sur « Afficher ».</p>
      )}
    </Section>
  );
};

/* ── Autres exports Excel ────────────────────────────────────────────── */

const EXCEL_EXPORTS: { label: string; module: ModuleKey; run: () => Promise<void> }[] = [
  { label: 'Clients', module: 'customers', run: () => exportApi.customers({}) },
  { label: 'Réservations', module: 'contracts', run: () => exportApi.reservations({}) },
  { label: 'Contrats', module: 'contracts', run: () => exportApi.contracts({}) },
  { label: 'Véhicules', module: 'fleet', run: () => exportApi.vehicles({}) },
  { label: 'Factures', module: 'finance', run: () => exportApi.invoices({}) },
  { label: 'Paiements', module: 'finance', run: () => exportApi.payments({}) },
];

const ExcelSection: React.FC = () => {
  const { session } = useAuthSession();
  const role = session?.user.role;
  const allowed = EXCEL_EXPORTS.filter((x) => role && canAccessModule(role, x.module));
  if (allowed.length === 0) return null;
  return (
    <Section
      title="Exports Excel"
      subtitle="Export complet de chaque module. Pour un export filtré, utilisez le bouton Excel de la liste concernée."
    >
      <div className="flex flex-wrap gap-2">
        {allowed.map((x) => (
          <DownloadButton key={x.label} label={x.label} run={x.run} />
        ))}
      </div>
    </Section>
  );
};

export const ExportsPage: React.FC = () => {
  const { session } = useAuthSession();
  // reports.sensitive : ADMIN / DIRECTEUR uniquement (pas d'exception ASSISTANT,
  // contrairement à canPerform) — le backend refuserait sinon.
  const canSeeDrivers = ['ADMIN', 'DIRECTEUR'].includes(session?.user.role ?? '');
  return (
  <div className="space-y-5">
    <header>
      <h1 className="text-2xl font-black text-slate-900">Exports</h1>
      <p className="text-sm text-slate-500">Rapports sinistres et exports de données.</p>
    </header>
    <MonthlySection />
    <ByVehicleSection />
    {canSeeDrivers && <ByDriverSection />}
    <ExcelSection />
  </div>
  );
};
