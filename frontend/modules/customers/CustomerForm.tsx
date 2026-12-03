import React, { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import type {
  Customer,
  CustomerCreatePayload,
  CustomerType,
  IndividualProfile,
  CompanyProfile,
} from '@/services/customersApi';
import type { Branch } from '@/services/adminApi';
import {
  CustomerIdentityScanner,
  type ScannedDocument,
  type ScannedIdentity,
} from '@/modules/customers/CustomerIdentityScanner';
import { COUNTRIES_FR } from '@/modules/customers/countries';
import { DateField } from '@/modules/shared/components/DateField';
import { companySettingsApi } from '@/services/companySettingsApi';
import { requiredDocsFor, parseRequiredDocsCsv } from '@/modules/shared/customerDocCatalog';

export const CustomerForm: React.FC<{
  mode: 'create' | 'edit';
  initial?: Customer | null;
  /** Pré-remplissage léger pour les créations à chaud (ex. depuis une
   *  demande du site public). Ignoré en mode `edit` : `initial` prime. */
  seed?: {
    first_name?: string;
    last_name?: string;
    phone?: string;
    email?: string;
  } | null;
  error: string | null;
  submitting: boolean;
  branches: Branch[];
  onCancel: () => void;
  /**
   * `scannedDocuments` carries the reader_documents IDs of the files
   * uploaded via the OCR scanner so the parent can attach them to the
   * newly-created customer.
   */
  onSubmit: (payload: CustomerCreatePayload, scannedDocuments: ScannedDocument[]) => void;
}> = ({ mode, initial, seed, error, submitting, branches, onCancel, onSubmit }) => {
  const [scannedDocs, setScannedDocs] = useState<ScannedDocument[]>([]);
  const [type, setType] = useState<CustomerType>(initial?.customer_type ?? 'PARTICULIER');
  const [customerCode, setCustomerCode] = useState(initial?.customer_code ?? '');
  const [status, setStatus] = useState<Customer['status']>(initial?.status ?? 'active');
  const [language, setLanguage] = useState<string>(initial?.preferred_language ?? 'fr');
  const [typeInitFromSettings, setTypeInitFromSettings] = useState(false);
  const [langInitFromSettings, setLangInitFromSettings] = useState(false);
  const [branchId, setBranchId] = useState<string>(initial?.branch_id ?? '');
  const [sourceChannel, setSourceChannel] = useState(initial?.source_channel ?? '');

  const [individual, setIndividual] = useState<Partial<IndividualProfile>>(
    initial?.individual_profile ?? {
      first_name: mode === 'create' ? (seed?.first_name ?? '') : '',
      last_name: mode === 'create' ? (seed?.last_name ?? '') : '',
      nationality: 'Maroc',
    },
  );
  const [company, setCompany] = useState<Partial<CompanyProfile>>(initial?.company_profile ?? { legal_name: '' });

  // Catalogue de documents requis : copié de /settings/parameters → Clients.
  // Le scanner OCR masque les slots non requis, et un petit panneau rappelle
  // à l'agent la liste à collecter sur la fiche.
  const settingsQ = useQuery({
    queryKey: ['company-settings'],
    queryFn: async () => (await companySettingsApi.get()).data,
    staleTime: 5 * 60 * 1000,
  });

  // Paramètres → Clients : seed le formulaire avec le type et la langue
  // par défaut la toute première fois que les settings arrivent (mode
  // création uniquement, et uniquement si l'agent n'a pas déjà touché).
  React.useEffect(() => {
    if (mode !== 'create' || !settingsQ.data) return;
    const defType = settingsQ.data.clients?.default_customer_type;
    if (!typeInitFromSettings && !initial?.customer_type && defType === 'entreprise') {
      setType('ENTREPRISE');
      setTypeInitFromSettings(true);
    } else if (!typeInitFromSettings) {
      setTypeInitFromSettings(true);
    }
    const defLang = settingsQ.data.clients?.default_customer_language;
    if (!langInitFromSettings && !initial?.preferred_language && defLang) {
      setLanguage(defLang);
      setLangInitFromSettings(true);
    } else if (!langInitFromSettings) {
      setLangInitFromSettings(true);
    }
  }, [mode, settingsQ.data, initial?.customer_type, initial?.preferred_language, typeInitFromSettings, langInitFromSettings]);
  const requiredCsv = type === 'ENTREPRISE'
    ? settingsQ.data?.clients?.required_documents_entreprise
    : settingsQ.data?.clients?.required_documents_individual;
  const requiredCodes = parseRequiredDocsCsv(requiredCsv);
  const requiredDocs = requiredDocsFor(type === 'ENTREPRISE' ? 'ENTREPRISE' : 'PARTICULIER', requiredCsv);

  // Optional primary contact + address created with the customer
  const [phone, setPhone] = useState(mode === 'create' ? (seed?.phone ?? '') : '');
  const [email, setEmail] = useState(mode === 'create' ? (seed?.email ?? '') : '');
  const [addressLine, setAddressLine] = useState('');
  const [city, setCity] = useState('');

  const submit = (e: React.FormEvent) => {
    e.preventDefault();
    const payload: CustomerCreatePayload = {
      customer_type: type,
      customer_code: customerCode || undefined,
      status,
      preferred_language: language as 'fr' | 'en' | 'ar',
      branch_id: branchId || null,
      source_channel: sourceChannel || undefined,
      contacts: [],
      addresses: [],
    };
    if (type === 'PARTICULIER') {
      payload.individual_profile = {
        ...individual,
        first_name: individual.first_name ?? '',
        last_name: individual.last_name ?? '',
      };
    } else {
      payload.company_profile = { ...company, legal_name: company.legal_name ?? '' };
    }
    if (phone) {
      payload.contacts!.push({ contact_type: 'phone', value: phone, is_primary: true });
    }
    if (email) {
      payload.contacts!.push({ contact_type: 'email', value: email, is_primary: true });
    }
    if (addressLine) {
      payload.addresses!.push({
        address_type: 'home',
        address_line_1: addressLine,
        city: city || null,
        country_code: 'MA',
        is_primary: true,
      });
    }
    onSubmit(payload, scannedDocs);
  };

  return (
    <form onSubmit={submit} className="space-y-5">
      {error && (
        <div className="rounded-xl border border-rose-200 bg-rose-50 px-3 py-2 text-sm font-semibold text-rose-800">
          {error}
        </div>
      )}

      {/* Type selector */}
      <div>
        <div className="mb-2 text-xs font-bold uppercase tracking-wider text-slate-500">Type de client</div>
        <div className="grid grid-cols-2 gap-2">
          {(['PARTICULIER', 'ENTREPRISE'] as CustomerType[]).map((t) => (
            <button
              key={t}
              type="button"
              onClick={() => setType(t)}
              disabled={mode === 'edit'}
              className={`rounded-xl border px-4 py-3 text-sm font-bold transition ${
                type === t ? 'border-indigo-400 bg-indigo-50 text-indigo-900' : 'border-slate-200 text-slate-600'
              } ${mode === 'edit' ? 'opacity-60' : ''}`}
            >
              {t === 'PARTICULIER' ? 'Particulier' : 'Entreprise'}
            </button>
          ))}
        </div>
      </div>

      {/*
        Dossier metadata is intentionally not rendered:
          - customer_code  → backend auto-generates when empty
          - branch_id      → defaults to user's branch on the API
          - status         → defaults to "active"
          - preferred_language → defaults to "fr"
          - source_channel → optional, omitted for a leaner form
        The state still carries these values and they go out with the submit.
      */}

      {type === 'PARTICULIER' ? (
        <section className="space-y-3">
          <SectionTitle>Identité particulier</SectionTitle>
          {mode === 'create' ? (
            <CustomerIdentityScanner
              requiredCodes={requiredCodes}
              onPrefill={({ address, ...scanned }: ScannedIdentity) => {
                setIndividual((prev) => ({ ...prev, ...scanned }));
                // L'adresse n'appartient pas à l'identité : elle alimente le
                // bloc adresse, et ne remplace pas une saisie déjà faite.
                if (address) setAddressLine((prev) => prev || address);
              }}
              onScanComplete={(scan) =>
                setScannedDocs((prev) =>
                  prev.some((s) => s.documentId === scan.documentId) ? prev : [...prev, scan],
                )
              }
            />
          ) : null}
          <RequiredDocumentsChecklist docs={requiredDocs} />
          <div className="grid gap-3 md:grid-cols-2">
            <Field label="Prénom">
              <input
                className="df-input"
                required
                value={individual.first_name ?? ''}
                onChange={(e) => setIndividual((p) => ({ ...p, first_name: e.target.value }))}
              />
            </Field>
            <Field label="Nom">
              <input
                className="df-input"
                required
                value={individual.last_name ?? ''}
                onChange={(e) => setIndividual((p) => ({ ...p, last_name: e.target.value }))}
              />
            </Field>
            <Field label="CIN">
              <input
                className="df-input"
                value={individual.national_id_number ?? ''}
                onChange={(e) => setIndividual((p) => ({ ...p, national_id_number: e.target.value }))}
              />
            </Field>
            <Field label="Passeport">
              <input
                className="df-input"
                value={individual.passport_number ?? ''}
                onChange={(e) => setIndividual((p) => ({ ...p, passport_number: e.target.value }))}
              />
            </Field>
            <Field label="Date de naissance">
              <DateField
                className="df-input"
                value={individual.date_of_birth ?? ''}
                onChange={(dfValue) => setIndividual((p) => ({ ...p, date_of_birth: dfValue }))}
              />
            </Field>
            <Field label="Nationalité">
              <select
                className="df-input"
                value={individual.nationality ?? ''}
                onChange={(e) => setIndividual((p) => ({ ...p, nationality: e.target.value }))}
              >
                <option value="">—</option>
                {COUNTRIES_FR.map((c) => (
                  <option key={c} value={c}>
                    {c}
                  </option>
                ))}
                {individual.nationality && !COUNTRIES_FR.includes(individual.nationality) ? (
                  <option value={individual.nationality}>{individual.nationality}</option>
                ) : null}
              </select>
            </Field>
            <Field label="Permis de conduire n°">
              <input
                className="df-input"
                value={individual.driving_license_number ?? ''}
                onChange={(e) => setIndividual((p) => ({ ...p, driving_license_number: e.target.value }))}
              />
            </Field>
            <Field label="Expiration permis">
              <DateField
                className="df-input"
                value={individual.driving_license_expiry ?? ''}
                onChange={(dfValue) => setIndividual((p) => ({ ...p, driving_license_expiry: dfValue }))}
              />
            </Field>
            <Field label="Profession">
              <input
                className="df-input"
                value={individual.profession ?? ''}
                onChange={(e) => setIndividual((p) => ({ ...p, profession: e.target.value }))}
              />
            </Field>
          </div>
        </section>
      ) : (
        <section className="space-y-3">
          <SectionTitle>Identité entreprise</SectionTitle>
          <RequiredDocumentsChecklist docs={requiredDocs} />
          <div className="grid gap-3 md:grid-cols-2">
            <Field label="Raison sociale">
              <input
                className="df-input"
                required
                value={company.legal_name ?? ''}
                onChange={(e) => setCompany((p) => ({ ...p, legal_name: e.target.value }))}
              />
            </Field>
            <Field label="Nom commercial">
              <input
                className="df-input"
                value={company.trade_name ?? ''}
                onChange={(e) => setCompany((p) => ({ ...p, trade_name: e.target.value }))}
              />
            </Field>
            <Field label="RC (Registre de commerce)">
              <input
                className="df-input"
                value={company.registration_number ?? ''}
                onChange={(e) => setCompany((p) => ({ ...p, registration_number: e.target.value }))}
              />
            </Field>
            <Field label="ICE">
              <input
                className="df-input"
                value={company.ice ?? ''}
                onChange={(e) => setCompany((p) => ({ ...p, ice: e.target.value }))}
              />
            </Field>
            <Field label="Identifiant fiscal (IF)">
              <input
                className="df-input"
                value={company.tax_identifier ?? ''}
                onChange={(e) => setCompany((p) => ({ ...p, tax_identifier: e.target.value }))}
              />
            </Field>
            <Field label="N° CNSS">
              <input
                className="df-input"
                value={company.cnss_number ?? ''}
                onChange={(e) => setCompany((p) => ({ ...p, cnss_number: e.target.value }))}
              />
            </Field>
            <Field label="Date d'immatriculation">
              <DateField
                className="df-input"
                value={company.incorporation_date ?? ''}
                onChange={(dfValue) => setCompany((p) => ({ ...p, incorporation_date: dfValue }))}
              />
            </Field>
            <Field label="Activité">
              <input
                className="df-input"
                value={company.business_activity ?? ''}
                onChange={(e) => setCompany((p) => ({ ...p, business_activity: e.target.value }))}
              />
            </Field>
            <Field label="CA annuel (MAD)">
              <input
                type="number"
                step="0.01"
                className="df-input"
                value={company.annual_turnover ?? ''}
                onChange={(e) =>
                  setCompany((p) => ({ ...p, annual_turnover: e.target.value ? Number(e.target.value) : null }))
                }
              />
            </Field>
            <Field label="Représentant légal">
              <input
                className="df-input"
                value={company.legal_representative_name ?? ''}
                onChange={(e) => setCompany((p) => ({ ...p, legal_representative_name: e.target.value }))}
              />
            </Field>
            <Field label="CIN du représentant">
              <input
                className="df-input"
                value={company.legal_representative_id_number ?? ''}
                onChange={(e) => setCompany((p) => ({ ...p, legal_representative_id_number: e.target.value }))}
              />
            </Field>
          </div>
        </section>
      )}

      {mode === 'create' && (
        <section className="space-y-3">
          <SectionTitle>Coordonnées (facultatif)</SectionTitle>
          <div className="grid gap-3 md:grid-cols-2">
            <Field label="Téléphone">
              <input className="df-input" value={phone} onChange={(e) => setPhone(e.target.value)} />
            </Field>
            <Field label="Email">
              <input type="email" className="df-input" value={email} onChange={(e) => setEmail(e.target.value)} />
            </Field>
            <Field label="Adresse">
              <input
                className="df-input"
                value={addressLine}
                onChange={(e) => setAddressLine(e.target.value)}
                placeholder="Rue, n°, appartement"
              />
            </Field>
            <Field label="Ville">
              <input className="df-input" value={city} onChange={(e) => setCity(e.target.value)} />
            </Field>
          </div>
        </section>
      )}

      <div className="sticky bottom-0 -mx-5 -mb-5 flex justify-end gap-2 border-t border-slate-100 bg-white/90 px-5 py-4 backdrop-blur">
        <button type="button" onClick={onCancel} className="df-btn df-btn--ghost">
          Annuler
        </button>
        <button type="submit" disabled={submitting} className="df-btn df-btn--primary disabled:opacity-60">
          {submitting ? 'Enregistrement…' : mode === 'create' ? 'Créer le client' : 'Mettre à jour'}
        </button>
      </div>
    </form>
  );
};

const Field: React.FC<{ label: string; children: React.ReactNode }> = ({ label, children }) => (
  <div>
    <label className="mb-1 block text-xs font-bold uppercase tracking-wider text-slate-500">{label}</label>
    {children}
  </div>
);

const SectionTitle: React.FC<{ children: React.ReactNode }> = ({ children }) => (
  <h3 className="text-sm font-black uppercase tracking-wider text-slate-700">{children}</h3>
);

/** Liste à cocher mentale pour l'agent : les documents configurés dans
 *  Paramètres → Clients. Ne stocke rien — c'est un rappel de dossier.
 *  La liste disparaît quand aucun document n'est requis pour éviter un bloc vide. */
const RequiredDocumentsChecklist: React.FC<{
  docs: ReadonlyArray<{ code: string; label: string; sub: string }>;
}> = ({ docs }) => {
  if (!docs.length) return null;
  return (
    <div className="rounded-xl border border-slate-200 bg-slate-50/60 p-3">
      <div className="mb-2 text-[11px] font-bold uppercase tracking-widest text-slate-500">
        Documents à collecter sur la fiche
      </div>
      <ul className="grid gap-1 md:grid-cols-2">
        {docs.map((d) => (
          <li key={d.code} className="flex items-start gap-2 text-xs text-slate-700">
            <span aria-hidden className="mt-[2px] text-slate-400">•</span>
            <span>
              <span className="font-semibold">{d.label}</span>
              <span className="text-slate-500"> — {d.sub}</span>
            </span>
          </li>
        ))}
      </ul>
    </div>
  );
};
