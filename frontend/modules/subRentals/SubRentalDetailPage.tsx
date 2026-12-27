import React, { useState } from 'react';
import { useParams, useNavigate, Link } from 'react-router-dom';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { subRentalApi, type SubRentalPayment, type PaymentMethod } from '@/services/subRentalApi';
import { apiClient, getApiBase } from '@/services/apiClient';
import { DrawerPanel } from '@/modules/shared/components/DrawerPanel';
import { ScanProofLink } from '@/modules/shared/components/ScanProofLink';
import { useChequeDuplicate } from '@/modules/shared/hooks/useChequeDuplicate';
import { DateField } from '@/modules/shared/components/DateField';
import { ProofUploader } from '@/modules/shared/components/ProofUploader';
import { VehicleDocumentScanner, type VehicleDocSlotKey } from '@/modules/fleet/VehicleDocumentScanner';
import { documentReaderApi } from '@/services/documentReaderApi';
import { documentCenterApi } from '@/services/documentCenterApi';

type Tab = 'overview' | 'vehicle' | 'supplier' | 'payments' | 'profitability' | 'return';

/* Les valeurs stockées sont des codes : rien de tout cela ne s'affiche tel quel. */
const METHOD_FR: Record<string, string> = {
  cash: 'Espèces', especes: 'Espèces',
  cheque: 'Chèque', check: 'Chèque',
  bank_transfer: 'Virement', virement: 'Virement',
  card: 'Carte', carte: 'Carte',
  other: 'Autre',
};
const CONTRACT_STATUS_FR: Record<string, string> = {
  draft: 'Brouillon', active: 'Actif', returned: 'Retourné',
  closed: 'Clôturé', cancelled: 'Annulé',
};
const OWNERSHIP_FR: Record<string, string> = {
  owned: 'En propriété', sub_rented: 'Sous-location', sub_rental: 'Sous-location',
  leased: 'Leasing', financed: 'Financé',
};
const AGENCY_STATUS_FR: Record<string, string> = {
  active: 'Active', inactive: 'Inactive', blacklisted: 'Blacklistée',
};
const FUEL_FR: Record<string, string> = {
  empty: 'Vide', quarter: '1/4', half: '1/2', three_quarters: '3/4', full: 'Plein',
};
const fr = (map: Record<string, string>, value: unknown): string => {
  const key = String(value ?? '').toLowerCase();
  return map[key] ?? (value ? String(value) : '—');
};

function TabBtn({ id, active, onClick, label }: { id: Tab; active: Tab; onClick: (t: Tab) => void; label: string }) {
  return (
    <button
      onClick={() => onClick(id)}
      className={`px-4 py-2 text-sm font-semibold border-b-2 transition-colors ${
        active === id ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-500 hover:text-slate-800'
      }`}
    >
      {label}
    </button>
  );
}

function InfoRow({ label, value }: { label: string; value?: React.ReactNode }) {
  return (
    <div className="flex justify-between py-1.5 border-b border-slate-100 last:border-0">
      <span className="text-xs font-semibold text-slate-500">{label}</span>
      <span className="text-sm text-slate-800">{value ?? '—'}</span>
    </div>
  );
}

/** Fixed vehicle-angle photo slots captured at return time. */
const RETURN_PHOTO_SLOTS = [
  { key: 'avant', label: 'Avant' },
  { key: 'arriere', label: 'Arrière' },
  { key: 'cote_droit', label: 'Côté droit' },
  { key: 'cote_gauche', label: 'Côté gauche' },
  { key: 'tableau_bord', label: 'Tableau de bord' },
] as const;
type ReturnPhotoKey = typeof RETURN_PHOTO_SLOTS[number]['key'];

/** Human labels for the OCR document slots, used when linking to the contract. */
const SL_DOC_LABELS: Record<VehicleDocSlotKey, string> = {
  insurance: 'Assurance',
  circulation_authorization: 'Autorisation de circulation',
  payment_attestation: 'Attestation de paiement',
  technical_inspection: 'Visite technique',
  registration_card: 'Carte grise',
};

/** A single labeled photo capture tile (camera or file), one image per slot. */
function ReturnPhotoSlot({ label, file, onPick, onClear }: {
  label: string;
  file: File | null;
  onPick: (f: File) => void;
  onClear: () => void;
}) {
  return (
    <div className="flex flex-col gap-1">
      <span className="text-[11px] font-bold text-slate-600">{label}</span>
      {file ? (
        <div className="group relative aspect-square overflow-hidden rounded-xl border border-slate-200 bg-slate-50">
          <img src={URL.createObjectURL(file)} alt={label} className="h-full w-full object-cover" />
          <button
            type="button"
            onClick={onClear}
            className="absolute right-1 top-1 rounded-full bg-black/60 px-1.5 py-0.5 text-[10px] font-black text-white opacity-0 transition group-hover:opacity-100"
            aria-label="Retirer"
          >✕</button>
        </div>
      ) : (
        <label className="flex aspect-square cursor-pointer flex-col items-center justify-center gap-1 rounded-xl border-2 border-dashed border-slate-300 bg-slate-50 text-slate-500 hover:bg-slate-100">
          <svg className="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M3 9a2 2 0 012-2h.93a2 2 0 001.664-.89l.812-1.22A2 2 0 0110.07 4h3.86a2 2 0 011.664.89l.812 1.22A2 2 0 0018.07 7H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9z" /><circle cx="12" cy="13" r="3" strokeWidth="2" /></svg>
          <span className="text-[10px] font-bold">Ajouter</span>
          <input
            type="file"
            accept="image/*"
            className="hidden"
            onChange={(e) => { const f = e.target.files?.[0]; if (f) onPick(f); e.target.value = ''; }}
          />
        </label>
      )}
    </div>
  );
}

/** Date-heure locale courante au format 'yyyy-MM-ddTHH:mm' attendu par DateField. */
function nowLocalIso(): string {
  const d = new Date();
  const p = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}T${p(d.getHours())}:${p(d.getMinutes())}`;
}

function ReturnModal({ contractId, onClose }: { contractId: string; onClose: () => void }) {
  const qc = useQueryClient();
  const [form, setForm] = useState({ returned_at: nowLocalIso(), odometer_km: '', fuel_level: '', condition_notes: '', damage_notes: '', extra_charges: '', signed_by_supplier: '' });
  const [err, setErr] = useState<string | null>(null);
  const [photos, setPhotos] = useState<Partial<Record<ReturnPhotoKey, File>>>({});
  // Reader-document ids captured as soon as the OCR scanner ingests a file.
  // Linked to the SL contract once the return is recorded.
  const [scannedDocIds, setScannedDocIds] = useState<Partial<Record<VehicleDocSlotKey, string>>>({});
  const [attachStatus, setAttachStatus] = useState<string | null>(null);

  /** After the return is saved, link scanned docs + upload the angle photos to
   *  this contract — the same attachment flow the create drawer uses. */
  const uploadAttachments = async (): Promise<void> => {
    const uploads: Array<{ label: string; run: () => Promise<unknown> }> = [];

    for (const [slot, readerId] of Object.entries(scannedDocIds) as Array<[VehicleDocSlotKey, string]>) {
      if (!readerId) continue;
      uploads.push({
        label: SL_DOC_LABELS[slot] ?? slot,
        run: () => documentReaderApi.link(readerId, 'sub_rental_contract', contractId),
      });
    }

    for (const { key, label } of RETURN_PHOTO_SLOTS) {
      const file = photos[key];
      if (!file) continue;
      uploads.push({
        label: `Photo ${label}`,
        run: () => {
          const fd = new FormData();
          fd.append('file', file);
          fd.append('category', 'photo');
          fd.append('label', `Retour — ${label}`);
          return documentCenterApi.uploadToEntity('sub_rental_contract', contractId, fd);
        },
      });
    }

    if (uploads.length === 0) return;
    let done = 0;
    for (const u of uploads) {
      setAttachStatus(`Envoi ${u.label} (${done + 1}/${uploads.length})…`);
      try { await u.run(); } catch { /* non-blocking */ }
      done++;
    }
    setAttachStatus(null);
  };

  const mutation = useMutation({
    mutationFn: (data: Record<string, unknown>) => subRentalApi.returnToSupplier(contractId, data),
    onSuccess: async () => {
      try { await uploadAttachments(); } catch { /* ignore */ }
      qc.invalidateQueries({ queryKey: ['sub-rental', contractId] });
      onClose();
    },
    onError: (e: unknown) => setErr((e as any)?.data?.message ?? (e as any)?.data?.errors?.vehicle_id?.[0] ?? 'Erreur'),
  });

  const setField = (k: string) => (value: string) => setForm((f) => ({ ...f, [k]: value }));
  const set = (k: string) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>) =>
    setForm((f) => ({ ...f, [k]: e.target.value }));
  const inp = 'w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-400';
  const photoCount = Object.values(photos).filter(Boolean).length;
  const docCount = Object.values(scannedDocIds).filter(Boolean).length;
  const busy = mutation.isPending || attachStatus !== null;

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
      <div className="flex max-h-[92vh] w-full max-w-3xl flex-col rounded-2xl bg-white shadow-xl">
        <div className="flex items-center justify-between border-b border-slate-200 px-6 py-4">
          <h2 className="font-bold text-slate-900">Retour au fournisseur</h2>
          <button onClick={onClose} className="text-slate-400 hover:text-slate-700">✕</button>
        </div>
        <form
          onSubmit={(e) => { e.preventDefault(); setErr(null); mutation.mutate({ ...form, returned_at: nowLocalIso(), odometer_km: form.odometer_km ? parseFloat(form.odometer_km) : undefined, extra_charges: form.extra_charges ? parseFloat(form.extra_charges) : undefined }); }}
          className="flex min-h-0 flex-1 flex-col"
        >
          <div className="min-h-0 flex-1 space-y-5 overflow-y-auto p-5">
            {/* Documents — OCR scanner, same UX as the create drawer (en premier) */}
            <div className="space-y-2">
              <div className="flex items-center justify-between">
                <h3 className="text-xs font-bold uppercase tracking-wide text-slate-800">Documents véhicule</h3>
                <span className="text-[11px] font-semibold text-slate-400">{docCount} scanné{docCount > 1 ? 's' : ''}</span>
              </div>
              <VehicleDocumentScanner
                carteGriseRecue
                onPrefill={() => { /* no vehicle form to prefill at return time */ }}
                onDocumentUploaded={(slot, id) => setScannedDocIds((s) => ({ ...s, [slot]: id }))}
              />
            </div>

            {/* Vehicle angle photos (juste après le scanner) */}
            <div className="rounded-2xl border border-slate-200 bg-white p-4 space-y-3">
              <div className="flex items-center justify-between">
                <h3 className="text-xs font-bold uppercase tracking-wide text-slate-800">Photos du véhicule</h3>
                <span className="text-[11px] font-semibold text-slate-400">{photoCount}/{RETURN_PHOTO_SLOTS.length}</span>
              </div>
              <p className="text-[11px] text-slate-500">État à la restitution — une photo par angle.</p>
              <div className="grid grid-cols-3 gap-3 sm:grid-cols-5">
                {RETURN_PHOTO_SLOTS.map(({ key, label }) => (
                  <ReturnPhotoSlot
                    key={key}
                    label={label}
                    file={photos[key] ?? null}
                    onPick={(f) => setPhotos((s) => ({ ...s, [key]: f }))}
                    onClear={() => setPhotos((s) => { const n = { ...s }; delete n[key]; return n; })}
                  />
                ))}
              </div>
            </div>

            <div className="grid grid-cols-2 gap-3">
              <div><label className="block text-xs font-semibold text-slate-500 mb-1">Date retour</label><DateField className={`${inp} bg-slate-100 text-slate-500 cursor-not-allowed`} value={form.returned_at} onChange={setField('returned_at')} withTime disabled required /></div>
              <div><label className="block text-xs font-semibold text-slate-500 mb-1">Kilométrage</label><input className={inp} type="number" min="0" value={form.odometer_km} onChange={set('odometer_km')} /></div>
              <div><label className="block text-xs font-semibold text-slate-500 mb-1">Niveau carburant</label><select className={inp} value={form.fuel_level} onChange={set('fuel_level')}><option value="">—</option><option value="empty">Vide</option><option value="quarter">1/4</option><option value="half">1/2</option><option value="three_quarters">3/4</option><option value="full">Plein</option></select></div>
              <div><label className="block text-xs font-semibold text-slate-500 mb-1">Frais supplémentaires</label><input className={inp} type="number" min="0" step="0.01" value={form.extra_charges} onChange={set('extra_charges')} /></div>
            </div>
            <div><label className="block text-xs font-semibold text-slate-500 mb-1">État du véhicule</label><textarea className={`${inp} resize-none`} rows={2} value={form.condition_notes} onChange={set('condition_notes')} /></div>
            <div><label className="block text-xs font-semibold text-slate-500 mb-1">Dommages constatés</label><textarea className={`${inp} resize-none`} rows={2} value={form.damage_notes} onChange={set('damage_notes')} /></div>
            <div><label className="block text-xs font-semibold text-slate-500 mb-1">Signé par le fournisseur</label><input className={inp} value={form.signed_by_supplier} onChange={set('signed_by_supplier')} /></div>

            {attachStatus && (
              <div className="rounded-xl border border-indigo-200 bg-indigo-50 px-4 py-3 text-sm font-semibold text-indigo-700">{attachStatus}</div>
            )}
            {err && <p className="text-xs text-red-600">{err}</p>}
          </div>

          <div className="flex justify-end gap-2 border-t border-slate-200 px-5 py-4">
            <button type="button" onClick={onClose} className="rounded-xl border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">Annuler</button>
            <button type="submit" disabled={busy} className="rounded-xl bg-orange-600 px-4 py-2 text-sm font-semibold text-white hover:bg-orange-700 disabled:opacity-50">{busy ? (attachStatus ? 'Envoi…' : 'Retour…') : 'Confirmer le retour'}</button>
          </div>
        </form>
      </div>
    </div>
  );
}

type ChequeScan = { document_id?: string | null; check_number?: string; bank?: string; check_date?: string; amount?: number };

async function scanCheque(file: File): Promise<ChequeScan> {
  const fd = new FormData();
  fd.append('file', file);
  const res = await apiClient<{ data?: ChequeScan }>('/v1/cheque-ocr', {
    method: 'POST',
    body: fd,
  });
  return res.data ?? {};
}

function AddPaymentDrawer({ contractId, open, onClose }: { contractId: string; open: boolean; onClose: () => void }) {
  const qc = useQueryClient();
  const [form, setForm] = useState({
    amount: '',
    payment_method: 'cash' as PaymentMethod,
    payment_date: new Date().toISOString().split('T')[0],
    reference: '',
    check_number: '',
    check_bank: '',
    check_date: '',
    notes: '',
    cheque_document_id: '',
  });
  const [err, setErr] = useState<string | null>(null);
  const [chequeScanning, setChequeScanning] = useState(false);
  const [chequeOcrError, setChequeOcrError] = useState<string | null>(null);
  const [chequeNotice, setChequeNotice] = useState<string | null>(null);
  const chequeAlreadyUsed = useChequeDuplicate(
    form.payment_method === 'cheque' ? form.check_number : null,
    form.check_bank,
  );

  const mutation = useMutation({
    mutationFn: (data: Parameters<typeof subRentalApi.addPayment>[1]) => subRentalApi.addPayment(contractId, data),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['sub-rental', contractId, 'payments'] });
      qc.invalidateQueries({ queryKey: ['sub-rental', contractId] });
      onClose();
    },
    onError: (e: unknown) => {
      // Ne jamais afficher un cadre rouge vide : on garde le statut HTTP et le
      // détail du serveur, c'est tout ce qu'on a pour comprendre un refus.
      const err = e as { body?: { errors?: Record<string, string[]>; message?: string }; message?: string; status?: number };
      const parts: string[] = [];
      if (err?.body?.errors) {
        for (const list of Object.values(err.body.errors)) {
          if (Array.isArray(list)) parts.push(...list.map(String));
        }
      }
      if (err?.body?.message) parts.push(err.body.message);
      if (parts.length === 0 && err?.message) parts.push(err.message);
      if (err?.status) parts.push(`HTTP ${err.status}`);
      setErr(Array.from(new Set(parts)).join(' · ') || "Erreur inconnue lors de l'enregistrement.");
    },
  });

  const setField = (k: keyof typeof form) => (value: string) => setForm((f) => ({ ...f, [k]: value }));
  const set = (k: keyof typeof form) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>) =>
    setForm((f) => ({ ...f, [k]: e.target.value }));

  const applyChequeScan = async (file: File) => {
    setChequeScanning(true);
    setChequeOcrError(null);
    setChequeNotice(null);
    try {
      const data = await scanCheque(file);
      if (!data.check_number && !data.bank && !data.check_date && data.amount == null) {
        setChequeOcrError('Rien n\'a pu être lu sur ce chèque. Saisissez les champs manuellement.');
        return;
      }
      setForm((f) => ({
        ...f,
        check_number: data.check_number ?? f.check_number,
        check_bank:   data.bank ?? f.check_bank,
        check_date:   data.check_date ?? f.check_date,
        amount:       data.amount != null ? String(data.amount) : f.amount,
        // Le scan stocké reste attaché au paiement comme preuve.
        cheque_document_id: data.document_id ?? f.cheque_document_id,
      }));
      const missing = [
        data.amount == null ? 'le montant' : null,
        !data.check_number ? 'le n° de chèque' : null,
        !data.bank ? 'la banque' : null,
        !data.check_date ? 'la date du chèque' : null,
      ].filter(Boolean);
      if (missing.length > 0) {
        setChequeNotice(`Saisissez manuellement ${missing.join(', ')} : l'OCR n'a pas pu le lire.`);
      }
    } catch (e) {
      setChequeOcrError(e instanceof Error ? e.message : 'Échec du scan OCR');
    } finally {
      setChequeScanning(false);
    }
  };

  const handleSubmit = (e?: React.FormEvent) => {
    if (e) e.preventDefault();
    setErr(null);
    const amount = parseFloat(form.amount);
    if (!Number.isFinite(amount) || amount <= 0) {
      setErr('Merci de renseigner un montant supérieur à 0.');
      return;
    }
    const payload: Parameters<typeof subRentalApi.addPayment>[1] = {
      amount,
      payment_method: form.payment_method,
      // Horodaté à l'enregistrement : le drawer peut rester ouvert longtemps.
      payment_date: new Date().toISOString().split('T')[0],
      reference: form.reference || undefined,
      notes: form.notes || undefined,
    };
    if (form.payment_method === 'cheque') {
      payload.check_number = form.check_number || undefined;
      payload.check_bank = form.check_bank || undefined;
      payload.check_date = form.check_date || undefined;
    }
    // Une preuve vaut pour tous les modes : virement, espèces, chèque.
    payload.cheque_document_id = form.cheque_document_id || undefined;
    mutation.mutate(payload);
  };

  return (
    <DrawerPanel open={open} title="Nouveau paiement fournisseur" onClose={onClose}>
      <form onSubmit={handleSubmit} className="space-y-4">
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <label className="block">
            <span className="mb-1 block text-[11px] font-black uppercase tracking-wider text-slate-500">Montant (MAD) *</span>
            <input className="df-input w-full" type="number" step="0.01" min="0.01" value={form.amount} onChange={set('amount')} required />
          </label>
          <label className="block">
            <span className="mb-1 block text-[11px] font-black uppercase tracking-wider text-slate-500">Date & heure paiement</span>
            {/* Horodatage de l'encaissement : relevé par le système, pas saisi. */}
            <DateField className="df-input w-full bg-slate-50 text-slate-500" value={form.payment_date} onChange={() => {}} disabled />
          </label>
          <label className="block sm:col-span-2">
            <span className="mb-1 block text-[11px] font-black uppercase tracking-wider text-slate-500">Mode paiement *</span>
            <select className="df-input w-full" value={form.payment_method} onChange={set('payment_method')}>
              <option value="cash">Espèces</option>
              <option value="bank_transfer">Virement</option>
              <option value="cheque">Chèque</option>
              <option value="card">Carte</option>
              <option value="other">Autre</option>
            </select>
          </label>
          <label className="block sm:col-span-2">
            <span className="mb-1 block text-[11px] font-black uppercase tracking-wider text-slate-500">Référence</span>
            <input className="df-input w-full" placeholder="Référence externe, n° reçu…" value={form.reference} onChange={set('reference')} />
          </label>
        </div>

        {form.payment_method === 'cheque' && (
          <div className="rounded-2xl border border-indigo-200 bg-indigo-50/50 p-4 space-y-3">
            <div className="flex items-center justify-between">
              <span className="text-[11px] font-black uppercase tracking-wider text-indigo-800">Scanner un chèque</span>
              <span className="text-[10px] text-indigo-600">Photo ou upload — remplissage auto par OCR</span>
            </div>
            <div className="flex gap-2">
              <label className="flex flex-1 cursor-pointer items-center justify-center rounded-xl border border-indigo-200 bg-white px-3 py-2 text-xs font-bold text-indigo-700 hover:bg-indigo-50">
                <input type="file" accept="image/*,application/pdf" className="hidden" onChange={async (e) => {
                  const f = e.target.files?.[0]; if (f) await applyChequeScan(f); e.target.value = '';
                }} />
                {chequeScanning ? 'Analyse en cours…' : 'Importer un fichier'}
              </label>
              <label className="flex flex-1 cursor-pointer items-center justify-center rounded-xl border border-indigo-200 bg-white px-3 py-2 text-xs font-bold text-indigo-700 hover:bg-indigo-50">
                <input type="file" accept="image/*" capture="environment" className="hidden" onChange={async (e) => {
                  const f = e.target.files?.[0]; if (f) await applyChequeScan(f); e.target.value = '';
                }} />
                {chequeScanning ? 'Analyse…' : 'Prendre une photo'}
              </label>
            </div>
            {chequeAlreadyUsed && (
              <div className="rounded-xl border-2 border-rose-300 bg-rose-50 px-3.5 py-3 text-xs font-bold text-rose-800">
                ⚠ {chequeAlreadyUsed}
              </div>
            )}
            {chequeOcrError && (
              <div className="rounded-lg bg-rose-50 px-3 py-1.5 text-xs text-rose-700">{chequeOcrError}</div>
            )}
            {chequeNotice && (
              <div className="rounded-lg bg-amber-50 px-3 py-1.5 text-xs font-semibold text-amber-800">{chequeNotice}</div>
            )}
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
              <label className="block">
                <span className="mb-1 block text-[10px] font-black uppercase tracking-wider text-slate-500">N° chèque</span>
                <input className="df-input w-full" value={form.check_number} onChange={set('check_number')} />
              </label>
              <label className="block">
                <span className="mb-1 block text-[10px] font-black uppercase tracking-wider text-slate-500">Banque</span>
                <input className="df-input w-full" value={form.check_bank} onChange={set('check_bank')} />
              </label>
              <label className="block">
                <span className="mb-1 block text-[10px] font-black uppercase tracking-wider text-slate-500">Date du chèque</span>
                <DateField className="df-input w-full" value={form.check_date} onChange={setField('check_date')} />
              </label>
            </div>
          </div>
        )}

        <ProofUploader
          documentId={form.cheque_document_id || null}
          onUploaded={(id) => setForm((f) => ({ ...f, cheque_document_id: id }))}
          onCleared={() => setForm((f) => ({ ...f, cheque_document_id: '' }))}
        />

        <label className="block">
          <span className="mb-1 block text-[11px] font-black uppercase tracking-wider text-slate-500">Notes</span>
          <textarea className="df-input w-full resize-none" rows={3} value={form.notes} onChange={set('notes')} />
        </label>

        {(err || mutation.error) && (
          <div className="rounded-xl border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">
            {err ?? (mutation.error as Error | undefined)?.message ?? 'Erreur inconnue lors de l\'enregistrement.'}
          </div>
        )}

        <div className="flex justify-end gap-2 pt-2">
          <button type="button" onClick={onClose} className="df-btn df-btn--ghost">Annuler</button>
          <button
            type="submit"
            disabled={mutation.isPending || !!chequeAlreadyUsed}
            onClick={(e) => {
              // Fallback in case the surrounding <form>'s submit event is
              // intercepted; ensures a click always reaches handleSubmit.
              if (e.currentTarget.form) return; // <form> will handle it
              e.preventDefault();
              handleSubmit();
            }}
            className="df-btn df-btn--primary"
          >
            {mutation.isPending ? 'Enregistrement…' : 'Enregistrer le paiement'}
          </button>
        </div>
      </form>
    </DrawerPanel>
  );
}

export const SubRentalDetailPage: React.FC = () => {
  const { id } = useParams<{ id: string }>();
  const navigate = useNavigate();
  const qc = useQueryClient();
  const apiReady = !!getApiBase();
  const [tab, setTab] = useState<Tab>('overview');
  const [showReturn, setShowReturn] = useState(false);
  const [showPayment, setShowPayment] = useState(false);

  const contractQ = useQuery({
    queryKey: ['sub-rental', id],
    queryFn: () => subRentalApi.get(id!),
    enabled: !!id && apiReady,
  });

  const paymentsQ = useQuery({
    queryKey: ['sub-rental', id, 'payments'],
    queryFn: () => subRentalApi.payments(id!),
    enabled: !!id && apiReady && tab === 'payments',
  });

  const profitQ = useQuery({
    queryKey: ['sub-rental', id, 'profitability'],
    queryFn: () => subRentalApi.profitability(id!),
    enabled: !!id && apiReady && tab === 'profitability',
  });

  const activateMutation = useMutation({
    mutationFn: () => subRentalApi.activate(id!),
    onSuccess: () => qc.invalidateQueries({ queryKey: ['sub-rental', id] }),
  });

  const closeMutation = useMutation({
    mutationFn: (force: boolean = false) => subRentalApi.close(id!, force),
    onSuccess: () => qc.invalidateQueries({ queryKey: ['sub-rental', id] }),
  });

  if (!apiReady) return <div className="p-6 text-sm text-slate-600">API non configurée.</div>;
  if (contractQ.isLoading) return <div className="p-6 text-sm text-slate-500">Chargement…</div>;
  if (contractQ.isError) return <div className="p-6 text-sm text-red-600">Contrat introuvable.</div>;

  const c = contractQ.data?.data;
  if (!c) return null;

  const isActive = c.status === 'active';
  const isDraft = c.status === 'draft';
  const isReturned = c.status === 'returned';
  const isOverdue = isActive && new Date(c.end_date) < new Date();

  const vehicle = c.vehicle as any;
  const agency = c.supplier_agency;

  return (
    <div className="space-y-5">
      {/* Header */}
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <div className="flex items-center gap-2">
            <Link to="/fleet/sub-rentals" className="text-sm text-slate-400 hover:text-slate-700">← Sous-locations</Link>
          </div>
          <h1 className="mt-1 text-xl font-bold text-slate-900">{c.contract_number}</h1>
          <p className="text-sm text-slate-500">{agency?.name ?? '—'} · {new Date(c.start_date).toLocaleDateString('fr-MA')} → {new Date(c.end_date).toLocaleDateString('fr-MA')}</p>
        </div>
        <div className="flex flex-wrap gap-2">
          {isDraft && (
            <button
              onClick={() => activateMutation.mutate()}
              disabled={activateMutation.isPending}
              className="rounded-xl bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50"
            >
              {activateMutation.isPending ? 'Activation…' : 'Activer'}
            </button>
          )}
          {isActive && (
            <>
              <button onClick={() => setShowPayment(true)} className="rounded-xl border border-indigo-300 bg-indigo-50 px-4 py-2 text-sm font-semibold text-indigo-700 hover:bg-indigo-100">
                + Paiement fournisseur
              </button>
              <button onClick={() => setShowReturn(true)} className="rounded-xl bg-orange-600 px-4 py-2 text-sm font-semibold text-white hover:bg-orange-700">
                Retourner au fournisseur
              </button>
            </>
          )}
          {(isReturned || isActive) && c.status !== 'closed' && (
            <button
              onClick={() => {
                if (confirm('Clôturer ce contrat ?')) closeMutation.mutate(false);
              }}
              disabled={closeMutation.isPending}
              className="rounded-xl bg-slate-700 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800 disabled:opacity-50"
            >
              {closeMutation.isPending ? 'Clôture…' : 'Clôturer'}
            </button>
          )}
        </div>
      </div>

      {/* Status badges */}
      <div className="flex flex-wrap gap-2">
        <span className={`rounded-full px-3 py-1 text-xs font-bold ${
          isDraft ? 'bg-slate-100 text-slate-700' :
          isActive ? 'bg-emerald-100 text-emerald-800' :
          isReturned ? 'bg-blue-100 text-blue-800' :
          c.status === 'closed' ? 'bg-purple-100 text-purple-800' :
          'bg-red-100 text-red-700'
        }`}>
          {isDraft ? 'Brouillon' : isActive ? 'Actif' : isReturned ? 'Retourné' : c.status === 'closed' ? 'Clôturé' : 'Annulé'}
        </span>
        <span className={`rounded-full px-3 py-1 text-xs font-bold ${
          c.payment_status === 'paid' ? 'bg-green-100 text-green-800' :
          c.payment_status === 'partial' ? 'bg-amber-100 text-amber-800' :
          'bg-red-100 text-red-700'
        }`}>
          {c.payment_status === 'paid' ? 'Payé' : c.payment_status === 'partial' ? 'Partiellement payé' : 'Impayé'}
        </span>
        {isOverdue && <span className="rounded-full bg-red-600 px-3 py-1 text-xs font-bold text-white">EN RETARD</span>}
      </div>

      {/* Tabs */}
      <div className="flex border-b border-slate-200 overflow-x-auto">
        <TabBtn id="overview" active={tab} onClick={setTab} label="Vue générale" />
        <TabBtn id="vehicle" active={tab} onClick={setTab} label="Véhicule" />
        <TabBtn id="supplier" active={tab} onClick={setTab} label="Fournisseur" />
        <TabBtn id="payments" active={tab} onClick={setTab} label="Paiements" />
        <TabBtn id="profitability" active={tab} onClick={setTab} label="Rentabilité" />
        <TabBtn id="return" active={tab} onClick={setTab} label="Rapport retour" />
      </div>

      {/* Tab content */}
      <div className="rounded-2xl border border-slate-200 bg-white p-6">
        {tab === 'overview' && (
          <div className="space-y-4">
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <div>
                <h3 className="mb-2 text-xs font-bold uppercase text-slate-500">Contrat</h3>
                <InfoRow label="Numéro" value={c.contract_number} />
                <InfoRow label="Statut" value={fr(CONTRACT_STATUS_FR, c.status)} />
                <InfoRow label="Date de début" value={new Date(c.start_date).toLocaleDateString('fr-MA')} />
                <InfoRow label="Date de fin" value={new Date(c.end_date).toLocaleDateString('fr-MA')} />
                <InfoRow label="Jours" value={Math.max(1, Math.round((new Date(c.end_date).getTime() - new Date(c.start_date).getTime()) / 86400000))} />
              </div>
              <div>
                <h3 className="mb-2 text-xs font-bold uppercase text-slate-500">Coûts</h3>
                <InfoRow label="Coût journalier" value={`${Number(c.daily_cost).toLocaleString('fr-MA')} MAD`} />
                <InfoRow label="Coût total" value={`${Number(c.total_cost).toLocaleString('fr-MA')} MAD`} />
                <InfoRow label="Caution" value={c.deposit_amount ? `${Number(c.deposit_amount).toLocaleString('fr-MA')} MAD` : '—'} />
                <InfoRow label="Mode de paiement" value={
                  c.payment_method === 'cash' ? 'Espèces'
                    : c.payment_method === 'bank_transfer' ? 'Virement'
                    : c.payment_method === 'cheque' ? 'Chèque'
                    : c.payment_method === 'card' ? 'Carte'
                    : c.payment_method === 'other' ? 'Autre'
                    : c.payment_method
                } />
                <InfoRow label="Statut paiement" value={
                  c.payment_status === 'paid' ? 'Payé'
                    : c.payment_status === 'partial' ? 'Partiellement payé'
                    : c.payment_status === 'unpaid' ? 'Impayé'
                    : c.payment_status
                } />
              </div>
            </div>
            {c.notes && (
              <div className="rounded-xl bg-slate-50 p-4">
                <p className="text-xs font-semibold text-slate-500 mb-1">Notes</p>
                <p className="text-sm text-slate-700 whitespace-pre-line">{c.notes}</p>
              </div>
            )}
          </div>
        )}

        {tab === 'vehicle' && (
          <div>
            <h3 className="mb-3 text-xs font-bold uppercase text-slate-500">Véhicule</h3>
            {vehicle ? (
              <>
                <InfoRow label="Immatriculation" value={vehicle.registration_number} />
                <InfoRow label="Marque" value={vehicle.brand?.name} />
                <InfoRow label="Modèle" value={vehicle.model?.name} />
                <InfoRow label="Année" value={vehicle.year} />
                <InfoRow label="Couleur" value={vehicle.color} />
                <InfoRow label="Kilométrage" value={vehicle.mileage_current ? `${vehicle.mileage_current.toLocaleString('fr-MA')} km` : undefined} />
                <InfoRow label="Statut propriété" value={fr(OWNERSHIP_FR, vehicle.ownership_status)} />
                <div className="mt-4">
                  <Link to={`/fleet/${vehicle.id}`} className="text-sm font-semibold text-indigo-600 hover:underline">
                    Voir le véhicule dans la flotte →
                  </Link>
                </div>
              </>
            ) : (
              <>
                <p className="text-xs text-amber-600 mb-3">Aucun véhicule lié (véhicule externe)</p>
                {c.external_vehicle_identity && (
                  <>
                    <InfoRow label="Immatriculation" value={c.external_vehicle_identity.registration_number} />
                    <InfoRow label="Marque" value={c.external_vehicle_identity.brand_name} />
                    <InfoRow label="Modèle" value={c.external_vehicle_identity.model_name} />
                    <InfoRow label="Année" value={c.external_vehicle_identity.year} />
                    <InfoRow label="Couleur" value={c.external_vehicle_identity.color} />
                    <InfoRow label="Kilométrage initial" value={c.external_vehicle_identity.mileage ? `${c.external_vehicle_identity.mileage.toLocaleString('fr-MA')} km` : undefined} />
                  </>
                )}
              </>
            )}
          </div>
        )}

        {tab === 'supplier' && (
          <div>
            <h3 className="mb-3 text-xs font-bold uppercase text-slate-500">Agence fournisseur</h3>
            {agency ? (
              <>
                <InfoRow label="Nom" value={agency.name} />
                <InfoRow label="Contact" value={agency.contact_person} />
                <InfoRow label="Téléphone" value={agency.phone} />
                <InfoRow label="Email" value={agency.email} />
                <InfoRow label="Ville" value={agency.city} />
                <InfoRow label="ICE" value={agency.ice} />
                <InfoRow label="RC" value={agency.rc} />
                <InfoRow label="Statut" value={
                  <span className={`rounded-full px-2 py-0.5 text-[11px] font-bold ${agency.status === 'blacklisted' ? 'bg-red-100 text-red-700' : agency.status === 'active' ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-600'}`}>
                    {fr(AGENCY_STATUS_FR, agency.status)}
                  </span>
                } />
                <div className="mt-4">
                  <Link to={`/fleet/supplier-agencies`} className="text-sm font-semibold text-indigo-600 hover:underline">
                    Gérer les agences →
                  </Link>
                </div>
              </>
            ) : (
              <p className="text-sm text-slate-400">Aucune agence liée.</p>
            )}
          </div>
        )}

        {tab === 'payments' && (
          <div className="space-y-4">
            <div className="flex items-center justify-between">
              <h3 className="text-xs font-bold uppercase text-slate-500">Paiements fournisseur</h3>
              {isActive && (
                <button onClick={() => setShowPayment(true)} className="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-bold text-white hover:bg-indigo-700">
                  + Paiement
                </button>
              )}
            </div>
            {paymentsQ.isError && (
              // Sans ça, un refus du serveur s'affichait comme « aucun paiement »
              // et un solde à zéro : on montre la vraie raison.
              <div className="rounded-xl border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">
                Impossible de charger les paiements : {(paymentsQ.error as Error | undefined)?.message ?? 'erreur inconnue'}
                {(paymentsQ.error as { status?: number } | undefined)?.status === 403
                  && " — votre profil n'a pas le droit « paiements sous-location »."}
              </div>
            )}
            {paymentsQ.isLoading ? (
              <p className="text-sm text-slate-500">Chargement…</p>
            ) : (
              <>
                <div className="grid grid-cols-3 gap-3">
                  <div className="rounded-xl border border-slate-200 p-3 text-center">
                    <p className="text-xs font-semibold text-slate-500">Coût total</p>
                    <p className="text-lg font-bold text-slate-800">{Number(c.total_cost).toLocaleString('fr-MA')} MAD</p>
                  </div>
                  <div className="rounded-xl border border-green-200 bg-green-50 p-3 text-center">
                    <p className="text-xs font-semibold text-green-600">Payé</p>
                    <p className="text-lg font-bold text-green-800">{(paymentsQ.data?.total_paid ?? 0).toLocaleString('fr-MA')} MAD</p>
                  </div>
                  <div className="rounded-xl border border-red-200 bg-red-50 p-3 text-center">
                    <p className="text-xs font-semibold text-red-500">Solde</p>
                    <p className="text-lg font-bold text-red-700">{(paymentsQ.data?.remaining_balance ?? 0).toLocaleString('fr-MA')} MAD</p>
                  </div>
                </div>
                {(paymentsQ.data?.payments ?? []).length === 0 ? (
                  <p className="text-sm text-slate-400">Aucun paiement enregistré.</p>
                ) : (
                  <table className="w-full text-sm">
                    <thead className="border-b border-slate-200 bg-slate-50 text-xs font-semibold uppercase text-slate-500">
                      <tr>
                        <th className="px-3 py-2 text-left">Date</th>
                        <th className="px-3 py-2 text-right">Montant</th>
                        <th className="px-3 py-2 text-left">Mode</th>
                        <th className="px-3 py-2 text-left">Référence</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                      {(paymentsQ.data?.payments ?? []).map((p: SubRentalPayment) => (
                        <tr key={p.id}>
                          <td className="px-3 py-2 text-slate-600">{new Date(p.payment_date).toLocaleDateString('fr-MA')}</td>
                          <td className="px-3 py-2 text-right font-mono font-semibold text-slate-800">{Number(p.amount).toLocaleString('fr-MA')} MAD</td>
                          <td className="px-3 py-2 text-slate-600">{fr(METHOD_FR, p.payment_method)}</td>
                          <td className="px-3 py-2 text-slate-500 text-xs">
                            {p.reference ?? '—'}
                            <div className="mt-0.5"><ScanProofLink entityType="sub_rental_payment" entityId={p.id} /></div>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                )}
              </>
            )}
          </div>
        )}

        {tab === 'profitability' && (
          <div className="space-y-4">
            <h3 className="text-xs font-bold uppercase text-slate-500">Analyse de rentabilité</h3>
            {profitQ.isLoading ? (
              <p className="text-sm text-slate-500">Calcul en cours…</p>
            ) : profitQ.data ? (
              <>
                <div className="grid grid-cols-2 gap-4 sm:grid-cols-4">
                  {[
                    { label: 'Coût fournisseur', value: profitQ.data.data.supplier_cost, color: 'text-red-700', bg: 'bg-red-50 border-red-200' },
                    { label: 'Revenus client', value: profitQ.data.data.customer_revenue, color: 'text-green-700', bg: 'bg-green-50 border-green-200' },
                    { label: 'Marge', value: profitQ.data.data.margin, color: profitQ.data.data.margin >= 0 ? 'text-emerald-700' : 'text-red-700', bg: profitQ.data.data.margin >= 0 ? 'bg-emerald-50 border-emerald-200' : 'bg-red-50 border-red-200' },
                    { label: 'Marge %', value: `${profitQ.data.data.margin_percentage}%`, isText: true, color: profitQ.data.data.margin >= 0 ? 'text-emerald-700' : 'text-red-700', bg: profitQ.data.data.margin >= 0 ? 'bg-emerald-50 border-emerald-200' : 'bg-red-50 border-red-200' },
                  ].map(({ label, value, color, bg, isText }) => (
                    <div key={label} className={`rounded-2xl border p-4 ${bg}`}>
                      <p className="text-xs font-semibold text-slate-500">{label}</p>
                      <p className={`mt-1 text-xl font-bold ${color}`}>
                        {isText ? value : `${Number(value).toLocaleString('fr-MA')} MAD`}
                      </p>
                    </div>
                  ))}
                </div>
                <div className="rounded-xl border border-slate-200 bg-slate-50 p-4 space-y-1">
                  <InfoRow label="Jours loués" value={profitQ.data.data.days_count} />
                  <InfoRow label="Coût/jour" value={`${Number(profitQ.data.data.daily_cost).toLocaleString('fr-MA')} MAD`} />
                  <InfoRow label="Montant payé" value={`${Number(profitQ.data.data.total_paid).toLocaleString('fr-MA')} MAD`} />
                  <InfoRow label="Solde restant" value={`${Number(profitQ.data.data.remaining_balance).toLocaleString('fr-MA')} MAD`} />
                </div>
              </>
            ) : null}
          </div>
        )}

        {tab === 'return' && (
          <div>
            <h3 className="mb-3 text-xs font-bold uppercase text-slate-500">Rapport de retour</h3>
            {(c as any).return_report ? (
              <>
                <InfoRow label="Date retour" value={new Date((c as any).return_report.returned_at).toLocaleDateString('fr-MA')} />
                <InfoRow label="Kilométrage" value={(c as any).return_report.odometer_km ? `${(c as any).return_report.odometer_km.toLocaleString('fr-MA')} km` : undefined} />
                <InfoRow label="Niveau carburant" value={fr(FUEL_FR, (c as any).return_report.fuel_level)} />
                <InfoRow label="Signé par" value={(c as any).return_report.signed_by_supplier} />
                {(c as any).return_report.condition_notes && (
                  <div className="mt-3 rounded-xl bg-slate-50 p-3"><p className="text-xs font-semibold text-slate-500 mb-1">État</p><p className="text-sm">{(c as any).return_report.condition_notes}</p></div>
                )}
                {(c as any).return_report.damage_notes && (
                  <div className="mt-2 rounded-xl bg-red-50 p-3"><p className="text-xs font-semibold text-red-500 mb-1">Dommages</p><p className="text-sm text-red-700">{(c as any).return_report.damage_notes}</p></div>
                )}
                {(c as any).return_report.extra_charges && (
                  <div className="mt-2 rounded-xl bg-amber-50 p-3"><p className="text-xs font-semibold text-amber-600 mb-1">Frais supplémentaires</p><p className="text-sm font-bold text-amber-800">{Number((c as any).return_report.extra_charges).toLocaleString('fr-MA')} MAD</p></div>
                )}
              </>
            ) : (
              <div className="text-sm text-slate-400">
                {isActive ? (
                  <button onClick={() => setShowReturn(true)} className="text-indigo-600 hover:underline font-semibold">
                    Effectuer le retour au fournisseur →
                  </button>
                ) : (
                  <p>Aucun rapport de retour.</p>
                )}
              </div>
            )}
          </div>
        )}
      </div>

      {showReturn && id && <ReturnModal contractId={id} onClose={() => setShowReturn(false)} />}
      {id && <AddPaymentDrawer contractId={id} open={showPayment} onClose={() => setShowPayment(false)} />}
    </div>
  );
};
