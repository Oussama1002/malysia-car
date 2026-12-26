import React, { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { DateField } from '@/modules/shared/components/DateField';
import { ActionPermissionGate } from '@/modules/shared/components/ActionPermissionGate';
import { ApiError } from '@/services/apiClient';
import { sinistresApi, type SinistreDto } from '@/services/sinistresApi';
import { PAYMENT_METHODS, mad } from '@/modules/sinistres/sinistreLabels';

const todayIso = () => new Date().toISOString().slice(0, 10);

const Stat: React.FC<{ label: string; value: string; strong?: boolean; tone?: 'neutral' | 'good' | 'bad' }> = ({ label, value, strong, tone = 'neutral' }) => (
  <div className="rounded-xl border border-slate-200 bg-white px-4 py-3">
    <div className="text-[10px] font-black uppercase tracking-wider text-slate-500">{label}</div>
    <div className={`mt-0.5 tabular-nums ${strong ? 'text-lg font-black' : 'text-sm font-bold'} ${tone === 'bad' ? 'text-rose-700' : tone === 'good' ? 'text-emerald-700' : 'text-slate-900'}`}>{value}</div>
  </div>
);

const Section: React.FC<{ title: string; hint?: string; children: React.ReactNode }> = ({ title, hint, children }) => (
  <section className="rounded-2xl border border-slate-200 bg-slate-50/50 p-4">
    <h3 className="text-sm font-black text-slate-900">{title}</h3>
    {hint && <p className="mb-3 mt-0.5 text-xs text-slate-500">{hint}</p>}
    {children}
  </section>
);

/** Franchise retenue / indemnité assureur / recouvrement tiers (spec §5). */
export const SinistreFinancePanel: React.FC<{ sinistre: SinistreDto }> = ({ sinistre }) => {
  const qc = useQueryClient();
  const id = sinistre.id;
  const [flash, setFlash] = useState<{ ok: boolean; msg: string } | null>(null);

  const summaryQ = useQuery({
    queryKey: ['sinistres', id, 'finance'],
    queryFn: async () => (await sinistresApi.financeSummary(id)).data,
  });
  const s = summaryQ.data;

  const refresh = (msg: string) => {
    setFlash({ ok: true, msg });
    qc.invalidateQueries({ queryKey: ['sinistres'] });
  };
  const fail = (e: unknown) => setFlash({ ok: false, msg: e instanceof ApiError ? e.message : 'Opération impossible.' });

  // Franchise retenue
  const [withhold, setWithhold] = useState({ amount: '', note: '' });
  const withholdM = useMutation({
    mutationFn: () => sinistresApi.withholdDeductible(id, { amount_mad: Number(withhold.amount), note: withhold.note || undefined }),
    onSuccess: (r) => { setWithhold({ amount: '', note: '' }); refresh(`Franchise retenue — ${r.data.payment.paymentNumber}`); },
    onError: fail,
  });

  // Indemnité assureur
  const [reimb, setReimb] = useState({ amount: '', received_on: todayIso(), payment_method: 'bank_transfer', reference: '' });
  const reimbM = useMutation({
    mutationFn: () => sinistresApi.recordReimbursement(id, {
      amount_mad: Number(reimb.amount),
      received_on: reimb.received_on,
      payment_method: reimb.payment_method,
      reference: reimb.reference || undefined,
    }),
    onSuccess: (r) => { setReimb((f) => ({ ...f, amount: '', reference: '' })); refresh(`Indemnité enregistrée — ${r.data.payment.paymentNumber}`); },
    onError: fail,
  });

  // Facture de recouvrement + encaissement tiers
  const [invoiceDue, setInvoiceDue] = useState('');
  const invoiceM = useMutation({
    mutationFn: () => sinistresApi.generateRecoveryInvoice(id, invoiceDue ? { due_date: invoiceDue } : {}),
    onSuccess: (r) => refresh(`Facture de recouvrement ${r.data.invoice.invoiceNumber} générée (${mad(r.data.invoice.totalAmount)}).`),
    onError: fail,
  });
  const [recovery, setRecovery] = useState({ amount: '', received_on: todayIso(), payment_method: 'bank_transfer', reference: '' });
  const recoveryM = useMutation({
    mutationFn: () => sinistresApi.recordThirdPartyRecovery(id, {
      amount_mad: Number(recovery.amount),
      received_on: recovery.received_on,
      payment_method: recovery.payment_method,
      reference: recovery.reference || undefined,
    }),
    onSuccess: (r) => { setRecovery((f) => ({ ...f, amount: '', reference: '' })); refresh(`Règlement du tiers enregistré — ${r.data.payment.paymentNumber}`); },
    onError: fail,
  });

  const thirdPartyLiable = sinistre.responsibleParty === 'third_party' || sinistre.responsibleParty === 'insurance';
  const positive = (v: string) => v !== '' && Number(v) > 0;

  return (
    <div className="space-y-5">
      {summaryQ.isLoading && <p className="text-sm text-slate-500">Chargement…</p>}
      {s && (
        <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
          <Stat label="Coût estimé" value={mad(s.estimated)} />
          <Stat label="Coût final" value={mad(s.final)} />
          <Stat label="Franchise retenue" value={mad(s.deductibleWithheld)} />
          <Stat label="Indemnité assureur" value={mad(s.reimbursementReceived)} />
          <Stat label="Recouvré du tiers (HT)" value={mad(s.thirdPartyRecoveryPaidHt)} />
          <Stat label="Coût net agence" value={mad(s.netCost)} strong tone={s.netCost > 0 ? 'bad' : 'good'} />
          <Stat label="Reste à couvrir" value={mad(s.openBalance)} strong tone={s.openBalance > 0 ? 'bad' : 'good'} />
          <Stat label="Franchise d'assurance dispo. (contrat)" value={mad(s.cautionAvailable)} />
        </div>
      )}

      {flash && (
        <p className={`rounded-lg px-3 py-2 text-xs font-semibold ${flash.ok ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700'}`}>{flash.msg}</p>
      )}

      <ActionPermissionGate
        permission="accidents_finance"
        fallback={<p className="text-xs text-slate-500">Les écritures financières sont réservées au comptable et à la direction.</p>}
      >
        <div className="grid grid-cols-1 gap-4 xl:grid-cols-2">
          <Section
            title="Retenir la franchise d'assurance"
            hint={sinistre.contractId
              ? `Prélevée sur la franchise d'assurance encaissée au contrat.${sinistre.contractualDeductibleMad ? ` Franchise contractuelle : ${mad(sinistre.contractualDeductibleMad)}.` : ''}`
              : "Ce sinistre n'est rattaché à aucun contrat : pas de franchise à retenir."}
          >
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <input type="number" min={0} step="0.01" className="df-input w-full" placeholder="Montant (MAD)" value={withhold.amount} disabled={!sinistre.contractId} onChange={(e) => setWithhold((f) => ({ ...f, amount: e.target.value }))} />
              <input className="df-input w-full" placeholder="Note (optionnel)" value={withhold.note} disabled={!sinistre.contractId} onChange={(e) => setWithhold((f) => ({ ...f, note: e.target.value }))} />
            </div>
            <button type="button" className="df-btn df-btn--primary df-btn--sm mt-3" disabled={!sinistre.contractId || !positive(withhold.amount) || withholdM.isPending} onClick={() => withholdM.mutate()}>
              {withholdM.isPending ? 'Enregistrement…' : 'Retenir'}
            </button>
          </Section>

          <Section title="Indemnité assureur" hint="Montant versé par l'assureur de l'agence. Clôture automatique quand le sinistre est couvert.">
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <input type="number" min={0} step="0.01" className="df-input w-full" placeholder="Montant (MAD)" value={reimb.amount} onChange={(e) => setReimb((f) => ({ ...f, amount: e.target.value }))} />
              <DateField value={reimb.received_on} onChange={(v) => setReimb((f) => ({ ...f, received_on: v }))} />
              <select className="df-input w-full" value={reimb.payment_method} onChange={(e) => setReimb((f) => ({ ...f, payment_method: e.target.value }))}>
                {PAYMENT_METHODS.map((m) => <option key={m.value} value={m.value}>{m.label}</option>)}
              </select>
              <input className="df-input w-full" placeholder="Référence (optionnel)" value={reimb.reference} onChange={(e) => setReimb((f) => ({ ...f, reference: e.target.value }))} />
            </div>
            <button type="button" className="df-btn df-btn--primary df-btn--sm mt-3" disabled={!positive(reimb.amount) || !reimb.received_on || reimbM.isPending} onClick={() => reimbM.mutate()}>
              {reimbM.isPending ? 'Enregistrement…' : "Enregistrer l'indemnité"}
            </button>
          </Section>

          <Section
            title="Recouvrement auprès du tiers"
            hint={thirdPartyLiable ? 'Facture au nom du tiers responsable, puis encaissement de son règlement.' : 'Disponible quand le responsable est un tiers ou son assurance.'}
          >
            <div className="flex flex-wrap items-end gap-3">
              <div className="w-44">
                <label className="df-label">Échéance (optionnel)</label>
                <DateField value={invoiceDue} onChange={setInvoiceDue} disabled={!thirdPartyLiable} />
              </div>
              <button type="button" className="df-btn df-btn--subtle df-btn--sm" disabled={!thirdPartyLiable || invoiceM.isPending} onClick={() => invoiceM.mutate()}>
                {invoiceM.isPending ? 'Génération…' : 'Générer la facture de recouvrement'}
              </button>
            </div>
            <div className="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
              <input type="number" min={0} step="0.01" className="df-input w-full" placeholder="Montant reçu (MAD TTC)" value={recovery.amount} disabled={!thirdPartyLiable} onChange={(e) => setRecovery((f) => ({ ...f, amount: e.target.value }))} />
              <DateField value={recovery.received_on} onChange={(v) => setRecovery((f) => ({ ...f, received_on: v }))} disabled={!thirdPartyLiable} />
              <select className="df-input w-full" value={recovery.payment_method} disabled={!thirdPartyLiable} onChange={(e) => setRecovery((f) => ({ ...f, payment_method: e.target.value }))}>
                {PAYMENT_METHODS.map((m) => <option key={m.value} value={m.value}>{m.label}</option>)}
              </select>
              <input className="df-input w-full" placeholder="Référence (optionnel)" value={recovery.reference} disabled={!thirdPartyLiable} onChange={(e) => setRecovery((f) => ({ ...f, reference: e.target.value }))} />
            </div>
            <button type="button" className="df-btn df-btn--primary df-btn--sm mt-3" disabled={!thirdPartyLiable || !positive(recovery.amount) || !recovery.received_on || recoveryM.isPending} onClick={() => recoveryM.mutate()}>
              {recoveryM.isPending ? 'Enregistrement…' : 'Encaisser le règlement du tiers'}
            </button>
          </Section>
        </div>
      </ActionPermissionGate>
    </div>
  );
};
