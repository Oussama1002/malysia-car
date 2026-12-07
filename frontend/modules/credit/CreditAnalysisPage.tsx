import React, { useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { queryKeys } from '@/services/queryKeys';
import { DataTable } from '@/modules/shared/components/DataTable';
import { StatusBadge } from '@/modules/shared/components/StatusBadge';
import { SearchFilterBar } from '@/modules/shared/components/SearchFilterBar';
import { DrawerPanel } from '@/modules/shared/components/DrawerPanel';
import { ApiError } from '@/services/apiError';
import { creditApi, type CreateCreditApplicationInput, type CreditApplicationDto } from '@/services/creditApi';
import { listCustomers } from '@/services/customersApi';
import { formatCurrencyMad, formatDate } from '@/modules/shared/formatters';
import { useAuthSession } from '@/modules/auth/AuthContext';

const APPLICATION_TYPES: { v: string; l: string }[] = [
  { v: 'LOA', l: 'LOA' },
  { v: 'CREDIT_AUTO', l: 'Crédit Auto' },
  { v: 'LLD', l: 'LLD' },
];

export const CreditAnalysisPage: React.FC = () => {
  const qc = useQueryClient();
  const { session } = useAuthSession();
  const [q, setQ] = useState('');
  const [selectedId, setSelectedId] = useState<string | null>(null);
  const [rejectOpen, setRejectOpen] = useState(false);
  const [rejectReason, setRejectReason] = useState('');
  const [rejectNote, setRejectNote] = useState('');
  const [actionError, setActionError] = useState<string | null>(null);
  const [createOpen, setCreateOpen] = useState(false);
  const [createError, setCreateError] = useState<string | null>(null);
  const cases = useQuery({ queryKey: queryKeys.credit.cases, queryFn: async () => creditApi.list() });
  const isDirectorLevel = ['ADMIN', 'DIRECTEUR'].includes(session?.user.role ?? '');

  const needle = q.trim().toLowerCase();
  const rows = (cases.data ?? []).filter((c) => {
    if (!needle) return true;
    const haystack = `${c.customerName ?? ''} ${c.customerCode ?? ''} ${c.applicationType} ${c.decisionStatus ?? ''}`.toLowerCase();
    return haystack.includes(needle);
  });
  const selected = rows.find((r) => r.id === selectedId);

  const latestScoreQ = useQuery({
    queryKey: ['credit', 'latest-score', selectedId],
    queryFn: () => creditApi.latestScore(selectedId!),
    enabled: !!selectedId,
  });
  const scoreHistoryQ = useQuery({
    queryKey: ['credit', 'scores', selectedId],
    queryFn: () => creditApi.scores(selectedId!),
    enabled: !!selectedId,
  });

  const scoreMut = useMutation({
    mutationFn: () => creditApi.score(selectedId!),
    onSuccess: () => {
      void qc.invalidateQueries({ queryKey: ['credit', 'latest-score', selectedId] });
      void qc.invalidateQueries({ queryKey: ['credit', 'scores', selectedId] });
      void qc.invalidateQueries({ queryKey: queryKeys.credit.cases });
    },
  });

  const approveMut = useMutation({
    mutationFn: (override: boolean) =>
      creditApi.decision(selectedId!, {
        decision: 'approved',
        create_contract: true,
        director_override: override,
      }),
    onSuccess: () => {
      setActionError(null);
      void qc.invalidateQueries({ queryKey: queryKeys.credit.cases });
      void qc.invalidateQueries({ queryKey: ['credit', 'latest-score', selectedId] });
    },
    onError: (e: unknown) => {
      setActionError(e instanceof Error ? e.message : 'Erreur lors de la validation.');
    },
  });

  const rejectMut = useMutation({
    mutationFn: () =>
      creditApi.decision(selectedId!, {
        decision: 'rejected',
        rejection_reason: rejectReason || undefined,
        note: rejectNote || undefined,
      }),
    onSuccess: () => {
      setActionError(null);
      setRejectOpen(false);
      setRejectReason('');
      setRejectNote('');
      void qc.invalidateQueries({ queryKey: queryKeys.credit.cases });
      void qc.invalidateQueries({ queryKey: ['credit', 'latest-score', selectedId] });
    },
    onError: (e: unknown) => {
      setActionError(e instanceof Error ? e.message : 'Erreur lors du refus.');
    },
  });

  const createMut = useMutation({
    mutationFn: (p: CreateCreditApplicationInput) => creditApi.create(p),
    onSuccess: () => {
      setCreateOpen(false);
      setCreateError(null);
      void qc.invalidateQueries({ queryKey: queryKeys.credit.cases });
    },
    onError: (e) => setCreateError(e instanceof ApiError ? e.message : 'Erreur création'),
  });

  const recommendationLabel = useMemo(() => {
    const rec = (latestScoreQ.data as any)?.recommendation;
    if (!rec) return 'Calculer un score pour obtenir une recommandation.';
    return String(rec);
  }, [latestScoreQ.data]);

  const customerLabel = (r: CreditApplicationDto) => {
    if (r.customerName) return r.customerName;
    if (r.customerCode) return r.customerCode;
    return r.customerId ? `${r.customerId.slice(0, 8)}…` : '—';
  };

  return (
    <div className="space-y-6">
      <header className="flex flex-wrap items-center justify-between gap-3">
        <h1 className="text-2xl font-black text-slate-900">Analyse crédit</h1>
        <button
          type="button"
          className="df-btn df-btn--primary"
          onClick={() => { setCreateError(null); setCreateOpen(true); }}
        >
          + Nouveau dossier crédit
        </button>
      </header>
      <SearchFilterBar placeholder="Filtrer par client, code, type…" value={q} onChange={setQ} />
      <DataTable
        loading={cases.isLoading}
        columns={[
          {
            key: 'customer',
            header: 'Client',
            render: (r) => (
              <button type="button" className="text-left" onClick={() => setSelectedId(r.id)}>
                <div className="font-semibold text-slate-900">{customerLabel(r)}</div>
                {r.customerCode && <div className="text-xs text-slate-500">{r.customerCode}</div>}
              </button>
            ),
          },
          {
            key: 'type',
            header: 'Type',
            render: (r) => <span className="font-mono text-xs">{r.applicationType}</span>,
          },
          {
            key: 'amount',
            header: 'Montant',
            render: (r) => <span className="font-mono text-slate-700">{formatCurrencyMad(Number(r.requestedAmount))}</span>,
          },
          {
            key: 's',
            header: 'Décision',
            render: (r) => <StatusBadge label={r.decisionStatus ?? '—'} tone="info" />,
          },
          {
            key: 'score',
            header: 'Scoring',
            render: (r) => <span className="font-black">{r.scoringStatus ?? '—'}</span>,
          },
          {
            key: 'submitted',
            header: 'Soumis',
            render: (r) => <span className="text-xs text-slate-500">{r.submittedAt ? formatDate(r.submittedAt) : '—'}</span>,
          },
        ]}
        rows={rows}
        rowKey={(r) => r.id}
        emptyTitle="Aucun dossier"
      />

      <div className="rounded-2xl border border-slate-100 bg-white p-6 shadow-sm space-y-4">
        <div className="flex items-center justify-between">
          <div className="text-sm font-black text-slate-900">
            Espace analyste
            {selected && <span className="ml-2 text-slate-500 font-normal">· {customerLabel(selected)}</span>}
          </div>
          <div className="flex gap-2">
            <button type="button" className="df-btn df-btn--primary text-xs" disabled={!selectedId || scoreMut.isPending} onClick={() => scoreMut.mutate()}>
              {scoreMut.isPending ? 'Calcul…' : 'Calculer score'}
            </button>
            <button type="button" className="df-btn df-btn--ghost text-xs" disabled={!selectedId || approveMut.isPending} onClick={() => approveMut.mutate(false)}>
              Valider et créer contrat
            </button>
            {isDirectorLevel && (
              <button type="button" className="df-btn df-btn--ghost text-xs" disabled={!selectedId || approveMut.isPending} onClick={() => approveMut.mutate(true)}>
                Override directeur
              </button>
            )}
            <button
              type="button"
              className="df-btn df-btn--ghost text-xs text-rose-700 hover:bg-rose-50"
              disabled={!selectedId || rejectMut.isPending}
              onClick={() => { setActionError(null); setRejectOpen((v) => !v); }}
            >
              Rejeter
            </button>
          </div>
        </div>
        {actionError && (
          <div className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">
            {actionError}
          </div>
        )}
        {rejectOpen && selectedId && (
          <div className="space-y-3 rounded-xl border border-rose-200 bg-rose-50/40 p-4">
            <div className="text-xs font-black uppercase tracking-wider text-rose-700">Refuser le dossier</div>
            <div>
              <label className="mb-1 block text-xs font-semibold text-slate-600">Motif du refus</label>
              <select
                className="df-input text-xs"
                value={rejectReason}
                onChange={(e) => setRejectReason(e.target.value)}
              >
                <option value="">— Choisir —</option>
                <option value="score_insuffisant">Score insuffisant</option>
                <option value="revenus_insuffisants">Revenus insuffisants</option>
                <option value="kyc_incomplet">KYC incomplet</option>
                <option value="blacklist">Client sur liste noire</option>
                <option value="endettement_eleve">Endettement élevé</option>
                <option value="autre">Autre</option>
              </select>
            </div>
            <div>
              <label className="mb-1 block text-xs font-semibold text-slate-600">Note analyste</label>
              <textarea
                className="df-input w-full text-xs"
                rows={3}
                placeholder="Contexte libre (visible dans l'audit)."
                value={rejectNote}
                onChange={(e) => setRejectNote(e.target.value)}
              />
            </div>
            <div className="flex gap-2">
              <button
                type="button"
                className="df-btn df-btn--primary bg-rose-600 text-xs hover:bg-rose-700"
                disabled={rejectMut.isPending || !rejectReason}
                onClick={() => rejectMut.mutate()}
              >
                {rejectMut.isPending ? 'Envoi…' : 'Confirmer le refus'}
              </button>
              <button
                type="button"
                className="df-btn df-btn--ghost text-xs"
                onClick={() => setRejectOpen(false)}
              >
                Annuler
              </button>
            </div>
          </div>
        )}

        {!selectedId ? (
          <p className="text-sm text-slate-500">Sélectionnez un dossier pour afficher le score détaillé et l'historique.</p>
        ) : (
          <div className="space-y-3">
            <div className="rounded-xl border border-slate-200 p-4">
              <div className="text-xs uppercase text-slate-500">Dernier score</div>
              <div className="mt-1 flex items-center gap-3">
                <div className="text-2xl font-black text-slate-900">{(latestScoreQ.data as any)?.score ?? '—'}/100</div>
                {(latestScoreQ.data as any)?.risk_band && <StatusBadge label={`Risque ${(latestScoreQ.data as any)?.risk_band}`} tone={(latestScoreQ.data as any)?.risk_band === 'D' ? 'danger' : (latestScoreQ.data as any)?.risk_band === 'C' ? 'warning' : 'success'} />}
              </div>
              <div className="mt-2 text-sm text-slate-600">Décision recommandée : <span className="font-semibold">{recommendationLabel}</span></div>
              <div className="mt-3 grid gap-3 md:grid-cols-2">
                <div>
                  <div className="text-xs font-bold uppercase text-emerald-700">Facteurs positifs</div>
                  <ul className="text-sm text-slate-700">
                    {((latestScoreQ.data as any)?.factors_positive ?? []).map((x: string) => <li key={x}>+ {x}</li>)}
                  </ul>
                </div>
                <div>
                  <div className="text-xs font-bold uppercase text-rose-700">Facteurs négatifs</div>
                  <ul className="text-sm text-slate-700">
                    {((latestScoreQ.data as any)?.factors_negative ?? []).map((x: string) => <li key={x}>- {x}</li>)}
                  </ul>
                </div>
              </div>
            </div>

            <div className="rounded-xl border border-slate-200 p-4">
              <div className="text-xs uppercase text-slate-500">Historique des scores</div>
              <div className="mt-2 space-y-2">
                {(scoreHistoryQ.data ?? []).map((s: any) => (
                  <div key={s.id} className="flex items-center justify-between rounded-lg border border-slate-100 px-3 py-2 text-sm">
                    <span>{formatDate(s.scored_at)}</span>
                    <span className="font-bold">{s.score}/100 · {s.risk_band}</span>
                  </div>
                ))}
              </div>
            </div>
          </div>
        )}
      </div>

      <DrawerPanel open={createOpen} title="Nouveau dossier crédit" onClose={() => setCreateOpen(false)}>
        <NewCreditForm
          submitting={createMut.isPending}
          error={createError}
          onCancel={() => setCreateOpen(false)}
          onSubmit={(p) => { setCreateError(null); createMut.mutate(p); }}
        />
      </DrawerPanel>
    </div>
  );
};

// ─────────────────────────────────────────────────────────────────────────────
// New credit application form
// ─────────────────────────────────────────────────────────────────────────────
const NewCreditForm: React.FC<{
  submitting: boolean;
  error: string | null;
  onCancel: () => void;
  onSubmit: (p: CreateCreditApplicationInput) => void;
}> = ({ submitting, error, onCancel, onSubmit }) => {
  const [customerSearch, setCustomerSearch] = useState('');
  const [customerId, setCustomerId] = useState('');
  const [customerLabel, setCustomerLabel] = useState('');
  const [showList, setShowList] = useState(false);
  const [applicationType, setApplicationType] = useState('LOA');
  const [requestedAmount, setRequestedAmount] = useState<number>(0);
  const [downPayment, setDownPayment] = useState<number>(0);
  const [durationMonths, setDurationMonths] = useState<number>(36);
  const [monthlyIncome, setMonthlyIncome] = useState<number>(0);
  const [monthlyDebt, setMonthlyDebt] = useState<number>(0);

  const customersQ = useQuery({
    queryKey: ['customers-search', customerSearch],
    queryFn: () => listCustomers({ search: customerSearch, per_page: 10 }),
    enabled: customerSearch.length >= 2,
    staleTime: 10_000,
  });

  const canSubmit = !!customerId && requestedAmount > 0 && durationMonths > 0;

  return (
    <form
      className="space-y-4"
      onSubmit={(e) => {
        e.preventDefault();
        if (!canSubmit) return;
        onSubmit({
          customer_id: customerId,
          application_type: applicationType,
          requested_amount: Number(requestedAmount),
          down_payment_amount: Number(downPayment) || undefined,
          requested_duration_months: Number(durationMonths),
          monthly_income: Number(monthlyIncome) || undefined,
          monthly_debt: Number(monthlyDebt) || undefined,
        });
      }}
    >
      {error && <div className="rounded-lg bg-rose-50 p-3 text-sm text-rose-700">{error}</div>}

      <div className="relative">
        <label className="text-xs font-bold uppercase text-slate-500">Client *</label>
        {customerId ? (
          <div className="mt-1 flex items-center justify-between rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
            <span className="text-sm font-semibold text-slate-800">{customerLabel}</span>
            <button
              type="button"
              className="text-xs font-bold text-rose-600"
              onClick={() => {
                setCustomerId('');
                setCustomerLabel('');
                setCustomerSearch('');
              }}
            >
              Changer
            </button>
          </div>
        ) : (
          <>
            <input
              className="df-input mt-1"
              placeholder="Nom ou code client (≥ 2 caractères)…"
              value={customerSearch}
              onChange={(e) => { setCustomerSearch(e.target.value); setShowList(true); }}
            />
            {showList && customersQ.data?.data && customersQ.data.data.length > 0 && (
              <ul className="absolute z-10 mt-1 w-full max-h-60 overflow-auto rounded-lg border border-slate-200 bg-white shadow-lg">
                {customersQ.data.data.map((c) => (
                  <li key={c.id}>
                    <button
                      type="button"
                      className="w-full px-3 py-2 text-left text-sm hover:bg-slate-50"
                      onClick={() => {
                        setCustomerId(c.id);
                        setCustomerLabel(`${c.display_name ?? c.customer_code} · ${c.customer_code}`);
                        setShowList(false);
                      }}
                    >
                      <div className="font-semibold text-slate-800">{c.display_name ?? c.customer_code}</div>
                      <div className="text-xs text-slate-500">{c.customer_code}</div>
                    </button>
                  </li>
                ))}
              </ul>
            )}
          </>
        )}
      </div>

      <div>
        <label className="text-xs font-bold uppercase text-slate-500">Type de dossier *</label>
        <select className="df-input mt-1" value={applicationType} onChange={(e) => setApplicationType(e.target.value)}>
          {APPLICATION_TYPES.map((t) => <option key={t.v} value={t.v}>{t.l}</option>)}
        </select>
      </div>

      <div className="grid gap-3 md:grid-cols-2">
        <div>
          <label className="text-xs font-bold uppercase text-slate-500">Montant demandé (MAD) *</label>
          <input type="number" min="0" step="0.01" className="df-input mt-1" value={requestedAmount} onChange={(e) => setRequestedAmount(Number(e.target.value))} required />
        </div>
        <div>
          <label className="text-xs font-bold uppercase text-slate-500">Durée (mois) *</label>
          <input type="number" min="1" max="120" className="df-input mt-1" value={durationMonths} onChange={(e) => setDurationMonths(Number(e.target.value))} required />
        </div>
        <div>
          <label className="text-xs font-bold uppercase text-slate-500">Apport (MAD)</label>
          <input type="number" min="0" step="0.01" className="df-input mt-1" value={downPayment} onChange={(e) => setDownPayment(Number(e.target.value))} />
        </div>
        <div>
          <label className="text-xs font-bold uppercase text-slate-500">Revenu mensuel (MAD)</label>
          <input type="number" min="0" step="0.01" className="df-input mt-1" value={monthlyIncome} onChange={(e) => setMonthlyIncome(Number(e.target.value))} />
        </div>
        <div>
          <label className="text-xs font-bold uppercase text-slate-500">Mensualités en cours (MAD)</label>
          <input type="number" min="0" step="0.01" className="df-input mt-1" value={monthlyDebt} onChange={(e) => setMonthlyDebt(Number(e.target.value))} />
        </div>
      </div>

      <div className="flex justify-end gap-2">
        <button type="button" className="df-btn df-btn--ghost" onClick={onCancel}>Annuler</button>
        <button type="submit" className="df-btn df-btn--primary" disabled={submitting || !canSubmit}>
          {submitting ? 'Création…' : 'Créer le dossier'}
        </button>
      </div>
    </form>
  );
};
