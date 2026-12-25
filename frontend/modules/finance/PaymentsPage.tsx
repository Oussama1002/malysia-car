import React, { useEffect, useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  allocatePayment,
  createPayment,
  listPayments,
  listInvoices,
  updateChequeStatus,
  PAYMENT_METHOD_LABEL,
  PAYMENT_STATUS_LABEL,
  PAYMENT_TYPE_LABEL,
  paymentStatusTone,
  type Payment,
  type PaymentCreatePayload,
  type PaymentListParams,
  type PaymentMethod,
  type PaymentStatus,
  type PaymentType,
  type Invoice,
} from '@/services/financeApi';
import { apiClient } from '@/services/apiClient';
import { endpoints } from '@/services/endpoints';
import { queryKeys } from '@/services/queryKeys';
import { ApiError } from '@/services/apiError';
import { LinkedAccountingEntryBadge } from '@/modules/accounting/LinkedAccountingEntryBadge';
import { exportApi } from '@/services/exportApi';

/**
 * Unpack any error (including Laravel 422 validation bags and 500 exceptions
 * with a body) into readable text. Falls back to the raw HTTP message.
 */
function extractError(e: unknown): string {
  if (e instanceof ApiError) {
    const body = e.body as { message?: string; error?: string; errors?: Record<string, string[]>; exception?: string; file?: string; line?: number } | null;
    const parts: string[] = [];
    if (body?.message) parts.push(body.message);
    if (body?.error) parts.push(body.error);
    if (body?.errors) {
      for (const list of Object.values(body.errors)) {
        if (Array.isArray(list)) for (const m of list) parts.push(String(m));
      }
    }
    // Include exception class + file:line so a 500 tells the user what actually broke
    if (body?.exception) {
      const loc = body.file ? ` @ ${String(body.file).split(/[\\/]/).pop()}:${body.line ?? '?'}` : '';
      parts.push(`${body.exception}${loc}`);
    }
    if (parts.length === 0) parts.push(e.message || `HTTP ${e.status}`);
    return Array.from(new Set(parts)).join(' · ');
  }
  if (e instanceof Error) return e.message;
  return String(e);
}

/* ── French status labels ──────────────────────────────────────────── */

const CONTRACT_STATUS_FR: Record<string, string> = {
  draft: 'Brouillon', active: 'Actif', signed: 'Signé', pending: 'En attente',
  approved: 'Approuvé', rejected: 'Rejeté', expired: 'Expiré', closed: 'Clôturé',
  terminated: 'Résilié', completed: 'Terminé', cancelled: 'Annulé', suspended: 'Suspendu',
};
const RESERVATION_STATUS_FR: Record<string, string> = {
  reserved: 'Réservée', confirmed: 'Confirmée', picked_up: 'En cours',
  returned: 'Retournée', cancelled: 'Annulée', no_show: 'Non présenté',
  completed: 'Terminée', pending: 'En attente',
};
const INVOICE_STATUS_FR: Record<string, string> = {
  draft: 'Brouillon', issued: 'Émise', sent: 'Envoyée', paid: 'Payée', partial: 'Partielle',
  overdue: 'En retard', cancelled: 'Annulée', credited: 'Avoir',
};
import { DataTable } from '@/modules/shared/components/DataTable';
import { StatusBadge } from '@/modules/shared/components/StatusBadge';
import { DrawerPanel } from '@/modules/shared/components/DrawerPanel';
import { formatCurrencyMad, formatDate } from '@/modules/shared/formatters';
import { DateField } from '@/modules/shared/components/DateField';
import { useChequeDuplicate } from '@/modules/shared/hooks/useChequeDuplicate';

/* ── Types used by data loading ─────────────────────────────────────── */

interface CustomerMin {
  id: string;
  display_name?: string | null;
  customer_code?: string | null;
  is_blacklisted?: boolean;
  individual_profile?: { first_name?: string | null; last_name?: string | null } | null;
  company_profile?: { legal_name?: string | null; trade_name?: string | null } | null;
}
interface ContractMin {
  id: string | number;
  reference: string;
  type: string;
  status: string;
}
interface ReservationMin {
  id: string;
  reservation_number: string;
  status: string;
}
interface InvoiceMin {
  id: string;
  invoice_number: string;
  status: string;
  total_amount_mad: number;
}

interface ApiListResponse<T> {
  data: T[];
  meta?: unknown;
}

/* ── Page ────────────────────────────────────────────────────────────── */

export const PaymentsPage: React.FC = () => {
  const qc = useQueryClient();
  const [filters, setFilters] = useState<PaymentListParams>({ page: 1, per_page: 25 });
  const [search, setSearch] = useState('');
  const [createOpen, setCreateOpen] = useState(false);
  const [allocateOpenPayment, setAllocateOpenPayment] = useState<Payment | null>(null);
  const [detailOpenPayment, setDetailOpenPayment] = useState<Payment | null>(null);
  const [error, setError] = useState<string | null>(null);

  const listQ = useQuery({
    queryKey: ['payments', filters, search],
    queryFn: () => listPayments({ ...filters, search: search || undefined }),
  });

  const createMut = useMutation({
    mutationFn: (p: PaymentCreatePayload) => createPayment(p),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['payments'] });
      setCreateOpen(false);
    },
    onError: (e) => setError(extractError(e)),
  });

  const allocateMut = useMutation({
    mutationFn: (p: {
      id: string;
      allocations: Array<{ invoice_id?: string; contract_installment_id?: string; amount_allocated: number }>;
    }) => allocatePayment(p.id, { allocations: p.allocations }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['payments'] });
      setAllocateOpenPayment(null);
    },
    onError: (e) => setError(extractError(e)),
  });

  const rows = listQ.data?.data ?? [];
  const meta = listQ.data?.meta;

  return (
    <div className="space-y-6">
      <header className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-black text-slate-900">Paiements</h1>
        </div>
        <div className="flex items-center gap-2">
          <button
            type="button"
            className="df-btn df-btn--ghost"
            title="Exporter la liste filtrée au format Excel"
            onClick={() =>
              exportApi
                .payments({
                  search: search || undefined,
                  status: filters.status ?? undefined,
                  payment_method: filters.payment_method ?? undefined,
                  payment_type: filters.payment_type ?? undefined,
                  payment_direction: filters.payment_direction ?? undefined,
                  from: filters.from ?? undefined,
                  to: filters.to ?? undefined,
                  branch_id: filters.branch_id ?? undefined,
                  customer_id: filters.customer_id ?? undefined,
                  contract_id: filters.contract_id ?? undefined,
                  reservation_id: filters.reservation_id ?? undefined,
                })
                .catch((e) => setError(e instanceof Error ? e.message : String(e)))
            }
          >
            Exporter Excel
          </button>
          <button
            type="button"
            className="df-btn df-btn--primary"
            onClick={() => {
              setError(null);
              setCreateOpen(true);
            }}
          >
            + Nouveau paiement
          </button>
        </div>
      </header>

      {/* ── Filters ──────────────────────────────────────────────── */}
      <div className="df-card">
        <div className="df-card__body grid gap-3 md:grid-cols-3 lg:grid-cols-4">
          <input
            placeholder="Rechercher (numéro, référence)..."
            className="df-input md:col-span-2"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
          />
          <select
            className="df-input"
            value={filters.status ?? ''}
            onChange={(e) =>
              setFilters((f) => ({
                ...f,
                status: (e.target.value || undefined) as PaymentStatus | undefined,
                page: 1,
              }))
            }
          >
            <option value="">Statut: tous</option>
            {(Object.entries(PAYMENT_STATUS_LABEL) as [PaymentStatus, string][]).map(([k, l]) => (
              <option key={k} value={k}>
                {l}
              </option>
            ))}
          </select>
          <select
            className="df-input"
            value={filters.payment_method ?? ''}
            onChange={(e) =>
              setFilters((f) => ({
                ...f,
                payment_method: (e.target.value || undefined) as PaymentMethod | undefined,
                page: 1,
              }))
            }
          >
            <option value="">Mode: tous</option>
            {(Object.entries(PAYMENT_METHOD_LABEL) as [PaymentMethod, string][]).map(([k, l]) => (
              <option key={k} value={k}>
                {l}
              </option>
            ))}
          </select>
          <select
            className="df-input"
            value={filters.payment_type ?? ''}
            onChange={(e) =>
              setFilters((f) => ({
                ...f,
                payment_type: (e.target.value || undefined) as PaymentType | undefined,
                page: 1,
              }))
            }
          >
            <option value="">Type: tous</option>
            {(Object.entries(PAYMENT_TYPE_LABEL) as [PaymentType, string][]).map(([k, l]) => (
              <option key={k} value={k}>
                {l}
              </option>
            ))}
          </select>
          <select
            className="df-input"
            value={filters.payment_direction ?? ''}
            onChange={(e) =>
              setFilters((f) => ({
                ...f,
                payment_direction: (e.target.value || undefined) as 'incoming' | 'outgoing' | undefined,
                page: 1,
              }))
            }
          >
            <option value="">Sens: tous</option>
            <option value="incoming">Entrant</option>
            <option value="outgoing">Sortant</option>
          </select>
          <div className="flex items-center gap-2">
            <label className="whitespace-nowrap text-xs font-semibold text-slate-600">Du</label>
            <div className="w-40">
              <DateField
                value={filters.from ?? ''}
                onChange={(v) =>
                  setFilters((f) => ({
                    ...f,
                    from: v || undefined,
                    page: 1,
                  }))
                }
              />
            </div>
          </div>
          <div className="flex items-center gap-2">
            <label className="whitespace-nowrap text-xs font-semibold text-slate-600">Au</label>
            <div className="w-40">
              <DateField
                value={filters.to ?? ''}
                onChange={(v) =>
                  setFilters((f) => ({
                    ...f,
                    to: v || undefined,
                    page: 1,
                  }))
                }
              />
            </div>
          </div>
        </div>
      </div>

      {/* ── Table ────────────────────────────────────────────────── */}
      <DataTable<Payment>
        loading={listQ.isLoading}
        rows={rows}
        rowKey={(r) => r.id}
        emptyTitle="Aucun paiement"
        columns={[
          {
            key: 'number',
            header: 'N°',
            render: (r) => (
              <div>
                <div className="font-mono font-bold text-slate-900">{r.payment_number}</div>
                <div className="text-xs text-slate-500">{r.external_reference ?? ''}</div>
              </div>
            ),
          },
          {
            key: 'customer',
            header: 'Client',
            render: (r) => r.customer?.full_name ?? r.customer?.customer_code ?? '—',
          },
          {
            key: 'type',
            header: 'Type',
            render: (r) =>
              r.payment_type ? (PAYMENT_TYPE_LABEL[r.payment_type] ?? r.payment_type) : '—',
          },
          { key: 'method', header: 'Mode', render: (r) => PAYMENT_METHOD_LABEL[r.payment_method] ?? r.payment_method },
          { key: 'date', header: 'Date', render: (r) => formatDate(r.payment_date) },
          { key: 'amount', header: 'Montant', render: (r) => formatCurrencyMad(Number(r.amount)) },
          {
            key: 'status',
            header: 'Statut',
            render: (r) => {
              const raw = (r.status ?? '').toString().toLowerCase();
              const alloc = Number(r.amount_allocated ?? 0);
              const total = Number(r.amount ?? 0);
              // Derive a display status when the backend value is empty or unrecognised.
              const derived: 'allocated' | 'partial' | 'received' | 'refunded' | 'reversed' =
                raw === 'refunded' ? 'refunded'
                : raw === 'reversed' ? 'reversed'
                : total > 0 && alloc >= total ? 'allocated'
                : alloc > 0 ? 'partial'
                : 'received';
              const labelMap: Record<string, string> = { ...PAYMENT_STATUS_LABEL, partial: 'Partiel' };
              const toneMap: Record<string, 'success' | 'info' | 'warning' | 'danger'> = {
                allocated: 'success',
                partial: 'warning',
                received: 'info',
                refunded: 'warning',
                reversed: 'danger',
              };
              return <StatusBadge label={labelMap[derived]} tone={toneMap[derived]} />;
            },
          },
          {
            key: 'cheque',
            header: 'Chèque',
            render: (r) => {
              const method = String(r.payment_method ?? '').toLowerCase();
              if (method !== 'check' && method !== 'cheque') return <span className="text-slate-300">—</span>;
              const s = String(r.cheque_status ?? 'pending');
              const tone = s === 'cleared' ? 'success' : s === 'bounced' ? 'danger' : 'warning';
              const label = s === 'cleared' ? 'Encaissé' : s === 'bounced' ? 'Rejeté' : 'En attente';
              return <StatusBadge label={label} tone={tone} />;
            },
          },
          {
            key: 'actions',
            header: '',
            render: (r) => (
              <div className="flex items-center gap-2">
                <button
                  type="button"
                  className="df-btn df-btn--ghost text-xs"
                  onClick={() => setDetailOpenPayment(r)}
                >
                  Détail
                </button>
                {Number(r.amount_unallocated) > 0 && (
                  <button
                    type="button"
                    className="df-btn df-btn--ghost text-xs"
                    onClick={() => {
                      setError(null);
                      setAllocateOpenPayment(r);
                    }}
                  >
                    Allouer
                  </button>
                )}
              </div>
            ),
          },
        ]}
      />

      {/* ── Pagination ───────────────────────────────────────────── */}
      {meta && meta.last_page > 1 && (
        <div className="flex items-center justify-center gap-2">
          <button
            className="df-btn df-btn--ghost disabled:opacity-40"
            disabled={(filters.page ?? 1) <= 1}
            onClick={() => setFilters((f) => ({ ...f, page: Math.max(1, (f.page ?? 1) - 1) }))}
          >
            &larr; Précédent
          </button>
          <span className="text-xs font-semibold text-slate-600">
            Page {meta.current_page} / {meta.last_page} &middot; {meta.total} paiements
          </span>
          <button
            className="df-btn df-btn--ghost disabled:opacity-40"
            disabled={(filters.page ?? 1) >= meta.last_page}
            onClick={() => setFilters((f) => ({ ...f, page: (f.page ?? 1) + 1 }))}
          >
            Suivant &rarr;
          </button>
        </div>
      )}

      {/* ── Detail drawer ────────────────────────────────────────── */}
      <DrawerPanel
        open={!!detailOpenPayment}
        title={`Paiement ${detailOpenPayment?.payment_number ?? ''}`}
        onClose={() => setDetailOpenPayment(null)}
      >
        {detailOpenPayment && (
          <PaymentDetailView
            payment={detailOpenPayment}
            onClose={() => setDetailOpenPayment(null)}
            onChanged={(p) => {
              qc.invalidateQueries({ queryKey: ['payments'] });
              setDetailOpenPayment(p);
            }}
          />
        )}
      </DrawerPanel>

      {/* ── Create drawer ────────────────────────────────────────── */}
      <DrawerPanel open={createOpen} title="Nouveau paiement client" onClose={() => setCreateOpen(false)}>
        <PaymentForm
          submitting={createMut.isPending}
          error={error}
          onCancel={() => setCreateOpen(false)}
          onSubmit={(p) => {
            setError(null);
            createMut.mutate(p);
          }}
        />
      </DrawerPanel>

      {/* ── Allocate drawer ──────────────────────────────────────── */}
      <DrawerPanel
        open={!!allocateOpenPayment}
        title={`Allouer ${allocateOpenPayment?.payment_number ?? ''}`}
        onClose={() => setAllocateOpenPayment(null)}
      >
        {allocateOpenPayment && (
          <AllocateForm
            payment={allocateOpenPayment}
            submitting={allocateMut.isPending}
            error={error}
            onCancel={() => setAllocateOpenPayment(null)}
            onSubmit={(allocs) => allocateMut.mutate({ id: allocateOpenPayment.id, allocations: allocs })}
          />
        )}
      </DrawerPanel>
    </div>
  );
};

/* ════════════════════════════════════════════════════════════════════════ */
/* Payment creation form                                                   */
/* ════════════════════════════════════════════════════════════════════════ */

interface ChequeOcrResult {
  document_id?: string | null;
  check_number?: string;
  bank?: string;
  check_date?: string;
  amount?: number;
  existing_payment?: {
    payment_id: string;
    payment_number: string;
    amount: number;
    payment_date?: string | null;
    bank?: string | null;
    status?: string | null;
  } | null;
}

/**
 * Send a cheque image/PDF to the OCR endpoint and return the extracted fields.
 * Uses apiClient so the request carries the real auth token (df_session) and
 * the configured API base — the previous inline fetch read a non-existent
 * "auth_token" key and hit a hardcoded URL, causing "Unauthenticated".
 */
async function scanCheque(file: File): Promise<ChequeOcrResult> {
  const fd = new FormData();
  fd.append('file', file);
  const res = await apiClient<{ data?: ChequeOcrResult }>('/v1/cheque-ocr', {
    method: 'POST',
    body: fd,
  });
  return res.data ?? {};
}

/* ────────────────────────────────────────────────────────────────────────
   Payment detail view — full payment info + cheque status management.
   ──────────────────────────────────────────────────────────────────────── */

const PaymentDetailView: React.FC<{
  payment: Payment;
  onClose: () => void;
  onChanged: (p: Payment) => void;
}> = ({ payment, onClose, onChanged }) => {
  const qc = useQueryClient();
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<string | null>(null);
  const [bounceReason, setBounceReason] = useState('');

  const isCheque = ['check', 'cheque'].includes(String(payment.payment_method ?? '').toLowerCase());
  const chequeStatus = String(payment.cheque_status ?? 'pending');

  const setCheque = async (
    status: 'pending' | 'cleared' | 'bounced',
    reason?: string,
  ) => {
    setBusy(true); setErr(null);
    try {
      const res = await updateChequeStatus(payment.id, {
        cheque_status: status,
        ...(status === 'cleared' ? { cashed_at: new Date().toISOString() } : {}),
        ...(status === 'bounced' ? { bounce_reason: reason || undefined } : {}),
      });
      // Refresh every list that could be showing this payment (paiements page,
      // reservation payments tab, dashboards, treasury...).
      qc.invalidateQueries({ queryKey: ['payments'] });
      qc.invalidateQueries({ queryKey: ['reservation'] });
      qc.invalidateQueries({ queryKey: ['invoices'] });
      // A bounced cheque removes the payment entirely — close the drawer.
      if (status === 'bounced') {
        onClose();
        return;
      }
      onChanged(res.data);
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Erreur');
    } finally {
      setBusy(false);
    }
  };

  const alloc = Number(payment.amount_allocated ?? 0);
  const total = Number(payment.amount ?? 0);
  const unalloc = Number(payment.amount_unallocated ?? 0);

  const Row = ({ label, value }: { label: string; value: React.ReactNode }) => (
    <div className="grid grid-cols-3 gap-3 border-b border-slate-100 py-2 last:border-b-0">
      <div className="text-xs font-bold uppercase tracking-wider text-slate-500">{label}</div>
      <div className="col-span-2 text-sm font-semibold text-slate-800">{value ?? '—'}</div>
    </div>
  );

  return (
    <div className="space-y-5">
      {/* Header */}
      <div className="rounded-2xl bg-gradient-to-br from-indigo-500 to-indigo-700 p-5 text-white">
        <div className="text-[11px] font-bold uppercase tracking-widest opacity-80">Montant</div>
        <div className="mt-1 text-3xl font-black">{formatCurrencyMad(total)}</div>
        <div className="mt-2 text-xs opacity-90">
          Alloué : <span className="font-bold">{formatCurrencyMad(alloc)}</span>
          {' · '}Non alloué : <span className="font-bold">{formatCurrencyMad(unalloc)}</span>
        </div>
      </div>

      {/* Cheque management */}
      {isCheque && (
        <div className="rounded-2xl border border-amber-200 bg-amber-50 p-4">
          <div className="mb-3 flex items-center justify-between">
            <div className="text-sm font-black text-amber-900">Gestion du chèque</div>
            <StatusBadge
              label={chequeStatus === 'cleared' ? 'Encaissé' : chequeStatus === 'bounced' ? 'Rejeté' : 'En attente'}
              tone={chequeStatus === 'cleared' ? 'success' : chequeStatus === 'bounced' ? 'danger' : 'warning'}
            />
          </div>
          <div className="mb-3 grid grid-cols-2 gap-2 text-xs">
            <div><span className="font-bold text-amber-800">N° chèque :</span> <span className="text-slate-800">{payment.check_number ?? '—'}</span></div>
            <div><span className="font-bold text-amber-800">Banque :</span> <span className="text-slate-800">{payment.check_bank ?? '—'}</span></div>
            <div><span className="font-bold text-amber-800">Date chèque :</span> <span className="text-slate-800">{payment.check_date ? formatDate(payment.check_date) : '—'}</span></div>
            {payment.cheque_cashed_at && (
              <div><span className="font-bold text-amber-800">Encaissé le :</span> <span className="text-slate-800">{formatDate(payment.cheque_cashed_at)}</span></div>
            )}
            {payment.cheque_bounce_reason && (
              <div className="col-span-2"><span className="font-bold text-amber-800">Motif de rejet :</span> <span className="italic text-rose-700">{payment.cheque_bounce_reason}</span></div>
            )}
          </div>

          {chequeStatus !== 'cleared' && (
            <button
              type="button"
              disabled={busy}
              onClick={() => setCheque('cleared')}
              className="w-full rounded-xl bg-emerald-600 py-2.5 text-xs font-black uppercase tracking-wider text-white shadow-sm hover:bg-emerald-700 disabled:opacity-50"
            >
              ✓ Marquer comme encaissé
            </button>
          )}
          {chequeStatus === 'cleared' && (
            <button
              type="button"
              disabled={busy}
              onClick={() => setCheque('pending')}
              className="w-full rounded-xl border border-amber-300 bg-white py-2.5 text-xs font-black uppercase tracking-wider text-amber-800 hover:bg-amber-100 disabled:opacity-50"
            >
              ↩ Revenir en attente
            </button>
          )}
          {chequeStatus !== 'bounced' && (
            <div className="mt-2">
              <input
                type="text"
                className="mb-2 w-full rounded-xl border border-slate-200 px-3 py-2 text-xs"
                placeholder="Motif de rejet (optionnel)"
                value={bounceReason}
                onChange={(e) => setBounceReason(e.target.value)}
              />
              <button
                type="button"
                disabled={busy}
                onClick={() => setCheque('bounced', bounceReason)}
                className="w-full rounded-xl border border-rose-300 bg-white py-2.5 text-xs font-black uppercase tracking-wider text-rose-700 hover:bg-rose-50 disabled:opacity-50"
              >
                ✗ Marquer comme rejeté
              </button>
            </div>
          )}
          {err && <div className="mt-2 text-xs font-semibold text-rose-700">{err}</div>}
        </div>
      )}

      {/* Details */}
      <div className="rounded-2xl border border-slate-200 bg-white p-4">
        <div className="mb-2 text-xs font-black uppercase tracking-widest text-slate-500">Détails</div>
        <Row label="N° paiement" value={<span className="font-mono">{payment.payment_number}</span>} />
        <Row label="Date" value={formatDate(payment.payment_date)} />
        <Row label="Client" value={payment.customer?.full_name ?? payment.customer?.customer_code ?? '—'} />
        <Row label="Type" value={payment.payment_type ? (PAYMENT_TYPE_LABEL[payment.payment_type] ?? payment.payment_type) : '—'} />
        <Row label="Mode" value={PAYMENT_METHOD_LABEL[payment.payment_method] ?? payment.payment_method} />
        <Row label="Sens" value={payment.payment_direction === 'incoming' ? 'Entrant (encaissement)' : 'Sortant (remboursement)'} />
        <Row label="Devise" value={payment.currency_code ?? 'MAD'} />
        {payment.external_reference && <Row label="Référence" value={payment.external_reference} />}
        {payment.notes && <Row label="Notes" value={<span className="italic">{payment.notes}</span>} />}
      </div>

      {/* Linked accounting entry */}
      <LinkedAccountingEntryBadge sourceType="payment" sourceId={String(payment.id)} />

      {/* Allocations */}
      {payment.allocations && payment.allocations.length > 0 && (
        <div className="rounded-2xl border border-slate-200 bg-white p-4">
          <div className="mb-2 text-xs font-black uppercase tracking-widest text-slate-500">Allocations ({payment.allocations.length})</div>
          <div className="space-y-2">
            {payment.allocations.map((a: any) => (
              <div key={a.id} className="flex items-center justify-between rounded-lg bg-slate-50 px-3 py-2 text-xs">
                <div className="font-semibold text-slate-800">
                  {a.invoice?.invoice_number ?? a.invoice_id?.slice(0, 8) ?? '—'}
                </div>
                <div className="font-bold text-emerald-700">{formatCurrencyMad(Number(a.amount_allocated))}</div>
              </div>
            ))}
          </div>
        </div>
      )}

      <div className="flex justify-end gap-2 pt-2">
        <button type="button" onClick={onClose} className="df-btn df-btn--ghost">Fermer</button>
      </div>
    </div>
  );
};

export const PaymentForm: React.FC<{
  submitting: boolean;
  error: string | null;
  onCancel: () => void;
  onSubmit: (p: PaymentCreatePayload) => void;
  initialValues?: Partial<PaymentCreatePayload>;
  /** When the form is opened for a specific reservation, its remaining balance
   *  (total − déjà payé). Shown as "Solde à payer" instead of the customer's
   *  global invoiced balance, so already-paid amounts on this reservation are
   *  reflected. */
  reservationBalance?: number;
  /** Reservation's vehicle id — used to auto-select the matching contract
   *  (same customer + vehicle), since there's no stored reservation→contract link. */
  reservationVehicleId?: string;
  /** Reservation's invoice id (from the reservation detail) — auto-selected in
   *  the Facture dropdown when present. */
  reservationInvoiceId?: string;
}> = ({ submitting, error, onCancel, onSubmit, initialValues, reservationBalance, reservationVehicleId, reservationInvoiceId }) => {
  const [form, setForm] = useState<PaymentCreatePayload>({
    customer_id: initialValues?.customer_id ?? '',
    contract_id: initialValues?.contract_id,
    reservation_id: initialValues?.reservation_id,
    invoice_id: initialValues?.invoice_id,
    payment_method: initialValues?.payment_method ?? 'cash',
    payment_type: initialValues?.payment_type ?? undefined,
    amount: initialValues?.amount ?? 0,
    payment_date: initialValues?.payment_date ?? new Date().toISOString().slice(0, 16),
  });
  const [chequeScanning, setChequeScanning] = useState(false);
  const [chequeOcrError, setChequeOcrError] = useState<string | null>(null);
  const [chequeDuplicate, setChequeDuplicate] = useState<NonNullable<ChequeOcrResult['existing_payment']> | null>(null);
  const [chequeNotice, setChequeNotice] = useState<string | null>(null);
  // Le numéro saisi a-t-il déjà servi ? Vérifié pendant la frappe.
  const chequeAlreadyUsed = useChequeDuplicate(form.check_number, form.check_bank);

  const applyChequeScan = async (file: File) => {
    setChequeScanning(true);
    setChequeOcrError(null);
    setChequeNotice(null);
    setChequeDuplicate(null);
    try {
      const data = await scanCheque(file);
      // Refuse to prefill and warn the user when the scanned cheque already
      // backs a live payment. The user can still enter another cheque number
      // manually — the guard fires again on server-side submit.
      if (data.existing_payment) {
        setChequeDuplicate(data.existing_payment);
        return;
      }
      if (!data.check_number && !data.bank && !data.check_date && data.amount == null) {
        setChequeOcrError('Rien n\'a pu être lu sur ce chèque. Saisissez les champs manuellement.');
        return;
      }
      setForm((f) => ({
        ...f,
        check_number: data.check_number ?? f.check_number,
        check_bank: data.bank ?? f.check_bank,
        check_date: data.check_date ?? f.check_date,
        amount: data.amount ?? f.amount,
        // Garde le scan stocké : il sera attaché au paiement comme preuve.
        cheque_document_id: data.document_id ?? f.cheque_document_id,
      }));
      // A handwritten amount is often unreadable — name what is left to fill
      // so nobody submits a cheque with a field silently empty.
      const missing = [
        data.amount == null ? 'le montant' : null,
        !data.check_number ? 'le n° de chèque' : null,
        !data.bank ? 'la banque' : null,
        !data.check_date ? 'la date du chèque' : null,
      ].filter(Boolean);
      if (missing.length > 0) {
        setChequeNotice(`Saisissez manuellement ${missing.join(', ')} : l'OCR n'a pas pu le lire.`);
      }
    } catch (err) {
      setChequeOcrError(err instanceof Error ? err.message : 'Échec du scan OCR');
    } finally {
      setChequeScanning(false);
    }
  };

  /* ── Load catalogue data ──────────────────────────────────────── */

  const customersQ = useQuery({
    queryKey: queryKeys.customers.all,
    queryFn: async () =>
      (await apiClient<ApiListResponse<CustomerMin>>(endpoints.customers.list)).data,
  });

  const contractsQ = useQuery({
    queryKey: queryKeys.contracts.all,
    queryFn: async () =>
      (await apiClient<ApiListResponse<ContractMin>>(endpoints.contracts.list)).data,
  });

  const reservationsQ = useQuery({
    queryKey: queryKeys.reservations,
    queryFn: async () =>
      (await apiClient<ApiListResponse<ReservationMin>>(endpoints.reservations.list)).data,
  });

  const invoicesQ = useQuery({
    queryKey: ['invoices', 'all'],
    queryFn: async () => {
      const r = await listInvoices({ per_page: 200 });
      return r.data;
    },
  });

  const customers = (customersQ.data ?? []).filter((c) => !c.is_blacklisted);
  const contracts = contractsQ.data ?? [];
  const reservations = reservationsQ.data ?? [];
  const invoices = invoicesQ.data ?? [];

  /* Filter contracts/reservations/invoices by selected customer */
  const filteredContracts = useMemo(() => {
    if (!form.customer_id) return contracts;
    return contracts.filter(
      (c) =>
        (c as unknown as { customerId?: string; clientId?: string; customer_id?: string }).customerId === form.customer_id ||
        (c as unknown as { customerId?: string; clientId?: string; customer_id?: string }).clientId === form.customer_id ||
        (c as unknown as { customerId?: string; clientId?: string; customer_id?: string }).customer_id === form.customer_id,
    );
  }, [contracts, form.customer_id]);

  const filteredReservations = useMemo(() => {
    if (!form.customer_id) return reservations;
    return reservations.filter((r) => r.id && (r as unknown as { customer_id?: string }).customer_id === form.customer_id);
  }, [reservations, form.customer_id]);

  const filteredInvoices = useMemo(() => {
    if (!form.customer_id) return invoices;
    return invoices.filter(
      (inv) => (inv as unknown as { customer_id?: string }).customer_id === form.customer_id,
    );
  }, [invoices, form.customer_id]);

  /* ── Load customer balance & wallet when a client is selected ──── */

  const balanceQ = useQuery({
    queryKey: ['customer-balance', form.customer_id],
    queryFn: async () =>
      (await apiClient<{ data: { total_due: number; total_paid: number; total_invoiced: number; overdue_amount: number; currency_code: string } }>(`/v1/customers/${form.customer_id}/balance`)).data,
    enabled: !!form.customer_id,
  });

  const walletQ = useQuery({
    queryKey: ['customer-wallet', form.customer_id],
    queryFn: async () =>
      (await apiClient<{ data: { balance: number; currency_code: string } }>(`/v1/customers/${form.customer_id}/wallet`)).data,
    enabled: !!form.customer_id,
  });

  const set = <K extends keyof PaymentCreatePayload>(field: K, value: PaymentCreatePayload[K]) =>
    setForm((f) => ({ ...f, [field]: value }));

  // When opened from a reservation, auto-select the matching contract. There is
  // no stored reservation→contract link. A contract generated from the
  // reservation shares the customer; the vehicle can differ after a vehicle
  // SWAP, so it's only a tiebreaker. We match by customer, EXCLUDE cancelled/
  // dead contracts, prefer a live contract on the reservation's vehicle, and
  // never fall back to a cancelled one.
  useEffect(() => {
    if (!form.customer_id || form.contract_id) return;
    const all = (contractsQ.data as Array<ContractMin & { customerId?: string; vehicleId?: string; startDate?: string }> | undefined) ?? [];
    const dead = ['cancelled', 'terminated', 'rejected', 'expired', 'closed', 'completed'];
    const live = all.filter((c) => c.customerId === form.customer_id && !dead.includes(String(c.status).toLowerCase()));
    if (live.length === 0) return; // no live contract → leave unselected
    const vehicleMatch = reservationVehicleId ? live.filter((c) => c.vehicleId === reservationVehicleId) : [];
    const pool = vehicleMatch.length > 0 ? vehicleMatch : live;
    const rank = (s: string): number =>
      ({ active: 0, approved: 1, signed: 2, pending: 3, draft: 4 } as Record<string, number>)[String(s).toLowerCase()] ?? 9;
    pool.sort((a, b) => {
      const r = rank(a.status) - rank(b.status);
      if (r !== 0) return r;
      return String(b.startDate ?? '').localeCompare(String(a.startDate ?? '')); // most recent first
    });
    setForm((f) => ({ ...f, contract_id: String(pool[0].id) }));
  }, [contractsQ.data, reservationVehicleId, form.customer_id, form.contract_id]);

  // Auto-select the reservation's invoice (resolved by the reservation detail).
  useEffect(() => {
    if (reservationInvoiceId && !form.invoice_id) {
      setForm((f) => ({ ...f, invoice_id: reservationInvoiceId }));
    }
  }, [reservationInvoiceId, form.invoice_id]);

  return (
    <form
      className="space-y-4"
      onSubmit={(e) => {
        e.preventDefault();
        onSubmit({
          ...form,
          // Horodaté à l'enregistrement : le formulaire peut rester ouvert.
          payment_date: new Date().toISOString().slice(0, 16),
          payment_direction: 'incoming',
        });
      }}
    >
      {error && <div className="rounded-lg bg-rose-50 p-3 text-sm text-rose-700">{error}</div>}

      {/* ── Client ───────────────────────────────────────────── */}
      <div>
        <label className="text-xs font-bold uppercase text-slate-500">Client *</label>
        <select
          className="df-input mt-1 w-full"
          value={form.customer_id}
          onChange={(e) => set('customer_id', e.target.value)}
          required
        >
          <option value="">-- Sélectionner un client --</option>
          {customers.map((c) => {
            const name = c.display_name
              ?? (c.individual_profile ? `${c.individual_profile.first_name ?? ''} ${c.individual_profile.last_name ?? ''}`.trim() : null)
              ?? c.company_profile?.trade_name
              ?? c.company_profile?.legal_name
              ?? '—';
            return (
              <option key={c.id} value={c.id}>
                {c.customer_code ?? '—'} — {name}
              </option>
            );
          })}
        </select>
      </div>

      {/* ── Solde & Avoir when client is selected ─────────────── */}
      {form.customer_id && (
        <div className="grid gap-3 md:grid-cols-2">
          <div className="rounded-lg border border-slate-200 bg-slate-50 p-3">
            <div className="text-xs font-bold uppercase text-slate-500">
              {reservationBalance !== undefined ? 'Restant sur la réservation' : 'Solde à payer'}
            </div>
            {reservationBalance !== undefined ? (
              // Reservation-specific remaining = total − déjà payé (accounts for
              // earlier payments on this reservation).
              <div className="mt-1">
                <span className={`text-lg font-black ${reservationBalance > 0 ? 'text-rose-600' : 'text-emerald-600'}`}>
                  {formatCurrencyMad(reservationBalance)}
                </span>
              </div>
            ) : balanceQ.isLoading ? (
              <div className="mt-1 text-sm text-slate-400">Chargement...</div>
            ) : balanceQ.data ? (
              <div className="mt-1">
                <span className={`text-lg font-black ${Number(balanceQ.data.total_due) > 0 ? 'text-rose-600' : 'text-emerald-600'}`}>
                  {formatCurrencyMad(Number(balanceQ.data.total_due))}
                </span>
                {Number(balanceQ.data.overdue_amount) > 0 && (
                  <span className="ml-2 text-xs font-semibold text-rose-500">
                    dont {formatCurrencyMad(Number(balanceQ.data.overdue_amount))} en retard
                  </span>
                )}
              </div>
            ) : (
              <div className="mt-1 text-sm text-slate-400">—</div>
            )}
          </div>
          <div className="rounded-lg border border-slate-200 bg-slate-50 p-3">
            <div className="text-xs font-bold uppercase text-slate-500">Avoir (Wallet)</div>
            {walletQ.isLoading ? (
              <div className="mt-1 text-sm text-slate-400">Chargement...</div>
            ) : walletQ.data ? (
              <div className="mt-1">
                <span className={`text-lg font-black ${Number(walletQ.data.balance) > 0 ? 'text-emerald-600' : 'text-slate-400'}`}>
                  {formatCurrencyMad(Number(walletQ.data.balance))}
                </span>
                {Number(walletQ.data.balance) > 0 && (
                  <span className="ml-2 text-xs text-emerald-600">disponible</span>
                )}
              </div>
            ) : (
              <div className="mt-1 text-sm text-slate-400">0,00 MAD</div>
            )}
          </div>
        </div>
      )}

      {/* ── Contrat / Réservation / Facture (chacun sur sa ligne) ── */}
      <div className="grid gap-3 grid-cols-1">
        <div>
          <label className="text-xs font-bold uppercase text-slate-500">Contrat</label>
          <select
            className="df-input mt-1 w-full"
            value={form.contract_id ?? ''}
            onChange={(e) => set('contract_id', e.target.value || undefined)}
          >
            <option value="">-- Aucun --</option>
            {filteredContracts.map((c) => (
              <option key={String(c.id)} value={String(c.id)}>
                {c.reference ?? (c as any).contract_number ?? c.id} — {CONTRACT_STATUS_FR[String(c.status).toLowerCase()] ?? c.status}
              </option>
            ))}
          </select>
        </div>
        <div>
          <label className="text-xs font-bold uppercase text-slate-500">Réservation</label>
          <select
            className="df-input mt-1 w-full"
            value={form.reservation_id ?? ''}
            onChange={(e) => set('reservation_id', e.target.value || undefined)}
          >
            <option value="">-- Aucune --</option>
            {filteredReservations.map((r) => (
              <option key={r.id} value={r.id}>
                {r.reservation_number} — {RESERVATION_STATUS_FR[r.status] ?? r.status}
              </option>
            ))}
          </select>
        </div>
        <div>
          <label className="text-xs font-bold uppercase text-slate-500">Facture</label>
          <select
            className="df-input mt-1 w-full"
            value={form.invoice_id ?? ''}
            onChange={(e) => set('invoice_id', e.target.value || undefined)}
          >
            <option value="">-- Aucune --</option>
            {filteredInvoices.map((inv) => {
              const amt = Number((inv as any).total_amount ?? inv.total_amount_mad);
              return (
                <option key={inv.id} value={inv.id}>
                  {inv.invoice_number} — {INVOICE_STATUS_FR[String(inv.status).toLowerCase()] ?? inv.status}{isFinite(amt) ? ` — ${formatCurrencyMad(amt)}` : ''}
                </option>
              );
            })}
          </select>
        </div>
      </div>

      {/* ── Type paiement ────────────────────────────────────── */}
      <div>
        <label className="text-xs font-bold uppercase text-slate-500">Type paiement</label>
        <select
          className="df-input mt-1 w-full"
          value={form.payment_type ?? ''}
          onChange={(e) => set('payment_type', (e.target.value || undefined) as PaymentType | undefined)}
        >
          <option value="">-- Sélectionner --</option>
          {(Object.entries(PAYMENT_TYPE_LABEL) as [PaymentType, string][]).map(([k, l]) => (
            <option key={k} value={k}>
              {l}
            </option>
          ))}
        </select>
      </div>

      {/* ── Mode paiement ────────────────────────────────────── */}
      <div>
        <label className="text-xs font-bold uppercase text-slate-500">Mode paiement *</label>
        <select
          className="df-input mt-1 w-full"
          value={form.payment_method}
          onChange={(e) => set('payment_method', e.target.value as PaymentMethod)}
          required
        >
          {(Object.entries(PAYMENT_METHOD_LABEL) as [PaymentMethod, string][]).map(([k, l]) => (
            <option key={k} value={k}>
              {l}
            </option>
          ))}
        </select>
      </div>

      {/* ── Chèque OCR scan + fields ────────────────────────── */}
      {form.payment_method === 'check' && (
        <div className="space-y-3 rounded-lg border border-blue-200 bg-blue-50/50 p-4">
          <div className="flex items-center justify-between">
            <span className="text-xs font-black uppercase text-blue-700">Scanner un chèque</span>
            <span className="text-[10px] text-blue-500">Photo ou upload — remplissage auto par OCR</span>
          </div>

          {/* Upload / Camera */}
          <div className="flex gap-2">
            <label className="df-btn df-btn--ghost flex-1 cursor-pointer justify-center text-center text-xs">
              <input
                type="file"
                accept="image/*,application/pdf"
                className="hidden"
                onChange={async (e) => {
                  const file = e.target.files?.[0];
                  if (file) await applyChequeScan(file);
                  e.target.value = '';
                }}
              />
              {chequeScanning ? 'Analyse en cours...' : 'Importer un fichier'}
            </label>
            <label className="df-btn df-btn--ghost flex-1 cursor-pointer justify-center text-center text-xs">
              <input
                type="file"
                accept="image/*"
                capture="environment"
                className="hidden"
                onChange={async (e) => {
                  const file = e.target.files?.[0];
                  if (file) await applyChequeScan(file);
                  e.target.value = '';
                }}
              />
              {chequeScanning ? 'Analyse...' : 'Prendre une photo'}
            </label>
          </div>

          {chequeDuplicate && (
            <div className="rounded-xl border border-rose-300 bg-rose-50 px-3.5 py-3 text-xs">
              <div className="mb-1 flex items-center gap-2 font-black text-rose-800">
                <svg className="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2.5} d="M12 9v3m0 4h.01M4.93 19h14.14a1.5 1.5 0 0 0 1.3-2.25L13.3 4.75a1.5 1.5 0 0 0-2.6 0L3.63 16.75A1.5 1.5 0 0 0 4.93 19z" /></svg>
                Chèque déjà enregistré
              </div>
              <div className="text-rose-700 leading-snug">
                Ce chèque a déjà été utilisé pour le paiement{' '}
                <span className="font-mono font-bold">{chequeDuplicate.payment_number}</span>
                {chequeDuplicate.amount ? <> ({formatCurrencyMad(chequeDuplicate.amount)}</> : null}
                {chequeDuplicate.payment_date ? <>{chequeDuplicate.amount ? ' · ' : ' ('}{formatDate(chequeDuplicate.payment_date)}</> : null}
                {(chequeDuplicate.amount || chequeDuplicate.payment_date) ? ')' : null}.
                {' '}Un même chèque ne peut pas être payé deux fois.
              </div>
              <button
                type="button"
                onClick={() => setChequeDuplicate(null)}
                className="mt-2 rounded-lg border border-rose-300 bg-white px-2.5 py-1 text-[10px] font-black uppercase tracking-wider text-rose-700 hover:bg-rose-100"
              >
                Fermer
              </button>
            </div>
          )}

          {chequeAlreadyUsed && (
            <div className="rounded-xl border-2 border-rose-300 bg-rose-50 px-3.5 py-3 text-xs font-bold text-rose-800">
              ⚠ {chequeAlreadyUsed}
            </div>
          )}
          {chequeOcrError && (
            <div className="rounded bg-rose-50 px-3 py-1.5 text-xs text-rose-700">{chequeOcrError}</div>
          )}
          {chequeNotice && (
            <div className="rounded bg-amber-50 px-3 py-1.5 text-xs font-semibold text-amber-800">{chequeNotice}</div>
          )}
          {chequeScanning && (
            <div className="flex items-center gap-2 text-xs text-blue-600">
              <span className="inline-block h-3 w-3 animate-spin rounded-full border-2 border-blue-600 border-t-transparent" />
              Analyse OCR du chèque en cours...
            </div>
          )}

          {/* Manual fields (pre-filled by OCR) */}
          <div className="grid gap-3 md:grid-cols-3">
            <div>
              <label className="text-xs font-bold uppercase text-slate-500">N° chèque</label>
              <input
                className="df-input mt-1 w-full"
                value={form.check_number ?? ''}
                onChange={(e) => set('check_number', e.target.value)}
                placeholder="Auto-rempli par OCR"
              />
            </div>
            <div>
              <label className="text-xs font-bold uppercase text-slate-500">Banque</label>
              <input
                className="df-input mt-1 w-full"
                value={form.check_bank ?? ''}
                onChange={(e) => set('check_bank', e.target.value)}
                placeholder="Auto-rempli par OCR"
              />
            </div>
            <div>
              <label className="text-xs font-bold uppercase text-slate-500">Date du chèque</label>
              <DateField
                className="df-input mt-1 w-full"
                value={form.check_date ?? ''}
                onChange={(dfValue) => set('check_date', dfValue)}
              />
            </div>
          </div>
        </div>
      )}

      {/* ── Montant + Date ───────────────────────────────────── */}
      <div className="grid gap-3 md:grid-cols-2">
        <div>
          <label className="text-xs font-bold uppercase text-slate-500">Montant (MAD) *</label>
          <input
            type="number"
            min="0"
            step="0.01"
            className="df-input mt-1 w-full"
            value={form.amount}
            onChange={(e) => set('amount', Number(e.target.value))}
            required
          />
        </div>
        <div>
          <label className="text-xs font-bold uppercase text-slate-500">Date & heure paiement</label>
          {/* Horodatage de l'encaissement : relevé par le système, pas saisi. */}
          <DateField
            withTime
            className="df-input mt-1 w-full bg-slate-50 text-slate-500"
            value={form.payment_date}
            onChange={() => {}}
            disabled
          />
        </div>
      </div>

      {/* ── Référence ────────────────────────────────────────── */}
      <div>
        <label className="text-xs font-bold uppercase text-slate-500">Référence</label>
        <input
          className="df-input mt-1 w-full"
          value={form.external_reference ?? ''}
          onChange={(e) => set('external_reference', e.target.value)}
          placeholder="Référence externe, n° reçu..."
        />
      </div>

      {/* ── Notes ────────────────────────────────────────────── */}
      <div>
        <label className="text-xs font-bold uppercase text-slate-500">Notes</label>
        <textarea
          className="df-input mt-1 w-full"
          rows={3}
          value={form.notes ?? ''}
          onChange={(e) => set('notes', e.target.value)}
          placeholder="Commentaires ou informations complémentaires..."
        />
      </div>

      {/* ── Actions ──────────────────────────────────────────── */}
      <div className="flex justify-end gap-2 border-t border-slate-100 pt-4">
        <button type="button" className="df-btn df-btn--ghost" onClick={onCancel}>
          Annuler
        </button>
        <button type="submit" className="df-btn df-btn--primary" disabled={submitting || !!chequeAlreadyUsed}>
          {submitting ? 'Enregistrement...' : 'Enregistrer le paiement'}
        </button>
      </div>
    </form>
  );
};

/* ════════════════════════════════════════════════════════════════════════ */
/* Allocate form                                                           */
/* ════════════════════════════════════════════════════════════════════════ */

const AllocateForm: React.FC<{
  payment: Payment;
  submitting: boolean;
  error: string | null;
  onCancel: () => void;
  onSubmit: (
    allocs: Array<{ invoice_id?: string; contract_installment_id?: string; amount_allocated: number }>,
  ) => void;
}> = ({ payment, submitting, error, onCancel, onSubmit }) => {
  const [rows, setRows] = useState<Array<{ target: 'invoice' | 'installment'; id: string; amount: number }>>([
    { target: 'invoice', id: '', amount: Number(payment.amount_unallocated) },
  ]);
  const total = rows.reduce((s, r) => s + (Number(r.amount) || 0), 0);
  const remaining = Number(payment.amount_unallocated) - total;

  return (
    <form
      className="space-y-3"
      onSubmit={(e) => {
        e.preventDefault();
        onSubmit(
          rows
            .filter((r) => r.id && r.amount > 0)
            .map((r) =>
              r.target === 'invoice'
                ? { invoice_id: r.id, amount_allocated: r.amount }
                : { contract_installment_id: r.id, amount_allocated: r.amount },
            ),
        );
      }}
    >
      {error && <div className="rounded-lg bg-rose-50 p-3 text-sm text-rose-700">{error}</div>}
      <div className="text-sm text-slate-600">
        Paiement {payment.payment_number} &middot; Non alloué{' '}
        <b>{formatCurrencyMad(Number(payment.amount_unallocated))}</b>
      </div>
      {rows.map((r, idx) => (
        <div key={idx} className="grid gap-2 md:grid-cols-6 items-end">
          <select
            className="df-input md:col-span-1"
            value={r.target}
            onChange={(e) => {
              const next = [...rows];
              next[idx] = { ...next[idx], target: e.target.value as 'invoice' | 'installment' };
              setRows(next);
            }}
          >
            <option value="invoice">Facture</option>
            <option value="installment">Échéance</option>
          </select>
          <input
            className="df-input md:col-span-3"
            placeholder="UUID cible"
            value={r.id}
            onChange={(e) => {
              const next = [...rows];
              next[idx] = { ...next[idx], id: e.target.value };
              setRows(next);
            }}
          />
          <input
            type="number"
            min="0"
            step="0.01"
            className="df-input md:col-span-1"
            value={r.amount}
            onChange={(e) => {
              const next = [...rows];
              next[idx] = { ...next[idx], amount: Number(e.target.value) };
              setRows(next);
            }}
          />
          <button
            type="button"
            className="df-btn df-btn--ghost md:col-span-1"
            onClick={() => setRows(rows.filter((_, i) => i !== idx))}
          >
            &times;
          </button>
        </div>
      ))}
      <button
        type="button"
        className="df-btn df-btn--ghost"
        onClick={() => setRows([...rows, { target: 'invoice', id: '', amount: 0 }])}
      >
        + Ajouter une ligne
      </button>
      <div className="text-xs text-slate-500">
        Total alloué: <b>{formatCurrencyMad(total)}</b> &middot; Reste:{' '}
        <b className={remaining < 0 ? 'text-rose-600' : ''}>{formatCurrencyMad(remaining)}</b>
      </div>
      <div className="flex justify-end gap-2">
        <button type="button" className="df-btn df-btn--ghost" onClick={onCancel}>
          Annuler
        </button>
        <button type="submit" className="df-btn df-btn--primary" disabled={submitting || remaining < 0}>
          Allouer
        </button>
      </div>
    </form>
  );
};
