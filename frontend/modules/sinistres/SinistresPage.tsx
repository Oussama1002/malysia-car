import React, { useEffect, useMemo, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { DataTable, type Column } from '@/modules/shared/components/DataTable';
import { StatusBadge } from '@/modules/shared/components/StatusBadge';
import { DateField } from '@/modules/shared/components/DateField';
import { ActionPermissionGate } from '@/modules/shared/components/ActionPermissionGate';
import { formatDate } from '@/modules/shared/formatters';
import { sinistresApi, type SinistreDto, type SinistreListFilters, type SinistreSeverity, type SinistreStatus } from '@/services/sinistresApi';
import { SinistreCreationDrawer } from '@/modules/sinistres/SinistreCreationDrawer';
import {
  RESPONSIBLE_FR,
  SEVERITY_FR,
  SEVERITY_TONE,
  STATUS_FR,
  STATUS_ORDER,
  STATUS_TONE,
  mad,
} from '@/modules/sinistres/sinistreLabels';

const OPEN_STATUSES: SinistreStatus[] = STATUS_ORDER.filter((s) => s !== 'closed');

export const SinistresPage: React.FC<{ startCreating?: boolean }> = ({ startCreating = false }) => {
  const navigate = useNavigate();
  const qc = useQueryClient();
  const [searchParams] = useSearchParams();
  const [filters, setFilters] = useState<SinistreListFilters>({ page: 1, per_page: 25 });
  const [creating, setCreating] = useState(startCreating);

  // Deep-link /sinistres/new?vehicle_id=&contract_id= (spec §9.1).
  const deepVehicleId = searchParams.get('vehicle_id');
  const deepContractId = searchParams.get('contract_id');
  useEffect(() => { setCreating(startCreating); }, [startCreating]);

  const q = useQuery({
    queryKey: ['sinistres', 'list', filters],
    queryFn: () => sinistresApi.list(filters),
  });

  const rows = q.data?.data ?? [];
  const meta = q.data?.meta;
  const counts = meta?.status_counts ?? {};
  const openCount = OPEN_STATUSES.reduce((n, s) => n + (counts[s] ?? 0), 0);

  const setFilter = <K extends keyof SinistreListFilters>(k: K, v: SinistreListFilters[K]) =>
    setFilters((f) => ({ ...f, [k]: v, page: 1 }));

  const columns: Column<SinistreDto>[] = useMemo(() => [
    { key: 'date', header: 'Date', render: (r) => formatDate(r.accidentDate) },
    {
      key: 'vehicle',
      header: 'Véhicule',
      render: (r) => <span className="font-bold text-slate-900">{r.vehicleRegistration ?? '—'}</span>,
    },
    { key: 'status', header: 'Statut', render: (r) => <StatusBadge label={STATUS_FR[r.status] ?? r.status} tone={STATUS_TONE[r.status]} /> },
    { key: 'severity', header: 'Gravité', render: (r) => <StatusBadge label={SEVERITY_FR[r.severity] ?? r.severity} tone={SEVERITY_TONE[r.severity]} /> },
    { key: 'resp', header: 'Responsable', render: (r) => (r.responsibleParty ? RESPONSIBLE_FR[r.responsibleParty] : '—') },
    { key: 'location', header: 'Lieu', render: (r) => <span className="line-clamp-1 max-w-[220px] text-slate-600">{r.location ?? '—'}</span> },
    { key: 'claim', header: 'Dossier assureur', render: (r) => r.insuranceClaimNumber ?? '—' },
    {
      key: 'cost',
      header: 'Coût',
      className: 'text-right',
      render: (r) => <span className="tabular-nums">{mad(r.finalCost ?? r.estimatedDamageCost)}</span>,
    },
  ], []);

  return (
    <div className="space-y-5">
      <header className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-black text-slate-900">Sinistres</h1>
          <p className="text-sm text-slate-500">Accidents, dossiers assureur, franchise et recouvrement.</p>
        </div>
        <ActionPermissionGate permission="accidents_manage">
          <button type="button" className="df-btn df-btn--primary df-btn--sm" onClick={() => setCreating(true)}>
            + Déclarer un sinistre
          </button>
        </ActionPermissionGate>
      </header>

      {/* Compteurs par état — cliquer filtre la liste. */}
      <div className="flex flex-wrap gap-2">
        <button
          type="button"
          onClick={() => setFilter('status', '')}
          className={`rounded-xl border px-3 py-2 text-left ${!filters.status ? 'border-indigo-300 bg-indigo-50' : 'border-slate-200 bg-white hover:bg-slate-50'}`}
        >
          <div className="text-[10px] font-black uppercase tracking-wider text-slate-500">En cours</div>
          <div className="text-lg font-black tabular-nums text-slate-900">{openCount}</div>
        </button>
        {STATUS_ORDER.map((s) => (
          <button
            key={s}
            type="button"
            onClick={() => setFilter('status', filters.status === s ? '' : s)}
            className={`rounded-xl border px-3 py-2 text-left ${filters.status === s ? 'border-indigo-300 bg-indigo-50' : 'border-slate-200 bg-white hover:bg-slate-50'}`}
          >
            <div className="text-[10px] font-black uppercase tracking-wider text-slate-500">{STATUS_FR[s]}</div>
            <div className="text-lg font-black tabular-nums text-slate-900">{counts[s] ?? 0}</div>
          </button>
        ))}
      </div>

      <div className="flex flex-wrap items-end gap-3 rounded-2xl border border-slate-200 bg-white p-4">
        <div>
          <label className="df-label">Gravité</label>
          <select className="df-input" value={filters.severity ?? ''} onChange={(e) => setFilter('severity', e.target.value as SinistreSeverity | '')}>
            <option value="">Toutes</option>
            {(Object.keys(SEVERITY_FR) as SinistreSeverity[]).map((s) => <option key={s} value={s}>{SEVERITY_FR[s]}</option>)}
          </select>
        </div>
        <div className="w-40">
          <label className="df-label">Du</label>
          <DateField value={filters.from ?? ''} onChange={(v) => setFilter('from', v || undefined)} />
        </div>
        <div className="w-40">
          <label className="df-label">Au</label>
          <DateField value={filters.to ?? ''} onChange={(v) => setFilter('to', v || undefined)} />
        </div>
        {(filters.severity || filters.from || filters.to || filters.status) && (
          <button type="button" className="df-btn df-btn--subtle df-btn--sm" onClick={() => setFilters({ page: 1, per_page: 25 })}>
            Réinitialiser
          </button>
        )}
      </div>

      {q.isError && (
        <p className="rounded-lg bg-rose-50 px-3 py-2 text-sm font-semibold text-rose-700">
          {q.error instanceof Error ? q.error.message : 'Chargement impossible.'}
        </p>
      )}

      <DataTable
        columns={columns}
        rows={rows}
        rowKey={(r) => r.id}
        loading={q.isLoading}
        emptyTitle="Aucun sinistre"
        emptyDescription="Aucun sinistre ne correspond à ces filtres."
        onRowClick={(r) => navigate(`/sinistres/${r.id}`)}
      />

      {meta && meta.last_page > 1 && (
        <div className="flex items-center justify-end gap-2 text-sm">
          <span className="text-slate-500">Page {meta.current_page} / {meta.last_page} · {meta.total} sinistres</span>
          <button type="button" className="df-btn df-btn--subtle df-btn--sm" disabled={meta.current_page <= 1} onClick={() => setFilters((f) => ({ ...f, page: (f.page ?? 1) - 1 }))}>Précédent</button>
          <button type="button" className="df-btn df-btn--subtle df-btn--sm" disabled={meta.current_page >= meta.last_page} onClick={() => setFilters((f) => ({ ...f, page: (f.page ?? 1) + 1 }))}>Suivant</button>
        </div>
      )}

      <SinistreCreationDrawer
        open={creating}
        vehicleId={deepVehicleId}
        contractId={deepContractId}
        onClose={() => {
          setCreating(false);
          if (startCreating) navigate('/sinistres', { replace: true });
        }}
        onCreated={(s) => {
          setCreating(false);
          qc.invalidateQueries({ queryKey: ['sinistres'] });
          navigate(`/sinistres/${s.id}`);
        }}
      />
    </div>
  );
};
