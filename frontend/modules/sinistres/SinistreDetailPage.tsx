import React, { useEffect, useRef, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { StatusBadge } from '@/modules/shared/components/StatusBadge';
import { DateField } from '@/modules/shared/components/DateField';
import { ActionPermissionGate } from '@/modules/shared/components/ActionPermissionGate';
import { formatDate, formatDateTime } from '@/modules/shared/formatters';
import { ApiError } from '@/services/apiClient';
import {
  sinistresApi,
  type InsurerDecision,
  type ResponsibleParty,
  type SinistreDocType,
  type SinistreDto,
  type SinistrePdfLayout,
  type SinistreSeverity,
  type SinistreStatus,
} from '@/services/sinistresApi';
import { SinistreFinancePanel } from '@/modules/sinistres/SinistreFinancePanel';
import { SinistreTimeline } from '@/modules/sinistres/SinistreTimeline';
import {
  DECISION_FR,
  DOC_TYPE_FR,
  NEXT_STATUSES,
  RESPONSIBLE_FR,
  SEVERITY_FR,
  SEVERITY_TONE,
  STATUS_FR,
  STATUS_ORDER,
  STATUS_TONE,
  TRANSITION_HINT,
  mad,
} from '@/modules/sinistres/sinistreLabels';

type Tab = 'summary' | 'documents' | 'finance' | 'history' | 'third_party';
const TABS: { id: Tab; label: string }[] = [
  { id: 'summary', label: 'Résumé' },
  { id: 'documents', label: 'Documents' },
  { id: 'finance', label: 'Finance' },
  { id: 'history', label: 'Historique' },
  { id: 'third_party', label: 'Tiers' },
];

const errMsg = (e: unknown, fallback: string) => (e instanceof ApiError ? e.message : fallback);
const dateOnly = (iso: string | null) => (iso ? iso.slice(0, 10) : '');
const nullable = (v: string) => (v.trim() === '' ? null : v.trim());

const Field: React.FC<{ label: string; children: React.ReactNode }> = ({ label, children }) => (
  <div>
    <div className="text-[10px] font-black uppercase tracking-wider text-slate-500">{label}</div>
    <div className="mt-0.5 text-sm text-slate-900">{children}</div>
  </div>
);

export const SinistreDetailPage: React.FC = () => {
  const { id = '' } = useParams();
  const [tab, setTab] = useState<Tab>('summary');

  const q = useQuery({
    queryKey: ['sinistres', id],
    queryFn: async () => (await sinistresApi.get(id)).data,
    enabled: !!id,
  });

  if (q.isLoading) return <div className="p-6 text-sm text-slate-500">Chargement du sinistre…</div>;
  if (q.isError || !q.data) {
    return (
      <div className="space-y-3 p-6">
        <Link to="/sinistres" className="text-[11px] font-bold text-indigo-600">← Sinistres</Link>
        <p className="text-sm font-semibold text-rose-700">{errMsg(q.error, 'Sinistre introuvable.')}</p>
      </div>
    );
  }
  const s = q.data;

  return (
    <div className="space-y-5">
      <header className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <Link to="/sinistres" className="text-[11px] font-bold text-indigo-600">← Sinistres</Link>
          <h1 className="mt-1 flex flex-wrap items-center gap-2 text-2xl font-black text-slate-900">
            Sinistre du {formatDate(s.accidentDate)}
            <StatusBadge label={STATUS_FR[s.status] ?? s.status} tone={STATUS_TONE[s.status]} />
            <StatusBadge label={SEVERITY_FR[s.severity] ?? s.severity} tone={SEVERITY_TONE[s.severity]} />
          </h1>
          <p className="text-sm text-slate-500">
            Véhicule{' '}
            <Link to={`/fleet/${s.vehicleId}`} className="font-bold text-indigo-600 hover:underline">{s.vehicleRegistration ?? '—'}</Link>
            {s.contractId && (
              <>
                {' · '}
                <Link to={`/contracts/${s.contractId}`} className="font-bold text-indigo-600 hover:underline">Voir le contrat</Link>
              </>
            )}
            {s.location ? ` · ${s.location}` : ''}
          </p>
        </div>
        <PdfButtons id={s.id} />
      </header>

      <StatusStepper status={s.status} />

      <nav className="flex gap-1 border-b border-slate-200">
        {TABS.map((t) => (
          <button
            key={t.id}
            type="button"
            onClick={() => setTab(t.id)}
            className={`-mb-px border-b-2 px-4 py-2 text-sm font-bold ${tab === t.id ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-500 hover:text-slate-800'}`}
          >
            {t.label}
            {t.id === 'documents' && s.documents.length > 0 && <span className="ms-1 text-xs text-slate-400">({s.documents.length})</span>}
          </button>
        ))}
      </nav>

      <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        {tab === 'summary' && <SummaryTab s={s} />}
        {tab === 'documents' && <DocumentsTab s={s} />}
        {tab === 'finance' && <SinistreFinancePanel sinistre={s} />}
        {tab === 'history' && <SinistreTimeline history={s.history ?? []} />}
        {tab === 'third_party' && <ThirdPartyTab s={s} />}
      </div>
    </div>
  );
};

/* ── PDFs ────────────────────────────────────────────────────────────── */

const PdfButtons: React.FC<{ id: string }> = ({ id }) => {
  const [busy, setBusy] = useState<SinistrePdfLayout | null>(null);
  const [error, setError] = useState<string | null>(null);
  const run = async (layout: SinistrePdfLayout) => {
    setBusy(layout);
    setError(null);
    try {
      await sinistresApi.downloadPdf(id, layout);
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Génération du PDF impossible.');
    } finally {
      setBusy(null);
    }
  };
  const btn = 'rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-bold text-slate-700 shadow-sm hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50';
  return (
    <div className="flex flex-col items-end gap-1">
      <div className="flex gap-2">
        <button type="button" className={btn} disabled={busy !== null} onClick={() => run('declaration')}>
          {busy === 'declaration' ? 'Génération…' : 'Déclaration PDF'}
        </button>
        <button type="button" className={btn} disabled={busy !== null} onClick={() => run('summary')}>
          {busy === 'summary' ? 'Génération…' : 'Dossier PDF'}
        </button>
      </div>
      {error && <p className="text-[11px] font-semibold text-rose-700">{error}</p>}
    </div>
  );
};

/* ── Stepper ─────────────────────────────────────────────────────────── */

const StatusStepper: React.FC<{ status: SinistreStatus }> = ({ status }) => {
  // invoiced_insurer is a side branch: show it only when the accident went through it.
  const steps = STATUS_ORDER.filter((st) => st !== 'invoiced_insurer' || status === 'invoiced_insurer');
  const idx = steps.indexOf(status);
  return (
    <ol className="flex flex-wrap gap-1">
      {steps.map((st, i) => (
        <li
          key={st}
          className={`rounded-lg px-3 py-1.5 text-[11px] font-black uppercase tracking-wide ${
            i < idx ? 'bg-emerald-50 text-emerald-700' : i === idx ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-400'
          }`}
        >
          {STATUS_FR[st]}
        </li>
      ))}
    </ol>
  );
};

/* ── Résumé : workflow + infos éditables ─────────────────────────────── */

const SummaryTab: React.FC<{ s: SinistreDto }> = ({ s }) => {
  const qc = useQueryClient();
  const [editing, setEditing] = useState(false);

  return (
    <div className="space-y-6">
      <ActionPermissionGate permission="accidents_transition">
        <TransitionPanel s={s} onDone={() => qc.invalidateQueries({ queryKey: ['sinistres'] })} />
      </ActionPermissionGate>

      {editing ? (
        <EditForm s={s} onDone={() => setEditing(false)} />
      ) : (
        <div className="space-y-4">
          <div className="flex items-center justify-between">
            <h3 className="text-sm font-black text-slate-900">Informations</h3>
            <ActionPermissionGate permission="accidents_manage">
              <button type="button" className="df-btn df-btn--subtle df-btn--sm" onClick={() => setEditing(true)}>Modifier</button>
            </ActionPermissionGate>
          </div>
          <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
            <Field label="Responsable">{s.responsibleParty ? RESPONSIBLE_FR[s.responsibleParty] : 'À déterminer'}</Field>
            <Field label="Conducteur">{s.driverName ?? '—'}</Field>
            <Field label="N° PV de police">{s.policeReportNumber ?? '—'}</Field>
            <Field label="N° dossier assureur">{s.insuranceClaimNumber ?? '—'}</Field>
            <Field label="Coût estimé">{mad(s.estimatedDamageCost)}</Field>
            <Field label="Coût final">{mad(s.finalCost)}</Field>
            <Field label="Franchise contractuelle">{mad(s.contractualDeductibleMad)}</Field>
            <Field label="Décision assureur">{s.insurerDecision ? DECISION_FR[s.insurerDecision] : '—'}</Field>
            <Field label="Déclaré à l'assureur le">{s.declaredToInsurerAt ? formatDate(s.declaredToInsurerAt) : <span className="font-semibold text-amber-700">Non déclaré</span>}</Field>
            <Field label="Expert désigné le">{s.expertAppointedAt ? formatDate(s.expertAppointedAt) : '—'}</Field>
            <Field label="Rapport d'expert reçu le">{s.expertReportReceivedAt ? formatDate(s.expertReportReceivedAt) : '—'}</Field>
            <Field label="Déclaré dans DriveFlow le">{formatDateTime(s.createdAt)}</Field>
          </div>
          {s.insurancePolicy && (
            <div className="rounded-xl bg-slate-50 px-4 py-3 text-sm text-slate-700">
              <span className="font-bold">Police : </span>
              {s.insurancePolicy.insurerName ?? '—'} · n° {s.insurancePolicy.policyNumber ?? '—'}
              {s.insurancePolicy.endDate ? ` · valable jusqu'au ${formatDate(s.insurancePolicy.endDate)}` : ''}
            </div>
          )}
          {s.description && (
            <Field label="Description"><p className="whitespace-pre-line">{s.description}</p></Field>
          )}
        </div>
      )}
    </div>
  );
};

const TransitionPanel: React.FC<{ s: SinistreDto; onDone: () => void }> = ({ s, onDone }) => {
  const next = NEXT_STATUSES[s.status] ?? [];
  const [target, setTarget] = useState<Exclude<SinistreStatus, 'declared'> | null>(null);
  const [note, setNote] = useState('');
  const [finalCost, setFinalCost] = useState(s.finalCost ? String(s.finalCost) : '');
  const [claimNumber, setClaimNumber] = useState(s.insuranceClaimNumber ?? '');
  const [error, setError] = useState<string | null>(null);

  const m = useMutation({
    mutationFn: () => sinistresApi.transition(s.id, {
      to_status: target!,
      note: note.trim() || undefined,
      final_cost: target === 'repaired' && finalCost !== '' ? Number(finalCost) : undefined,
      insurance_claim_number: target === 'invoiced_insurer' && claimNumber.trim() ? claimNumber.trim() : undefined,
    }),
    onSuccess: () => { setTarget(null); setNote(''); setError(null); onDone(); },
    onError: (e) => setError(errMsg(e, 'Transition refusée.')),
  });

  if (!next.length) {
    return <p className="rounded-xl bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-800">Sinistre clôturé.</p>;
  }

  return (
    <div className="rounded-2xl border border-indigo-100 bg-indigo-50/40 p-4">
      <h3 className="text-sm font-black text-slate-900">Étape suivante</h3>
      <div className="mt-2 flex flex-wrap gap-2">
        {next.map((st) => (
          <button
            key={st}
            type="button"
            onClick={() => { setTarget(st); setError(null); }}
            className={`df-btn df-btn--sm ${target === st ? 'df-btn--primary' : 'df-btn--subtle'}`}
          >
            → {STATUS_FR[st]}
          </button>
        ))}
      </div>
      {target && (
        <div className="mt-3 space-y-3">
          {TRANSITION_HINT[target] && <p className="text-xs text-slate-600">Requis : {TRANSITION_HINT[target]}</p>}
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
            {target === 'repaired' && (
              <div>
                <label className="df-label">Coût final (MAD) *</label>
                <input type="number" min={0} step="0.01" className="df-input w-full" value={finalCost} onChange={(e) => setFinalCost(e.target.value)} />
                {!(Number(finalCost) > 0) && <p className="mt-1 text-xs font-semibold text-rose-600">Requis pour continuer.</p>}
              </div>
            )}
            {target === 'invoiced_insurer' && (
              <div>
                <label className="df-label">N° dossier assureur *</label>
                <input className="df-input w-full" value={claimNumber} onChange={(e) => setClaimNumber(e.target.value)} />
                {!claimNumber.trim() && <p className="mt-1 text-xs font-semibold text-rose-600">Requis pour continuer.</p>}
              </div>
            )}
            <div className="sm:col-span-2">
              <label className="df-label">Note (optionnel)</label>
              <input className="df-input w-full" value={note} onChange={(e) => setNote(e.target.value)} />
            </div>
          </div>
          {error && <p className="rounded-lg bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">{error}</p>}
          <div className="flex gap-2">
            <button
              type="button"
              className="df-btn df-btn--primary df-btn--sm"
              disabled={
                m.isPending
                || (target === 'repaired' && !(Number(finalCost) > 0))
                || (target === 'invoiced_insurer' && !claimNumber.trim())
              }
              onClick={() => m.mutate()}
            >
              {m.isPending ? 'Validation…' : `Passer en « ${STATUS_FR[target]} »`}
            </button>
            <button type="button" className="df-btn df-btn--subtle df-btn--sm" onClick={() => setTarget(null)}>Annuler</button>
          </div>
        </div>
      )}
    </div>
  );
};

const EditForm: React.FC<{ s: SinistreDto; onDone: () => void }> = ({ s, onDone }) => {
  const qc = useQueryClient();
  const [f, setF] = useState({
    accident_date: dateOnly(s.accidentDate),
    severity: s.severity,
    responsible_party: (s.responsibleParty ?? '') as ResponsibleParty | '',
    location: s.location ?? '',
    description: s.description ?? '',
    police_report_number: s.policeReportNumber ?? '',
    insurance_claim_number: s.insuranceClaimNumber ?? '',
    estimated_damage_cost: s.estimatedDamageCost !== null ? String(s.estimatedDamageCost) : '',
    final_cost: s.finalCost !== null ? String(s.finalCost) : '',
    declared_to_insurer_at: dateOnly(s.declaredToInsurerAt),
    expert_appointed_at: dateOnly(s.expertAppointedAt),
    expert_report_received_at: dateOnly(s.expertReportReceivedAt),
    insurer_decision: (s.insurerDecision ?? 'pending') as InsurerDecision,
  });
  const set = <K extends keyof typeof f>(k: K, v: (typeof f)[K]) => setF((x) => ({ ...x, [k]: v }));
  const [error, setError] = useState<string | null>(null);

  const m = useMutation({
    mutationFn: () => sinistresApi.update(s.id, {
      accident_date: f.accident_date,
      severity: f.severity,
      responsible_party: f.responsible_party || null,
      location: nullable(f.location),
      description: nullable(f.description),
      police_report_number: nullable(f.police_report_number),
      insurance_claim_number: nullable(f.insurance_claim_number),
      estimated_damage_cost: f.estimated_damage_cost === '' ? null : Number(f.estimated_damage_cost),
      final_cost: f.final_cost === '' ? null : Number(f.final_cost),
      declared_to_insurer_at: f.declared_to_insurer_at || null,
      expert_appointed_at: f.expert_appointed_at || null,
      expert_report_received_at: f.expert_report_received_at || null,
      insurer_decision: f.insurer_decision,
    }),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['sinistres'] }); onDone(); },
    onError: (e) => setError(errMsg(e, 'Enregistrement impossible.')),
  });

  return (
    <div className="space-y-4">
      <h3 className="text-sm font-black text-slate-900">Modifier le sinistre</h3>
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
        <div>
          <label className="df-label">Date du sinistre *</label>
          <DateField value={f.accident_date} onChange={(v) => set('accident_date', v)} />
          {!f.accident_date && <p className="mt-1 text-xs font-semibold text-rose-600">Requis pour continuer.</p>}
        </div>
        <div>
          <label className="df-label">Gravité</label>
          <select className="df-input w-full" value={f.severity} onChange={(e) => set('severity', e.target.value as SinistreSeverity)}>
            {(Object.keys(SEVERITY_FR) as SinistreSeverity[]).map((v) => <option key={v} value={v}>{SEVERITY_FR[v]}</option>)}
          </select>
        </div>
        <div>
          <label className="df-label">Responsable</label>
          <select className="df-input w-full" value={f.responsible_party} onChange={(e) => set('responsible_party', e.target.value as ResponsibleParty | '')}>
            <option value="">À déterminer</option>
            {(Object.keys(RESPONSIBLE_FR) as ResponsibleParty[]).map((v) => <option key={v} value={v}>{RESPONSIBLE_FR[v]}</option>)}
          </select>
        </div>
        <div>
          <label className="df-label">Coût estimé (MAD)</label>
          <input type="number" min={0} step="0.01" className="df-input w-full" value={f.estimated_damage_cost} onChange={(e) => set('estimated_damage_cost', e.target.value)} />
        </div>
        <div>
          <label className="df-label">Coût final (MAD)</label>
          <input type="number" min={0} step="0.01" className="df-input w-full" value={f.final_cost} onChange={(e) => set('final_cost', e.target.value)} />
        </div>
        <div>
          <label className="df-label">Décision assureur</label>
          <select className="df-input w-full" value={f.insurer_decision} onChange={(e) => set('insurer_decision', e.target.value as InsurerDecision)}>
            {(Object.keys(DECISION_FR) as InsurerDecision[]).map((v) => <option key={v} value={v}>{DECISION_FR[v]}</option>)}
          </select>
        </div>
        <div>
          <label className="df-label">N° PV de police</label>
          <input className="df-input w-full" value={f.police_report_number} onChange={(e) => set('police_report_number', e.target.value)} />
        </div>
        <div>
          <label className="df-label">N° dossier assureur</label>
          <input className="df-input w-full" value={f.insurance_claim_number} onChange={(e) => set('insurance_claim_number', e.target.value)} />
        </div>
        <div>
          <label className="df-label">Déclaré à l'assureur le</label>
          <DateField value={f.declared_to_insurer_at} onChange={(v) => set('declared_to_insurer_at', v)} />
        </div>
        <div>
          <label className="df-label">Expert désigné le</label>
          <DateField value={f.expert_appointed_at} onChange={(v) => set('expert_appointed_at', v)} />
        </div>
        <div>
          <label className="df-label">Rapport d'expert reçu le</label>
          <DateField value={f.expert_report_received_at} onChange={(v) => set('expert_report_received_at', v)} />
        </div>
        <div>
          <label className="df-label">Lieu</label>
          <input className="df-input w-full" value={f.location} onChange={(e) => set('location', e.target.value)} />
        </div>
        <div className="sm:col-span-2 lg:col-span-3">
          <label className="df-label">Description</label>
          <textarea rows={3} className="df-input w-full resize-none" value={f.description} onChange={(e) => set('description', e.target.value)} />
        </div>
      </div>
      {error && <p className="rounded-lg bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">{error}</p>}
      <div className="flex gap-2">
        <button type="button" className="df-btn df-btn--primary df-btn--sm" disabled={m.isPending || !f.accident_date} onClick={() => m.mutate()}>
          {m.isPending ? 'Enregistrement…' : 'Enregistrer'}
        </button>
        <button type="button" className="df-btn df-btn--subtle df-btn--sm" onClick={onDone} disabled={m.isPending}>Annuler</button>
      </div>
    </div>
  );
};

/* ── Documents ───────────────────────────────────────────────────────── */

const DocumentsTab: React.FC<{ s: SinistreDto }> = ({ s }) => {
  const qc = useQueryClient();
  const [docType, setDocType] = useState<SinistreDocType>('amicable_report');
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const fileRef = useRef<HTMLInputElement>(null);
  const photosRef = useRef<HTMLInputElement>(null);

  useEffect(() => { setMsg(null); }, [s.id]);

  const run = async (fn: () => Promise<unknown>, ok: string) => {
    setBusy(true);
    setMsg(null);
    try {
      await fn();
      setMsg({ ok: true, text: ok });
      qc.invalidateQueries({ queryKey: ['sinistres'] });
    } catch (e) {
      setMsg({ ok: false, text: errMsg(e, 'Opération impossible.') });
    } finally {
      setBusy(false);
      if (fileRef.current) fileRef.current.value = '';
      if (photosRef.current) photosRef.current.value = '';
    }
  };

  const photos = s.documents.filter((d) => d.type === 'photo');
  const others = s.documents.filter((d) => d.type !== 'photo');

  return (
    <div className="space-y-5">
      <ActionPermissionGate permission="accidents_manage">
        <div className="flex flex-wrap items-end gap-3 rounded-xl border border-slate-200 bg-slate-50/50 p-4">
          <div>
            <label className="df-label">Type de pièce</label>
            <select className="df-input" value={docType} onChange={(e) => setDocType(e.target.value as SinistreDocType)}>
              {(Object.keys(DOC_TYPE_FR) as SinistreDocType[]).filter((t) => t !== 'photo').map((t) => (
                <option key={t} value={t}>{DOC_TYPE_FR[t]}</option>
              ))}
            </select>
          </div>
          <input
            ref={fileRef}
            type="file"
            accept=".pdf,image/*"
            className="hidden"
            onChange={(e) => {
              const file = e.target.files?.[0];
              if (file) run(() => sinistresApi.uploadDocument(s.id, file, docType), `${DOC_TYPE_FR[docType]} ajouté.`);
            }}
          />
          <button type="button" className="df-btn df-btn--subtle df-btn--sm" disabled={busy} onClick={() => fileRef.current?.click()}>
            Ajouter une pièce
          </button>
          <input
            ref={photosRef}
            type="file"
            accept="image/*"
            multiple
            className="hidden"
            onChange={(e) => {
              const files: File[] = e.target.files ? Array.from(e.target.files) : [];
              if (files.length) run(() => sinistresApi.uploadPhotos(s.id, files), `${Math.min(files.length, 10)} photo(s) ajoutée(s).`);
            }}
          />
          <button type="button" className="df-btn df-btn--primary df-btn--sm" disabled={busy} onClick={() => photosRef.current?.click()}>
            Ajouter des photos (10 max)
          </button>
          {busy && <span className="text-xs text-slate-500">Envoi…</span>}
        </div>
      </ActionPermissionGate>
      {msg && <p className={`rounded-lg px-3 py-2 text-xs font-semibold ${msg.ok ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700'}`}>{msg.text}</p>}

      <DocList title={`Pièces (${others.length})`} docs={others} s={s} onDeleted={() => qc.invalidateQueries({ queryKey: ['sinistres'] })} />
      <DocList title={`Photos (${photos.length})`} docs={photos} s={s} onDeleted={() => qc.invalidateQueries({ queryKey: ['sinistres'] })} />
    </div>
  );
};

const DocList: React.FC<{ title: string; docs: SinistreDto['documents']; s: SinistreDto; onDeleted: () => void }> = ({ title, docs, s, onDeleted }) => {
  const [error, setError] = useState<string | null>(null);
  return (
    <div>
      <h3 className="mb-2 text-sm font-black text-slate-900">{title}</h3>
      {error && <p className="mb-2 rounded-lg bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">{error}</p>}
      {!docs.length ? (
        <p className="text-sm text-slate-500">Aucune pièce.</p>
      ) : (
        <ul className="divide-y divide-slate-100 rounded-xl border border-slate-200">
          {docs.map((d) => (
            <li key={d.id} className="flex items-center justify-between gap-3 px-4 py-2.5">
              <div className="min-w-0">
                <div className="truncate text-sm font-semibold text-slate-900">{d.filename}</div>
                <div className="text-xs text-slate-500">
                  {DOC_TYPE_FR[d.type] ?? d.type}
                  {d.capturedAt ? ` · ${formatDateTime(d.capturedAt)}` : ''}
                </div>
              </div>
              <div className="flex shrink-0 gap-2">
                <button
                  type="button"
                  className="df-btn df-btn--subtle df-btn--sm"
                  onClick={() => sinistresApi.openDocument(d).catch((e) => setError(errMsg(e, 'Ouverture impossible.')))}
                >
                  Ouvrir
                </button>
                <ActionPermissionGate permission="accidents_transition">
                  <button
                    type="button"
                    className="df-btn df-btn--subtle df-btn--sm text-rose-700"
                    onClick={async () => {
                      if (!window.confirm(`Supprimer « ${d.filename} » ? Cette action est définitive.`)) return;
                      try {
                        await sinistresApi.deleteDocument(s.id, d.id);
                        onDeleted();
                      } catch (e) {
                        setError(errMsg(e, 'Suppression impossible.'));
                      }
                    }}
                  >
                    Supprimer
                  </button>
                </ActionPermissionGate>
              </div>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
};

/* ── Tiers ───────────────────────────────────────────────────────────── */

const ThirdPartyTab: React.FC<{ s: SinistreDto }> = ({ s }) => {
  const qc = useQueryClient();
  const initial = {
    third_party_name: s.thirdPartyName ?? '',
    third_party_cin: s.thirdPartyCin ?? '',
    third_party_insurer: s.thirdPartyInsurer ?? '',
    third_party_policy_number: s.thirdPartyPolicyNumber ?? '',
    third_party_license_plate: s.thirdPartyLicensePlate ?? '',
  };
  const [f, setF] = useState(initial);
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const dirty = JSON.stringify(f) !== JSON.stringify(initial);

  const m = useMutation({
    mutationFn: () => sinistresApi.update(s.id, {
      third_party_name: nullable(f.third_party_name),
      third_party_cin: nullable(f.third_party_cin),
      third_party_insurer: nullable(f.third_party_insurer),
      third_party_policy_number: nullable(f.third_party_policy_number),
      third_party_license_plate: nullable(f.third_party_license_plate),
    }),
    onSuccess: () => { setMsg({ ok: true, text: 'Tiers enregistré.' }); qc.invalidateQueries({ queryKey: ['sinistres'] }); },
    onError: (e) => setMsg({ ok: false, text: errMsg(e, 'Enregistrement impossible.') }),
  });

  const fields: { key: keyof typeof f; label: string }[] = [
    { key: 'third_party_name', label: 'Nom' },
    { key: 'third_party_cin', label: 'CIN' },
    { key: 'third_party_insurer', label: 'Assureur' },
    { key: 'third_party_policy_number', label: 'N° police' },
    { key: 'third_party_license_plate', label: 'Immatriculation' },
  ];

  return (
    <div className="space-y-4">
      <p className="text-xs text-slate-500">
        Ces informations alimentent la facture de recouvrement au tiers (onglet Finance).
        {s.responsibleParty && s.responsibleParty !== 'third_party' && s.responsibleParty !== 'insurance'
          ? ` Responsable actuel : ${RESPONSIBLE_FR[s.responsibleParty]}.`
          : ''}
      </p>
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        {fields.map(({ key, label }) => (
          <div key={key}>
            <label className="df-label">{label}</label>
            <input className="df-input w-full" value={f[key]} onChange={(e) => setF((x) => ({ ...x, [key]: e.target.value }))} />
          </div>
        ))}
      </div>
      {msg && <p className={`rounded-lg px-3 py-2 text-xs font-semibold ${msg.ok ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700'}`}>{msg.text}</p>}
      <ActionPermissionGate permission="accidents_manage">
        <button type="button" className="df-btn df-btn--primary df-btn--sm" disabled={!dirty || m.isPending} onClick={() => m.mutate()}>
          {m.isPending ? 'Enregistrement…' : 'Enregistrer'}
        </button>
      </ActionPermissionGate>
    </div>
  );
};
