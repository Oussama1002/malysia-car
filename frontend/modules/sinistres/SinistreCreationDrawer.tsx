import React, { useEffect, useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { DrawerPanel } from '@/modules/shared/components/DrawerPanel';
import { DateField } from '@/modules/shared/components/DateField';
import { SearchableSelect } from '@/modules/shared/components/SearchableSelect';
import { apiClient, ApiError } from '@/services/apiClient';
import { endpoints } from '@/services/endpoints';
import {
  sinistresApi,
  type ResponsibleParty,
  type SinistreDto,
  type SinistreSeverity,
} from '@/services/sinistresApi';
import { RESPONSIBLE_FR, SEVERITY_FR } from '@/modules/sinistres/sinistreLabels';

type VehicleRow = {
  id: string;
  registration_number?: string | null;
  brand?: { name?: string } | null;
  model?: { name?: string } | null;
};

const todayIso = () => new Date().toISOString().slice(0, 10);

const EMPTY = {
  accident_date: todayIso(),
  severity: 'minor' as SinistreSeverity,
  responsible_party: '' as ResponsibleParty | '',
  location: '',
  description: '',
  police_report_number: '',
  insurance_claim_number: '',
  estimated_damage_cost: '',
  third_party_name: '',
  third_party_cin: '',
  third_party_insurer: '',
  third_party_policy_number: '',
  third_party_license_plate: '',
};

/**
 * Déclaration de sinistre centralisée (spec §9) : utilisée par la liste
 * Sinistres, la fiche véhicule et le deep-link /sinistres/new?vehicle_id=&contract_id=.
 */
export const SinistreCreationDrawer: React.FC<{
  open: boolean;
  onClose: () => void;
  onCreated: (s: SinistreDto) => void;
  vehicleId?: string | null;
  contractId?: string | null;
}> = ({ open, onClose, onCreated, vehicleId: lockedVehicleId, contractId }) => {
  const [vehicleId, setVehicleId] = useState<string | null>(lockedVehicleId ?? null);
  const [form, setForm] = useState(EMPTY);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [submitted, setSubmitted] = useState(false);

  useEffect(() => {
    if (open) {
      setVehicleId(lockedVehicleId ?? null);
      setForm({ ...EMPTY, accident_date: todayIso() });
      setError(null);
      setSubmitted(false);
    }
  }, [open, lockedVehicleId]);

  const vehiclesQ = useQuery({
    queryKey: ['fleet', 'vehicles', 'sinistre-picker'],
    queryFn: async () => (await apiClient<{ data: VehicleRow[] }>(`${endpoints.fleet.list}?per_page=500`)).data,
    enabled: open && !lockedVehicleId,
  });

  const options = useMemo(
    () =>
      (vehiclesQ.data ?? []).map((v) => {
        const name = [v.brand?.name, v.model?.name].filter(Boolean).join(' ');
        const text = `${v.registration_number ?? '—'}${name ? ` · ${name}` : ''}`;
        return { value: v.id, label: text, displayText: text, searchText: text.toLowerCase() };
      }),
    [vehiclesQ.data],
  );

  const set = <K extends keyof typeof EMPTY>(k: K, v: (typeof EMPTY)[K]) => setForm((f) => ({ ...f, [k]: v }));
  const showThirdParty = form.responsible_party === 'third_party' || form.responsible_party === 'insurance';
  const canSubmit = !!vehicleId && !!form.accident_date;

  const submit = async () => {
    setSubmitted(true);
    if (!canSubmit || !vehicleId) return;
    setSaving(true);
    setError(null);
    const opt = (v: string) => (v.trim() === '' ? null : v.trim());
    try {
      const res = await sinistresApi.create(vehicleId, {
        accident_date: form.accident_date,
        severity: form.severity,
        responsible_party: form.responsible_party || null,
        contract_id: contractId ?? null,
        location: opt(form.location),
        description: opt(form.description),
        police_report_number: opt(form.police_report_number),
        insurance_claim_number: opt(form.insurance_claim_number),
        estimated_damage_cost: form.estimated_damage_cost === '' ? null : Number(form.estimated_damage_cost),
        third_party_name: showThirdParty ? opt(form.third_party_name) : null,
        third_party_cin: showThirdParty ? opt(form.third_party_cin) : null,
        third_party_insurer: showThirdParty ? opt(form.third_party_insurer) : null,
        third_party_policy_number: showThirdParty ? opt(form.third_party_policy_number) : null,
        third_party_license_plate: showThirdParty ? opt(form.third_party_license_plate) : null,
      });
      onCreated(res.data);
    } catch (e) {
      setError(e instanceof ApiError ? e.message : 'Déclaration impossible.');
    } finally {
      setSaving(false);
    }
  };

  return (
    <DrawerPanel open={open} title="Déclarer un sinistre" onClose={onClose} widthClass="max-w-xl">
      <div className="space-y-4">
        {!lockedVehicleId && (
          <div>
            <label className="df-label">Véhicule *</label>
            <SearchableSelect
              options={options}
              value={vehicleId}
              onChange={(v) => setVehicleId(v === null ? null : String(v))}
              placeholder={vehiclesQ.isLoading ? 'Chargement…' : 'Rechercher une immatriculation'}
              emptyMessage="Aucun véhicule"
            />
            {submitted && !vehicleId && <p className="mt-1 text-xs font-semibold text-rose-600">Requis pour continuer.</p>}
          </div>
        )}

        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <div>
            <label className="df-label">Date du sinistre *</label>
            <DateField value={form.accident_date} onChange={(v) => set('accident_date', v)} max={todayIso()} />
            {submitted && !form.accident_date && <p className="mt-1 text-xs font-semibold text-rose-600">Requis pour continuer.</p>}
          </div>
          <div>
            <label className="df-label">Gravité *</label>
            <select className="df-input w-full" value={form.severity} onChange={(e) => set('severity', e.target.value as SinistreSeverity)}>
              {(Object.keys(SEVERITY_FR) as SinistreSeverity[]).map((s) => (
                <option key={s} value={s}>{SEVERITY_FR[s]}</option>
              ))}
            </select>
          </div>
          <div>
            <label className="df-label">Responsable</label>
            <select className="df-input w-full" value={form.responsible_party} onChange={(e) => set('responsible_party', e.target.value as ResponsibleParty | '')}>
              <option value="">À déterminer</option>
              {(Object.keys(RESPONSIBLE_FR) as ResponsibleParty[]).map((r) => (
                <option key={r} value={r}>{RESPONSIBLE_FR[r]}</option>
              ))}
            </select>
          </div>
          <div>
            <label className="df-label">Coût estimé (MAD)</label>
            <input type="number" min={0} step="0.01" className="df-input w-full" value={form.estimated_damage_cost} onChange={(e) => set('estimated_damage_cost', e.target.value)} />
          </div>
          <div className="sm:col-span-2">
            <label className="df-label">Lieu</label>
            <input className="df-input w-full" value={form.location} onChange={(e) => set('location', e.target.value)} placeholder="Ex : Bd Zerktouni, Casablanca" />
          </div>
          <div>
            <label className="df-label">N° PV de police</label>
            <input className="df-input w-full" value={form.police_report_number} onChange={(e) => set('police_report_number', e.target.value)} />
          </div>
          <div>
            <label className="df-label">N° dossier assureur</label>
            <input className="df-input w-full" value={form.insurance_claim_number} onChange={(e) => set('insurance_claim_number', e.target.value)} />
          </div>
          <div className="sm:col-span-2">
            <label className="df-label">Description</label>
            <textarea rows={3} className="df-input w-full resize-none" value={form.description} onChange={(e) => set('description', e.target.value)} />
          </div>
        </div>

        {showThirdParty && (
          <fieldset className="rounded-xl border border-slate-200 p-4">
            <legend className="px-1 text-[11px] font-black uppercase tracking-wider text-slate-500">Tiers responsable</legend>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <div>
                <label className="df-label">Nom</label>
                <input className="df-input w-full" value={form.third_party_name} onChange={(e) => set('third_party_name', e.target.value)} />
              </div>
              <div>
                <label className="df-label">CIN</label>
                <input className="df-input w-full" value={form.third_party_cin} onChange={(e) => set('third_party_cin', e.target.value)} />
              </div>
              <div>
                <label className="df-label">Assureur</label>
                <input className="df-input w-full" value={form.third_party_insurer} onChange={(e) => set('third_party_insurer', e.target.value)} />
              </div>
              <div>
                <label className="df-label">N° police</label>
                <input className="df-input w-full" value={form.third_party_policy_number} onChange={(e) => set('third_party_policy_number', e.target.value)} />
              </div>
              <div>
                <label className="df-label">Immatriculation</label>
                <input className="df-input w-full" value={form.third_party_license_plate} onChange={(e) => set('third_party_license_plate', e.target.value)} />
              </div>
            </div>
          </fieldset>
        )}

        {contractId && (
          <p className="rounded-lg bg-indigo-50 px-3 py-2 text-xs font-semibold text-indigo-700">Le sinistre sera rattaché au contrat en cours.</p>
        )}
        {error && <p className="rounded-lg bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">{error}</p>}

        <div className="flex justify-end gap-2 border-t border-slate-100 pt-4">
          <button type="button" className="df-btn df-btn--subtle df-btn--sm" onClick={onClose} disabled={saving}>Annuler</button>
          <button type="button" className="df-btn df-btn--primary df-btn--sm" onClick={submit} disabled={saving}>
            {saving ? 'Enregistrement…' : 'Déclarer le sinistre'}
          </button>
        </div>
      </div>
    </DrawerPanel>
  );
};
