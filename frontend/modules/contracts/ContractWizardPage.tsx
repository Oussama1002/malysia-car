import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient, getApiBase } from '@/services/apiClient';
import { queryKeys } from '@/services/queryKeys';
import { companySettingsApi } from '@/services/companySettingsApi';
import { listFranchiseRules, resolveFranchise } from '@/services/franchiseRulesApi';
import { ContractPaperPreview } from '@/modules/contracts/ContractPaperPreview';
import { ChequeDuplicateWarning } from '@/modules/shared/components/ChequeDuplicateWarning';
import type { CustomerDto, FleetVehicleDto } from '@/services/dtos';

/** Fleet row plus the live usage flags the vehicles endpoint resolves. */
type WizardVehicle = FleetVehicleDto & {
  hasActiveReservation?: boolean;
  hasActiveContract?: boolean;
  insuranceDeductible?: number;
  brandId?: string | null;
  modelId?: string | null;
};

/** Véhicule pris en sous-location : la valeur varie selon l'origine des données. */
function isSubRental(ownership?: string | null): boolean {
  const value = String(ownership ?? '').toLowerCase();

  return value === 'sub_rented' || value === 'sub_rental';
}

/** French availability of a vehicle, reservations and contracts included. */
function vehicleAvailability(v: WizardVehicle): { label: string; free: boolean } {
  const status = String(v.status).toUpperCase();
  if (status === 'MAINTENANCE') return { label: 'En maintenance', free: false };
  if (status === 'IN_REPAIR') return { label: 'En réparation', free: false };
  if (status === 'RENTED' || v.hasActiveContract) return { label: 'Loué', free: false };
  if (v.hasActiveReservation) return { label: 'Réservé', free: false };
  if (status === 'AVAILABLE') return { label: 'Disponible', free: true };
  return { label: status || '—', free: false };
}
import { Icon, type IconName } from '@/modules/shared/components/Icon';
import { StatusChip } from '@/modules/shared/components/StatusChip';
import { UploadZone } from '@/modules/shared/components/UploadZone';
import { DrawerPanel } from '@/modules/shared/components/DrawerPanel';
import { formatCurrencyMad, formatDate } from '@/modules/shared/formatters';
import type { ContractType } from '@/services/dtos';
import { contractsApi } from '@/services/contractsApi';
import { documentsApi } from '@/services/documentsApi';
import { createPayment, type PaymentCreatePayload, type PaymentMethod } from '@/services/financeApi';
import { createEnvelope, sendEnvelope } from '@/services/signatureApi';
import { useAuthSession } from '@/modules/auth/AuthContext';
import { CustomerForm } from '@/modules/customers/CustomerForm';
import type { ScannedDocument } from '@/modules/customers/CustomerIdentityScanner';
import { createCustomer, type CustomerCreatePayload } from '@/services/customersApi';
import { listBranches, listUsers } from '@/services/adminApi';
import { ApiError } from '@/services/apiError';
import { documentReaderApi } from '@/services/documentReaderApi';
import { documentCenterApi, type DocumentCenterItem } from '@/services/documentCenterApi';
import { DateField } from '@/modules/shared/components/DateField';
import { requiredDocsFor } from '@/modules/shared/customerDocCatalog';

type StepKey = 'setup' | 'annex' | 'review';

interface PaymentEntry {
  id: string;
  method: string;
  amount: number | '';
  reference: string;
  chequeNumber: string;
  chequeBank?: string;
  chequeDate?: string;
}

interface Step {
  key: StepKey;
  title: string;
  hint: string;
  icon: IconName;
}

const STEPS: Step[] = [
  // Un seul écran de saisie qui réunit Client, Véhicule, Type et
  // Conditions — l'agent voit tout en bloc au lieu de cliquer entre
  // quatre étapes consécutives. Annexes et Validation conservent leur
  // étape dédiée.
  { key: 'annex', title: 'Annexes', hint: 'Pièces & justificatifs', icon: 'upload' },
  { key: 'setup', title: 'Détails contrat', hint: 'Client, véhicule, type, conditions', icon: 'doc' },
  { key: 'review', title: 'Validation', hint: 'Relecture & signature', icon: 'sign' },
];

const CONTRACT_TYPES: {
  value: ContractType;
  label: string;
  sub: string;
  icon: IconName;
  legal: string;
  ai?: string;
}[] = [
  {
    value: 'LLD',
    label: 'Location Longue Durée',
    sub: '',
    icon: 'key',
    legal: '',
  },
  {
    value: 'LOA',
    label: 'Location avec Option d\u2019Achat',
    sub: 'Valeur résiduelle fixée au contrat',
    icon: 'car',
    legal: 'DOC + Loi 31-08 · Valeur résiduelle obligatoire',
    ai: 'VR suggérée: 38% prix HT · risque client faible.',
  },
  {
    value: 'CREDIT_AUTO',
    label: 'Crédit Automobile',
    sub: 'Financement bancaire interne',
    icon: 'credit',
    legal: 'DOC + Bank Al-Maghrib · TAEG plafonné',
    ai: 'TAEG conseillé: 6.4% · score CNSS requis.',
  },
  {
    value: 'VENTE_VO',
    label: 'Vente Véhicule d\u2019Occasion',
    sub: 'Transfert de propriété immédiat',
    icon: 'marketplace',
    legal: 'DOC · TVA sur marge applicable',
    ai: 'Prix marché IA: 68 500 MAD (±4%).',
  },
  {
    value: 'LOCATION_COURTE',
    label: 'Location Courte Durée',
    sub: '',
    icon: 'play',
    legal: '',
  },
];

interface WizardState {
  clientId: string | number | null;
  vehicleId: string | number | null;
  sourceReservationId: string | null;
  type: ContractType;
  durationMonths: number;
  durationExtraDays: number;
  monthlyRentMad: number;
  kmInclMonth: number;
  securityDepositMad: number;
  depositMethod: 'cash' | 'cheque' | 'bank_transfer' | 'card' | 'other' | '';
  depositChequeNumber: string;
  depositChequeBank: string;
  depositChequeDate: string;
  residualValuePct: number;
  notes: string;
  payments: PaymentEntry[];
  paymentTerms: string;
  expectedPaymentDay: number | '';
  startDate: string | null;
  endDate: string | null;
  secondDriverName: string;
  // Deuxième conducteur spécifique aux clients entreprise : la société ne
  // conduit pas, on capture la personne autorisée à conduire (nom + CIN +
  // permis). Pour une entreprise, le contrôle pièce d'identité / permis porte
  // sur ce conducteur, pas sur la société (qui n'a qu'un ICE).
  companySecondDriverName: string;
  companyDriverCin: string;
  companyDriverLicense: string;
  // Réf. dossier assistance (clients entreprise uniquement).
  assistanceRef: string;
  assignedAgent: string;
}

const INITIAL: WizardState = {
  clientId: null,
  vehicleId: null,
  sourceReservationId: null,
  type: 'LLD',
  durationMonths: 0,
  durationExtraDays: 0,
  monthlyRentMad: 0,
  kmInclMonth: 0,
  securityDepositMad: 0,
  depositMethod: '',
  depositChequeNumber: '',
  depositChequeBank: '',
  depositChequeDate: '',
  residualValuePct: 38,
  notes: '',
  payments: [{ id: String(Date.now()), method: 'virement', amount: '', reference: '', chequeNumber: '' }],
  paymentTerms: '',
  expectedPaymentDay: 5,
  // Date & heure de début = horodatage système au moment où l'agent ouvre
  // le wizard. Lecture seule : la génération part toujours de maintenant,
  // la Date de fin se dérive de la durée saisie.
  startDate: new Date().toISOString().slice(0, 16),
  endDate: null,
  secondDriverName: '',
  companySecondDriverName: '',
  companyDriverCin: '',
  companyDriverLicense: '',
  assistanceRef: '',
  assignedAgent: '',
};

function friendlyError(e: unknown, fallback: string): string {
  const raw = e instanceof Error ? e.message : String(e ?? '');
  if (raw.includes('No query results for model') || raw.includes('ModelNotFoundException')) {
    return 'Ressource introuvable sur le serveur. Veuillez réessayer.';
  }
  return raw || fallback;
}

/** Calculate the number of full months between two ISO date strings. */
function monthsBetween(start: string, end: string): number {
  return durationBetween(start, end).months;
}

/**
 * Full breakdown of a date range: how many completed months plus the
 * leftover days (0–30). "2 mois et 5 jours" is more accurate than the
 * blanket "2 mois" the old helper produced for anything under 90 days.
 */
interface WizardChequeScan {
  check_number?: string;
  bank?: string;
  check_date?: string;
  amount?: number;
  existing_payment?: { payment_number: string; amount?: number; payment_date?: string | null } | null;
}
/** Send a cheque image/PDF to the OCR endpoint and return extracted fields. */
async function scanCheque(file: File): Promise<WizardChequeScan> {
  const fd = new FormData();
  fd.append('file', file);
  const res = await apiClient<{ data?: WizardChequeScan }>('/v1/cheque-ocr', {
    method: 'POST',
    body: fd,
  });
  return res.data ?? {};
}

/** Ajoute `months` + `days` à une date ISO (`YYYY-MM-DD` ou
 *  `YYYY-MM-DDTHH:mm`) et retourne la nouvelle date au même format que
 *  l'entrée (avec heure si l'entrée en avait une). */
function addDurationIso(startIso: string, months: number, days: number): string {
  const hasTime = /T\d{2}:\d{2}/.test(startIso);
  const base = hasTime ? startIso.slice(0, 16) : `${startIso.slice(0, 10)}T00:00:00`;
  const d = new Date(base);
  if (isNaN(d.getTime())) return '';
  d.setMonth(d.getMonth() + (Number.isFinite(months) ? months : 0));
  d.setDate(d.getDate() + (Number.isFinite(days) ? days : 0));
  const yyyy = d.getFullYear();
  const mm = String(d.getMonth() + 1).padStart(2, '0');
  const dd = String(d.getDate()).padStart(2, '0');
  if (!hasTime) return `${yyyy}-${mm}-${dd}`;
  const hh = String(d.getHours()).padStart(2, '0');
  const mi = String(d.getMinutes()).padStart(2, '0');
  return `${yyyy}-${mm}-${dd}T${hh}:${mi}`;
}

function durationBetween(start: string, end: string): { months: number; days: number } {
  const s = new Date(start);
  const e = new Date(end);
  if (isNaN(s.getTime()) || isNaN(e.getTime()) || e < s) return { months: 0, days: 0 };
  let months = (e.getFullYear() - s.getFullYear()) * 12 + (e.getMonth() - s.getMonth());
  // Anchor the "months" count on the same day-of-month
  const anchor = new Date(s);
  anchor.setMonth(anchor.getMonth() + months);
  if (anchor > e) {
    months -= 1;
    anchor.setMonth(anchor.getMonth() - 1);
  }
  const days = Math.max(0, Math.round((e.getTime() - anchor.getTime()) / 86_400_000));
  return { months: Math.max(0, months), days };
}

export const ContractWizardPage: React.FC = () => {
  const navigate = useNavigate();
  const [searchParams] = useSearchParams();
  const { session } = useAuthSession();
  const [stepIdx, setStepIdx] = useState(0);
  // Highest step the wizard has ever reached — lets the user click back and
  // forward between already-visited steps from the stepper header without
  // having to hit "Suivant" repeatedly.
  const [maxStepIdx, setMaxStepIdx] = useState(0);
  const [state, setState] = useState<WizardState>(INITIAL);
  const [scanningPayment, setScanningPayment] = useState<string | null>(null);
  const [scanningFranchise, setScanningFranchise] = useState(false);
  const [franchiseScanError, setFranchiseScanError] = useState<string | null>(null);
  // Un chèque déjà encaissé ailleurs bloque l'enregistrement du contrat.
  const [chequeDuplicates, setChequeDuplicates] = useState<Record<string, string | null>>({});
  const hasUsedCheque = Object.values(chequeDuplicates).some(Boolean);
  const [scanError, setScanError] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);
  const [saveError, setSaveError] = useState<string | null>(null);
  const [draftBusy, setDraftBusy] = useState(false);
  const [draftInfo, setDraftInfo] = useState<string | null>(null);
  const [draftContractId, setDraftContractId] = useState<string | null>(null);
  const [autoSaveStatus, setAutoSaveStatus] = useState<'idle' | 'saving' | 'saved' | 'error'>('idle');
  const autoSaveRef = useRef(false);
  const [newClientDrawerOpen, setNewClientDrawerOpen] = useState(false);
  const [newClientError, setNewClientError] = useState<string | null>(null);
  const [prefillBanner, setPrefillBanner] = useState<string | null>(null);
  const [prefillLoading, setPrefillLoading] = useState(false);
  // Names carried straight from the reservation so the client/vehicle show
  // instantly, before the full lists finish loading.
  const [prefillClientName, setPrefillClientName] = useState<string | null>(null);
  const [prefillVehicleName, setPrefillVehicleName] = useState<string | null>(null);
  const prefillDoneRef = useRef(false);
  const step = STEPS[stepIdx];

  // Pre-fill wizard from a reservation when ?from_reservation=UUID is present
  useEffect(() => {
    const reservationId = searchParams.get('from_reservation');
    if (!reservationId || prefillDoneRef.current) return;
    prefillDoneRef.current = true;
    setPrefillLoading(true);
    (async () => {
      try {
        const res = await apiClient<{ data: { reservation: any } }>(`/v1/reservations/${reservationId}`);
        const r = res.data?.reservation ?? res.data ?? res;
        // The reservation detail carries the resolved names — show them right away.
        setPrefillClientName((res.data as any)?.customer_name ?? null);
        setPrefillVehicleName((res.data as any)?.vehicle_name ?? null);
        const startDate: string | null = r.desired_start_at
          ? String(r.desired_start_at).slice(0, 10)
          : null;
        const endDate: string | null = r.desired_end_at
          ? String(r.desired_end_at).slice(0, 10)
          : null;
        const dur = startDate && endDate ? durationBetween(startDate, endDate) : { months: 0, days: 0 };
        const durationMonths = dur.months;
        const durationExtraDays = dur.days;
        // Normalise payment method to wizard options
        const methodMap: Record<string, string> = {
          virement: 'virement',
          bank_transfer: 'virement',
          cheque: 'cheque',
          chèque: 'cheque',
          espece: 'espece',
          cash: 'espece',
          carte: 'carte',
          card: 'carte',
        };
        const rawMethod = String(r.payment_method ?? '').toLowerCase();
        const paymentMethod = methodMap[rawMethod] ?? 'virement';

        // Map reservation_type to contract type
        const typeMap: Record<string, ContractType> = {
          SHORT_RENTAL: 'LOCATION_COURTE',
          short_rental: 'LOCATION_COURTE',
          LONG_RENTAL:  'LLD',
          long_rental:  'LLD',
          LLD:          'LLD',
          LOA:          'LOA',
          CREDIT_AUTO:  'CREDIT_AUTO',
          VENTE_VO:     'VENTE_VO',
        };
        const contractType: ContractType = typeMap[r.reservation_type ?? ''] ?? 'LOCATION_COURTE';

        setState((prev) => ({
          ...prev,
          clientId: r.customer_id ?? null,
          vehicleId: r.vehicle_id ?? null,
          sourceReservationId: reservationId,
          type: contractType,
          startDate,
          endDate,
          durationMonths,
          durationExtraDays,
          // Tarif rule: a reservation's estimated_price only flows into the
          // contract when the reservation itself came from the public landing
          // page (Demandes du site, source=website_lead). Any other origin
          // forces the agent to type the price here.
          monthlyRentMad: (r.source === 'website_lead' && r.estimated_price)
            ? Math.round(Number(r.estimated_price) / Math.max(1, durationMonths))
            : prev.monthlyRentMad,
          securityDepositMad: r.deposit_amount ? Number(r.deposit_amount) : prev.securityDepositMad,
          payments: [{ id: String(Date.now()), method: paymentMethod, amount: '', reference: '', chequeNumber: '' }],
        }));

        // Record the reservation number for the banner
        const rsvNumber: string = r.reservation_number ?? `RSV-${String(reservationId).slice(0, 8).toUpperCase()}`;
        setPrefillBanner(rsvNumber);

        // Démarrage sur Annexes (étape 0) quand on génère un contrat depuis
        // une réservation — l'agent charge d'abord les pièces du dossier
        // (CIN, permis, chèque, photos véhicule) puis bascule sur Détails
        // contrat puis Validation. Avant, on sautait directement à
        // Validation, ce qui court-circuitait l'étape documents.
        setStepIdx(0);
      } catch (e) {
        // Non-blocking: just log, don't block the wizard
        console.warn('[ContractWizard] Pre-fill from reservation failed:', e);
      } finally {
        setPrefillLoading(false);
      }
    })();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Auto-save draft when the user reaches Step 6 (review), once per wizard session
  useEffect(() => {
    if (stepIdx !== 5) return;
    if (autoSaveRef.current) return; // already triggered
    if (!state.clientId || !state.vehicleId) return; // not enough data yet
    autoSaveRef.current = true;
    setAutoSaveStatus('saving');
    (async () => {
      try {
        if (!draftContractId) {
          const created = await contractsApi.create(buildCreatePayload('draft'));
          setDraftContractId(String(created.id));
        }
        setAutoSaveStatus('saved');
        // Reset after 4 s so the indicator fades away naturally
        setTimeout(() => setAutoSaveStatus('idle'), 4000);
      } catch {
        setAutoSaveStatus('error');
        autoSaveRef.current = false; // allow retry on re-entry
      }
    })();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [stepIdx]);

  const qc = useQueryClient();
  const branchesQ = useQuery({ queryKey: ['admin', 'branches'], queryFn: () => listBranches() });
  const usersQ = useQuery({
    queryKey: ['admin', 'users', 'agents'],
    queryFn: () => listUsers({ per_page: 200 }),
    enabled: !!getApiBase(),
  });

  // Agent assigné = toujours l'utilisateur de la session, non modifiable.
  // Un contrat est généré par l'agent qui le signe — pas d'intérêt à laisser
  // le champ sélectionnable. On réécrit le label (nom + prénom, puis email
  // en secours) à chaque changement du user de session OU dès que la liste
  // des users est disponible, pour que le label matche une option du <select>
  // et évite le fallback « — Non assigné — ».
  useEffect(() => {
    const sessionUser = (session as any)?.user as
      | { id?: string | number; name?: string; first_name?: string; last_name?: string; email?: string }
      | undefined;
    if (!sessionUser?.id) return;
    const list = (usersQ.data?.data ?? []) as Array<{
      id: string | number;
      name?: string;
      first_name?: string;
      last_name?: string;
      email?: string;
    }>;
    const match = list.find((u) => String(u.id) === String(sessionUser.id));
    const u = match ?? sessionUser;
    const label = (u.name?.trim()
      || `${u.first_name ?? ''} ${u.last_name ?? ''}`.trim()
      || u.email
      || '')
      .trim();
    if (label && state.assignedAgent !== label) {
      patch('assignedAgent', label);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [usersQ.data, (session as any)?.user?.id]);

  const createCustomerMut = useMutation({
    mutationFn: async (vars: { payload: CustomerCreatePayload; scans: ScannedDocument[] }) => {
      const res = await createCustomer(vars.payload);
      for (const scan of vars.scans) {
        try {
          await documentReaderApi.link(scan.documentId, 'customer', String(res.data.id));
        } catch {
          /* don't block on attachment failures */
        }
      }
      return res;
    },
    onSuccess: async (res) => {
      setNewClientError(null);
      setNewClientDrawerOpen(false);
      await qc.invalidateQueries({ queryKey: queryKeys.customers.all });
      patch('clientId', String(res.data.id));
    },
    onError: (e) => setNewClientError(e instanceof ApiError ? e.message : 'Erreur de création du client'),
  });

  // Valeurs par défaut de Paramètres : km inclus, franchise, TVA.
  const settingsQ = useQuery({
    queryKey: ['company-settings'],
    queryFn: async () => (await companySettingsApi.get()).data,
    staleTime: 5 * 60 * 1000,
  });

  const clients = useQuery({
    // Own key: the reservations and payments pages cache the raw API rows
    // under queryKeys.customers.all, and reading c.name off those left every
    // option as a bare "(Particulier)" until a refresh reordered the fetches.
    queryKey: [...queryKeys.customers.all, 'wizard'],
    queryFn: async (): Promise<CustomerDto[]> => {
      if (!getApiBase()) {
        throw new Error('Backend API is required for contract wizard clients.');
      }
      const res = await apiClient<{ data: any[] }>('/v1/customers?per_page=200');
      // Un client en liste noire ne peut pas signer de nouveau contrat :
      // on l'exclut du choix.
      return res.data.filter((c) => !c.is_blacklisted).map((c): CustomerDto => ({
        id: c.id,
        kind: c.customer_type === 'ENTREPRISE' ? 'ENTREPRISE' : 'PARTICULIER',
        // display_name comes back empty on records whose profile carries the
        // name, so fall back through the profiles before showing a code.
        name: c.display_name?.trim()
          || [c.individual_profile?.first_name, c.individual_profile?.last_name].filter(Boolean).join(' ').trim()
          || c.company_profile?.trade_name
          || c.company_profile?.legal_name
          || c.customer_code
          || c.id,
        email: c.individual_profile?.email ?? '',
        phone: c.individual_profile?.phone ?? '',
        complianceStatus:
          c.is_blacklisted ? 'BLACKLISTED'
          : c.kyc_status === 'approved' ? 'VERIFIED'
          : c.kyc_status === 'rejected' ? 'REJECTED'
          : c.kyc_status === 'under_review' ? 'UNDER_REVIEW'
          : 'INCOMPLETE',
        createdAt: c.created_at ?? '',
        idNumber: c.individual_profile?.national_id_number ?? c.company_profile?.ice,
        passportNumber: c.individual_profile?.passport_number,
        ice: c.company_profile?.ice,
        licenseNumber: c.individual_profile?.driving_license_number,
        licenseExpiry: c.individual_profile?.driving_license_expiry,
      }));
    },
  });

  const vehicles = useQuery({
    // Own key, like the clients query above: the fleet key holds a different
    // shape on the reservations and GPS pages.
    queryKey: [...queryKeys.fleet.all, 'wizard'],
    queryFn: async (): Promise<WizardVehicle[]> => {
      if (!getApiBase()) {
        throw new Error('Backend API is required for contract wizard vehicles.');
      }
      const res = await apiClient<{ data: any[] }>('/v1/vehicles?per_page=200');
      return res.data.map((v): WizardVehicle => ({
        id: v.id,
        registration: v.registration_number ?? v.registration ?? '',
        brand: v.brand ?? v.brand_name ?? '',
        model: v.model ?? v.model_name ?? '',
        year: v.year_of_manufacture ?? v.year ?? 0,
        status: v.status ?? 'AVAILABLE',
        fuel: v.fuel_type ?? v.fuel,
        mileageKm: v.mileage_current ?? v.mileage_km,
        currentValueMad: v.book_value ?? v.current_value_mad,
        // Tarif no longer rides on the vehicle: a daily rate is only
        // meaningful when it comes from a landing-page reservation (where
        // the public form captured a price) or when the agent types it on
        // the contract. Vehicles in the fleet carry no price.
        pricePerDay: undefined,
        insuranceExpiry: v.insurance_expiry,
        techControlExpiry: v.tech_control_expiry,
        vignetteExpiry: v.vignette_expiry,
        // L'API renvoie ownershipStatus ; lire ownership_status donnait
        // toujours undefined, donc aucun véhicule n'était marqué SL.
        ownershipStatus: v.ownershipStatus ?? v.ownership_status,
        insuranceDeductible: v.insuranceDeductible ?? v.insurance_deductible ?? undefined,
        brandId: v.brand_id ?? null,
        modelId: v.model_id ?? null,
        // The list endpoint resolves live usage: a vehicle can sit at status
        // AVAILABLE in the fleet table while a reservation or contract holds it.
        hasActiveReservation: !!v.hasActiveReservation,
        hasActiveContract: !!v.hasActiveContract,
      }));
    },
  });

  // Règles de Franchise d'assurance par marque / modèle (Paramètres).
  const franchiseRulesQ = useQuery({
    queryKey: ['franchise-rules'],
    queryFn: () => listFranchiseRules().then((r) => r.data),
    enabled: !!getApiBase(),
  });

  // Pré-remplit une seule fois, et seulement si l'utilisateur n'a rien saisi.
  const defaultsApplied = useRef(false);
  useEffect(() => {
    const s = settingsQ.data;
    if (!s || defaultsApplied.current) return;
    defaultsApplied.current = true;
    setState((prev) => ({
      ...prev,
      kmInclMonth: prev.kmInclMonth || Number(s.contracts?.default_km_per_month ?? 0),
      securityDepositMad: prev.securityDepositMad || Number(s.contracts?.default_deposit_mad ?? 0),
    }));
  }, [settingsQ.data]);

  // La franchise du véhicule choisi prime sur la valeur par défaut de la
  // société : un 4x4 et une citadine n'ont pas la même franchise. Priorité :
  // franchise propre du véhicule → règle modèle → règle marque (Paramètres).
  const vehicleFranchiseFor = useRef<string | null>(null);
  useEffect(() => {
    const id = state.vehicleId ? String(state.vehicleId) : null;
    if (!id || vehicleFranchiseFor.current === id) return;
    const picked = (vehicles.data ?? []).find((v) => String(v.id) === id);
    if (!picked) return;
    // On attend que les règles soient chargées pour résoudre correctement.
    if (franchiseRulesQ.isLoading) return;
    vehicleFranchiseFor.current = id;
    const own = Number(picked.insuranceDeductible ?? 0);
    const byRule = resolveFranchise(franchiseRulesQ.data ?? [], picked.brandId, picked.modelId);
    const franchise = own > 0 ? own : byRule ?? 0;
    if (franchise > 0) {
      setState((prev) => ({ ...prev, securityDepositMad: franchise }));
    }
  }, [state.vehicleId, vehicles.data, franchiseRulesQ.data, franchiseRulesQ.isLoading]);

  const customerDocs = useQuery({
    queryKey: ['customer-docs', state.clientId],
    queryFn: () => documentCenterApi.byEntity('customer', state.clientId!),
    enabled: !!state.clientId,
  });

  const allClientDocs: DocumentCenterItem[] = [
    ...(customerDocs.data?.data?.attachments ?? []),
    ...(customerDocs.data?.data?.generated ?? []),
  ];
  const cinDoc = allClientDocs.find((d) =>
    ['cin', 'national_id', 'identit', 'cni'].some((k) => d.category?.toLowerCase().includes(k) || d.title?.toLowerCase().includes(k))
  );
  const passportDoc = allClientDocs.find((d) =>
    ['passport', 'passeport'].some((k) => d.category?.toLowerCase().includes(k) || d.title?.toLowerCase().includes(k))
  );
  const permisDoc = allClientDocs.find((d) =>
    ['permis', 'driving', 'license', 'licence'].some((k) => d.category?.toLowerCase().includes(k) || d.title?.toLowerCase().includes(k))
  );

  const selectedClient = clients.data?.find((c) => String(c.id) === String(state.clientId));

  // Un contrat ne peut pas être généré sans une pièce d'identité (CIN ou
  // passeport) ET un permis — soit comme numéros saisis sur l'étape 1, soit
  // comme documents attachés dans le centre des documents. Tant que les deux
  // manquent, on bloque « Suivant » et le bouton final de création.
  //
  // Entreprise : la société n'a pas de CIN / permis — ces pièces sont celles
  // du conducteur autorisé saisi plus bas. On contrôle donc ce conducteur.
  const isCompanyClient = selectedClient?.kind === 'ENTREPRISE';
  const hasIdentityForContract = isCompanyClient
    ? Boolean(state.companyDriverCin.trim()) || Boolean(cinDoc) || Boolean(passportDoc)
    : Boolean((selectedClient?.idNumber ?? '').trim()) ||
      Boolean((selectedClient?.passportNumber ?? '').trim()) ||
      Boolean(cinDoc) ||
      Boolean(passportDoc);
  const hasLicenseForContract = isCompanyClient
    ? Boolean(state.companyDriverLicense.trim()) || Boolean(permisDoc)
    : Boolean((selectedClient?.licenseNumber ?? '').trim()) || Boolean(permisDoc);
  const identityComplete = hasIdentityForContract && hasLicenseForContract;
  const selectedVehicle = vehicles.data?.find((v) => String(v.id) === String(state.vehicleId));
  // Filter the contract-type catalog by the admin's whitelist stored in
  // settings.contracts.enabled_contract_types (CSV). Fallback is LLD + LCD
  // only — business default per the admin-controllable types section.
  const enabledContractTypes = useMemo(() => {
    const raw = settingsQ.data?.contracts?.enabled_contract_types ?? '';
    const parts = String(raw).split(',').map((s) => s.trim()).filter(Boolean);
    return new Set(parts.length ? parts : ['LLD', 'LOCATION_COURTE']);
  }, [settingsQ.data]);
  const visibleContractTypes = useMemo(
    () => CONTRACT_TYPES.filter((t) => enabledContractTypes.has(t.value)),
    [enabledContractTypes],
  );
  const selectedType = CONTRACT_TYPES.find((t) => t.value === state.type);

  // Un contrat LCD facture au jour — le champ "Loyer" représente alors un
  // tarif / jour et le total est rent × jours. En LLD/LOA/… c'est une
  // mensualité, et le total devient rent × mois. On s'aligne désormais sur
  // le TYPE de contrat (plus déterministe que la durée saisie), avec un
  // ancien fallback "mois=0 & jours>0" pour les brouillons existants.
  const isDailyRent = state.type === 'LOCATION_COURTE'
    || (state.durationMonths === 0 && state.durationExtraDays > 0);
  const totalAmount = Math.round(
    isDailyRent
      ? state.monthlyRentMad * (state.durationMonths * 30 + state.durationExtraDays)
      : state.monthlyRentMad * (state.durationMonths + state.durationExtraDays / 30),
  );

  const canNext = useMemo(() => {
    if (step.key === 'setup') {
      // Un seul écran : on cumule les critères des anciens pas Client,
      // Véhicule, Type et Conditions — tout ou rien avant Annexes.
      return (
        !!state.clientId &&
        identityComplete &&
        !!state.vehicleId &&
        !!state.type &&
        state.kmInclMonth > 0 &&
        !!state.startDate &&
        !!state.endDate &&
        state.monthlyRentMad > 0 &&
        state.securityDepositMad > 0
      );
    }
    return true;
  }, [step, state, identityComplete]);

  function patch<K extends keyof WizardState>(k: K, v: WizardState[K]): void {
    setState((s) => ({ ...s, [k]: v }));
  }

  function addPayment(): void {
    setState((s) => ({
      ...s,
      payments: [...s.payments, { id: String(Date.now()), method: 'virement', amount: '', reference: '', chequeNumber: '' }],
    }));
  }

  function removePayment(id: string): void {
    setState((s) => ({ ...s, payments: s.payments.filter((p) => p.id !== id) }));
  }

  function updatePayment(id: string, key: keyof Omit<PaymentEntry, 'id'>, value: string | number | ''): void {
    setState((s) => ({ ...s, payments: s.payments.map((p) => p.id === id ? { ...p, [key]: value } : p) }));
  }

  async function handleChequeScan(paymentId: string, file: File): Promise<void> {
    setScanningPayment(paymentId);
    setScanError((e) => { const { [paymentId]: _, ...rest } = e; return rest; });
    try {
      const data = await scanCheque(file);
      // Refuse the prefill and warn the user when this cheque already backs
      // a live payment.
      if (data.existing_payment) {
        setScanError((prev) => ({
          ...prev,
          [paymentId]: `Ce chèque a déjà été utilisé pour le paiement ${data.existing_payment!.payment_number}. Un même chèque ne peut pas être payé deux fois.`,
        }));
        return;
      }
      setState((s) => ({
        ...s,
        payments: s.payments.map((p) => p.id === paymentId ? {
          ...p,
          chequeNumber: data.check_number ?? p.chequeNumber,
          chequeBank:   data.bank ?? p.chequeBank,
          chequeDate:   data.check_date ?? p.chequeDate,
          amount:       data.amount != null ? Number(data.amount) : p.amount,
        } : p),
      }));
    } catch (e) {
      setScanError((prev) => ({ ...prev, [paymentId]: e instanceof Error ? e.message : 'Erreur OCR' }));
    } finally {
      setScanningPayment(null);
    }
  }

  async function handleFranchiseChequeScan(file: File): Promise<void> {
    setScanningFranchise(true);
    setFranchiseScanError(null);
    try {
      const data = await scanCheque(file);
      if (data.existing_payment) {
        setFranchiseScanError(
          `Ce chèque a déjà été utilisé pour le paiement ${data.existing_payment.payment_number}. Un même chèque ne peut pas être payé deux fois.`,
        );
        return;
      }
      setState((s) => ({
        ...s,
        depositChequeNumber: data.check_number ?? s.depositChequeNumber,
        depositChequeBank:   data.bank ?? s.depositChequeBank,
        depositChequeDate:   data.check_date ?? s.depositChequeDate,
        securityDepositMad:  data.amount != null ? Number(data.amount) : s.securityDepositMad,
      }));
    } catch (e) {
      setFranchiseScanError(e instanceof Error ? e.message : 'Erreur OCR');
    } finally {
      setScanningFranchise(false);
    }
  }

  function buildCreatePayload(status?: 'draft' | 'pending_approval') {
    const primary = state.payments[0];
    return {
      type: state.type,
      clientId: state.clientId ?? '',
      vehicleId: state.vehicleId ?? undefined,
      reservationId: state.sourceReservationId ?? undefined,
      amountMad: totalAmount,
      startDate: state.startDate ?? new Date().toISOString().slice(0, 10),
      endDate: state.endDate ?? undefined,
      durationMonths: state.durationMonths,
      monthlyPayment: state.monthlyRentMad,
      allowedKm: state.kmInclMonth * state.durationMonths,
      depositAmount: state.securityDepositMad,
      depositMethod: state.depositMethod || undefined,
      depositCheckNumber: state.depositMethod === 'cheque' ? state.depositChequeNumber || undefined : undefined,
      depositCheckBank: state.depositMethod === 'cheque' ? state.depositChequeBank || undefined : undefined,
      depositCheckDate: state.depositMethod === 'cheque' ? state.depositChequeDate || undefined : undefined,
      notes: state.notes,
      // Réf. dossier assistance — persistée (entreprise). Vide = non envoyée.
      assistanceRef: state.assistanceRef || undefined,
      paymentMethod: primary?.method ?? 'virement',
      paymentTerms: state.paymentTerms || undefined,
      bankReference: state.payments.map((p) => p.reference || p.chequeBank).filter(Boolean).join(', ') || undefined,
      chequeNumber: state.payments.map((p) => p.chequeNumber).filter(Boolean).join(', ') || undefined,
      chequeBank: state.payments.map((p) => p.chequeBank).filter(Boolean).join(', ') || undefined,
      chequeDate: state.payments.map((p) => p.chequeDate).filter(Boolean).join(', ') || undefined,
      expectedPaymentDay: state.expectedPaymentDay === '' ? undefined : Number(state.expectedPaymentDay),
      status,
    } as any;
  }

  async function ensureDraftContract(): Promise<string> {
    if (!state.clientId) {
      throw new Error('Sélectionnez un client avant de sauvegarder le brouillon.');
    }
    if (!state.vehicleId) {
      throw new Error('Sélectionnez un véhicule avant de sauvegarder le brouillon.');
    }
    if (draftContractId) {
      // Push the latest state onto the existing draft before returning. The
      // auto-save at step-6 entry captured whatever was in state back then —
      // without this update, any later edit to Loyer / Franchise / dates /
      // payments would NOT reach the DB and the activated contract would
      // keep the stale (often 0) numbers. See the 'Montant total 0 MAD' /
      // 'Aucun paiement' bug.
      try {
        await contractsApi.update(draftContractId, buildCreatePayload('draft'));
      } catch (e) {
        console.warn('[ContractWizard] draft refresh failed:', e);
      }
      return draftContractId;
    }
    const created = await contractsApi.create(buildCreatePayload('draft'));
    setDraftContractId(String(created.id));
    return String(created.id);
  }

  async function handleSaveDraft(): Promise<void> {
    setDraftBusy(true);
    setSaveError(null);
    setDraftInfo(null);
    try {
      const id = await ensureDraftContract();
      setDraftInfo(`Brouillon sauvegardé (${id.slice(0, 8)}…).`);
    } catch (e) {
      setSaveError(friendlyError(e, 'Erreur de sauvegarde du brouillon'));
    } finally {
      setDraftBusy(false);
    }
  }

  async function handleDraftPdf(): Promise<void> {
    setDraftBusy(true);
    setSaveError(null);
    setDraftInfo(null);
    try {
      const id = await ensureDraftContract();
      const res = await documentsApi.generateContractPdf(id);
      await documentsApi.downloadWithAuth(res.data.id, `contrat-brouillon-${id.slice(0, 8)}.pdf`);
      setDraftInfo('Brouillon PDF généré.');
    } catch (e) {
      setSaveError(friendlyError(e, 'Erreur de génération PDF'));
    } finally {
      setDraftBusy(false);
    }
  }

  async function submit(): Promise<void> {
    // Garde-fou : la génération n'est pas possible tant qu'il manque une
    // pièce d'identité ou le permis. L'étape 1 affiche déjà le détail de
    // ce qui manque.
    if (!identityComplete) {
      setSaveError(
        !hasIdentityForContract && !hasLicenseForContract
          ? 'CIN/Passeport et permis du client manquants — complétez l\'étape 1 avant de générer le contrat.'
          : !hasIdentityForContract
            ? 'CIN ou passeport du client manquant — complétez l\'étape 1 avant de générer le contrat.'
            : 'Permis du client manquant — complétez l\'étape 1 avant de générer le contrat.',
      );
      setStepIdx(0);
      return;
    }
    setSaving(true);
    setSaveError(null);
    let createdId: string | null = null;
    try {
      // Reuse the draft created by the step-6 auto-save (or "Sauver brouillon")
      // when it exists — otherwise the "Sauvegarder & télécharger PDF" click
      // would insert a duplicate contract row alongside the draft.
      const contractId = await ensureDraftContract();
      createdId = contractId;

      // CRITICAL FLOW ORDER (don't swap these — this is why the status was
      // staying Brouillon and no payments landed on earlier builds):
      //   1. Save the draft to disk ✓ (ensureDraftContract above).
      //   2. Record every payment NOW, against the draft. The backend
      //      auto-promotes draft → approved as soon as the first Payment
      //      with contract_id lands (PaymentController@maybePromoteContract).
      //      This path works even when activate() would refuse the contract
      //      (overlap, missing settings, race on vehicle status, ...), so
      //      agents stop seeing the 'Brouillon' + 'Aucun paiement' pair.
      //   3. THEN try activate() as a best-effort cleanup. If it refuses,
      //      the contract is already Approuvé with real payments, which is
      //      the state the agent actually wants.
      //
      // Record the actual payments collected on step 5 (and the deposit
      // from step 4) as Payment rows so they show up on the Paiements page
      // and feed the balance. Prior to this, the wizard was only writing
      // the method/cheque fields as free-text onto the contract row, which
      // meant no Payment entity was created and the money was invisible
      // outside the contract detail. Each entry becomes one Payment; the
      // franchise is tagged payment_type=caution so it isn't counted as
      // rent.
      const todayIso = new Date().toISOString().slice(0, 10);
      const uiToApiMethod = (m: string): PaymentMethod => {
        switch (m) {
          case 'cheque':
          case 'check':
            return 'check';
          case 'virement':
          case 'bank_transfer':
            return 'bank_transfer';
          case 'carte':
          case 'card':
            return 'card';
          case 'especes':
          case 'cash':
            return 'cash';
          case 'compensation':
            return 'compensation';
          case 'wallet':
            return 'wallet';
          default:
            return 'bank_transfer';
        }
      };

      // Carry the reservation link too so the payments show up both on the
      // contract detail (filtered by contract_id) and on the reservation
      // detail (filtered by reservation_id). sourceReservationId is set
      // when the wizard was opened from a reservation.
      const linkedReservationId = state.sourceReservationId ?? undefined;
      const paymentErrors: string[] = [];

      // The amount input on step 5 is labelled "optionnel" so agents
      // sometimes leave it blank, assuming the wizard will pick up the
      // Loyer / Mensualité automatically. Honour that: when there is a
      // single payment entry with no amount, default it to the monthly
      // rent so the first encaissement always lands. Explicit zeros still
      // skip (an agent can mark a payment-mode row with no money).
      const defaultRentAmount = state.monthlyRentMad > 0 ? state.monthlyRentMad : 0;
      const nonEmptyPayments = state.payments.filter(p => p.amount !== '' || p.method);
      for (const [idx, p] of nonEmptyPayments.entries()) {
        const raw = Number(p.amount);
        const amount = Number.isFinite(raw) && raw > 0
          ? raw
          : (idx === 0 ? defaultRentAmount : 0);
        if (!(amount > 0) || !state.clientId) continue;
        const payload: PaymentCreatePayload = {
          customer_id: String(state.clientId),
          contract_id: String(contractId),
          reservation_id: linkedReservationId,
          payment_method: uiToApiMethod(p.method),
          // Rent payment — matches the backend's French enum, which rejects
          // the English 'deposit' / 'rent' labels. See PaymentController@store.
          payment_type: 'paiement_location',
          amount,
          payment_date: todayIso,
          external_reference: p.reference || undefined,
          check_number: p.chequeNumber || undefined,
          check_bank: p.chequeBank || undefined,
          check_date: p.chequeDate || undefined,
          notes: 'Encaissement initial — signature contrat.',
        };
        try {
          await createPayment(payload);
        } catch (payErr) {
          const msg = payErr instanceof Error ? payErr.message : 'erreur inconnue';
          paymentErrors.push(msg);
          console.warn('[ContractWizard] payment create failed:', payErr);
        }
      }

      // Franchise d'assurance / caution — the deposit is a Payment too, with
      // payment_type='caution' (NOT 'deposit' — that one is rejected by the
      // backend enum). Shows under the Caution column on Paiements views.
      if (state.securityDepositMad > 0 && state.depositMethod && state.clientId) {
        try {
          await createPayment({
            customer_id: String(state.clientId),
            contract_id: String(contractId),
            reservation_id: linkedReservationId,
            payment_method: uiToApiMethod(state.depositMethod),
            payment_type: 'caution',
            amount: state.securityDepositMad,
            payment_date: todayIso,
            check_number: state.depositMethod === 'cheque' ? state.depositChequeNumber || undefined : undefined,
            check_bank: state.depositMethod === 'cheque' ? state.depositChequeBank || undefined : undefined,
            check_date: state.depositMethod === 'cheque' ? state.depositChequeDate || undefined : undefined,
            notes: "Franchise d'assurance — signature contrat.",
          });
        } catch (depErr) {
          const msg = depErr instanceof Error ? depErr.message : 'erreur inconnue';
          paymentErrors.push(`Franchise : ${msg}`);
          console.warn('[ContractWizard] deposit payment failed:', depErr);
        }
      }

      if (paymentErrors.length > 0) {
        // The contract has already been auto-promoted to Approuvé for every
        // payment that DID land (see maybePromoteContract). Surface the
        // specific error(s) so the agent can retry the failures from the
        // Paiements page.
        setSaveError(
          `Contrat enregistré, mais ${paymentErrors.length} encaissement(s) n'ont pas pu être créés : `
            + paymentErrors.join(' · ')
            + '. Vous pouvez les ressaisir depuis la page Paiements.',
        );
      }

      // Step 3 of the critical flow: now that payments have auto-promoted
      // the contract to Approuvé, try to flip it to Active. This is pure
      // best-effort — if the backend rejects (overlap, missing settings,
      // vehicle status race…) the contract still lands as Approuvé with
      // the real payments attached, which is the agent's end goal.
      try {
        await contractsApi.activate(contractId);
      } catch (activationError) {
        console.warn('[ContractWizard] activate() rejected — contract stays Approuvé:', activationError);
        // Don't block or override saveError; the status is already good.
      }

      // Generate payment schedule
      try {
        await contractsApi.generateSchedule(contractId, {
          start_date: state.startDate ?? new Date().toISOString().slice(0, 10),
          months: state.durationMonths,
          monthly_amount: state.monthlyRentMad,
          tax_rate: Number(settingsQ.data?.invoicing?.default_tva_pct ?? 20) / 100,
        });
      } catch {
        // Non-blocking — schedule can be generated later
      }

      // Generate and download PDF. The generated row carries entity_type=
      // Contract so it surfaces automatically under 'Documents du contrat'
      // on both the Contract detail page and the Contrat tab of the
      // reservation. If generation / download fails we flag it to the
      // agent and STAY on the wizard so the error banner is actually
      // visible — navigating away first used to mask every failure.
      // Paramètres → Contrats → `auto_generate_pdf` : si l'admin coupe la
      // génération automatique, on skippe l'appel PDF (l'agent gardera la
      // main depuis la fiche du contrat, section Documents).
      const autoGeneratePdf = settingsQ.data?.contracts?.auto_generate_pdf !== false;
      let pdfError: string | null = null;
      let pdfOk = false;
      if (autoGeneratePdf) {
        try {
          const generatedDoc = await documentsApi.generateContractPdf(contractId);
          await documentsApi.downloadWithAuth(generatedDoc.data.id, `contrat-${contractId.slice(0, 8)}.pdf`);
          pdfOk = true;
        } catch (pdfErr) {
          console.warn('[ContractWizard] PDF generation / download error:', pdfErr);
          pdfError = pdfErr instanceof Error ? pdfErr.message : 'Erreur inconnue';
        }
      }
      if (pdfError) {
        setSaveError(
          `Contrat enregistré, mais le PDF n'a pas pu être téléchargé : ${pdfError}. `
            + "Vous pouvez le régénérer depuis la fiche du contrat (section 'Documents du contrat').",
        );
        // Still land the agent on the contract so they can retry from there.
        window.setTimeout(() => navigate(`/contracts/${createdId}`), 1500);
      } else if (pdfOk) {
        // Give the browser a moment to actually commit the download before
        // we leave the current document — some browsers abort an in-flight
        // blob download when the referencing page unloads too quickly.
        window.setTimeout(() => navigate(`/contracts/${createdId}`), 400);
      } else {
        if (!autoGeneratePdf) {
          setSaveError(null);
        }
        navigate(`/contracts/${createdId}`);
      }
    } catch (e) {
      const raw = e instanceof Error ? e.message : '';
      if (raw.includes('No query results for model') || raw.includes('ModelNotFoundException')) {
        setSaveError('Le contrat a été créé mais une ressource associée est introuvable sur le serveur. Vérifiez la fiche contrat.');
      } else {
        setSaveError(raw || 'Erreur inconnue lors de la création du contrat.');
      }
    } finally {
      setSaving(false);
    }
  }

  return (
    <div className="space-y-6">
      {/* Pre-fill loading indicator */}
      {prefillLoading && (
        <div className="flex items-center gap-2 rounded-xl border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-700 dark:border-blue-900 dark:bg-blue-950/40 dark:text-blue-300">
          <svg className="h-4 w-4 animate-spin shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5">
            <path strokeLinecap="round" d="M12 2v4M12 18v4M4.93 4.93l2.83 2.83M16.24 16.24l2.83 2.83M2 12h4M18 12h4M4.93 19.07l2.83-2.83M16.24 7.76l2.83-2.83" />
          </svg>
          Chargement des informations de la réservation…
        </div>
      )}

      {/* Pre-fill success banner */}
      {prefillBanner && !prefillLoading && (
        <div className="flex items-center justify-between rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 dark:border-emerald-900 dark:bg-emerald-950/40">
          <div className="flex items-center gap-2 text-sm font-semibold text-emerald-800 dark:text-emerald-300">
            <svg className="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5">
              <path strokeLinecap="round" strokeLinejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
            </svg>
            Pré-rempli depuis la réservation <span className="font-mono">{prefillBanner}</span> — vérifiez les informations et complétez le contrat.
          </div>
          <button
            type="button"
            className="ml-4 shrink-0 text-emerald-600 hover:text-emerald-800 dark:text-emerald-400"
            onClick={() => setPrefillBanner(null)}
            aria-label="Fermer"
          >
            <svg className="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5">
              <path strokeLinecap="round" strokeLinejoin="round" d="M6 18L18 6M6 6l12 12" />
            </svg>
          </button>
        </div>
      )}

      {/* Header */}
      <header className="flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
        <div>
          <div className="df-crumb">
            <Link to="/contracts" className="text-[color:var(--df-text-muted)] hover:text-[color:var(--df-text)]">Contrats</Link>
            <span className="df-crumb__sep"><Icon name="chevron-right" size={12} /></span>
            <span className="df-crumb__current">Nouveau</span>
          </div>
          <h1 className="mt-1 text-3xl font-black tracking-tight">Nouveau contrat</h1>
        </div>
        <div className="flex items-center gap-2">
          {/* Auto-save indicator — visible on step 6 */}
          {autoSaveStatus === 'saving' && (
            <span className="flex items-center gap-1.5 text-xs text-slate-400 animate-pulse">
              <svg className="h-3.5 w-3.5 animate-spin" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5">
                <path strokeLinecap="round" d="M12 2v4M12 18v4M4.93 4.93l2.83 2.83M16.24 16.24l2.83 2.83M2 12h4M18 12h4M4.93 19.07l2.83-2.83M16.24 7.76l2.83-2.83" />
              </svg>
              Sauvegarde…
            </span>
          )}
          {autoSaveStatus === 'saved' && (
            <span className="flex items-center gap-1.5 text-xs text-emerald-600">
              <svg className="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5">
                <path strokeLinecap="round" strokeLinejoin="round" d="M5 13l4 4L19 7" />
              </svg>
              Brouillon sauvegardé
            </span>
          )}
          {autoSaveStatus === 'error' && (
            <span className="flex items-center gap-1.5 text-xs text-red-500">
              <svg className="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5">
                <circle cx="12" cy="12" r="10" /><path strokeLinecap="round" d="M12 8v4m0 4h.01" />
              </svg>
              Échec sauvegarde
            </span>
          )}
          <button className="df-btn df-btn--ghost df-btn--sm" disabled={draftBusy} onClick={() => void handleDraftPdf()}>
            <Icon name="download" size={14} /> {draftBusy ? 'Traitement…' : 'Brouillon PDF'}
          </button>
          <Link to="/contracts" className="df-btn df-btn--subtle df-btn--sm"><Icon name="close" size={14} /> Abandonner</Link>
        </div>
      </header>

      {/* Stepper */}
      <div className="df-card p-5">
        <div className="df-stepper">
          {STEPS.map((s, i) => {
            const done = i < stepIdx;
            const active = i === stepIdx;
            const reachable = i <= maxStepIdx;
            return (
              <React.Fragment key={s.key}>
                <button
                  type="button"
                  onClick={() => reachable && setStepIdx(i)}
                  className={`df-step ${done ? 'df-step--done' : ''} ${active ? 'df-step--active' : ''}`}
                  style={{ cursor: reachable ? 'pointer' : 'default', background: 'transparent', border: 0 }}
                >
                  <span className="df-step__bullet">
                    {done ? <Icon name="check" size={12} /> : i + 1}
                  </span>
                  <span className="hidden md:block">
                    <span className="df-step__label">{s.title}</span>
                    <span className="block text-[10px] font-semibold text-[color:var(--df-text-faint)]">{s.hint}</span>
                  </span>
                </button>
              </React.Fragment>
            );
          })}
        </div>
      </div>

      {/* Two-pane: form + summary */}
      <section className="grid gap-6">
        <div className="df-card df-wizard-compact">
          <div className="df-card__header">
            <div>
              <div className="df-card__hint">Étape {stepIdx + 1} / {STEPS.length}</div>
              <h3 className="text-xl font-bold tracking-tight flex items-center gap-2"><Icon name={step.icon} size={18} className="text-[color:var(--df-brand-500)]" /> {step.title}</h3>
              <p className="text-[13px] text-[color:var(--df-text-muted)]">{step.hint}</p>
            </div>
          </div>

          <div className="df-card__body space-y-5">
            {saveError && (
              <div className="rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm font-semibold text-rose-700">
                {saveError}
              </div>
            )}
            {draftInfo && (
              <div className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm font-semibold text-emerald-700">
                {draftInfo}
              </div>
            )}
            {step.key === 'setup' && (
              <>
                {/* Client + Locataire 2 + Agent assigné sur une seule ligne
                    (flex-wrap) — le 2e conducteur et l'agent se lisent juste
                    à côté du nom du client plutôt qu'au bas du formulaire. */}
                <div className="flex flex-wrap items-end gap-3">
                  <div className="min-w-[260px] flex-1">
                    <label className="df-label">Rechercher un client</label>
                    <div className="flex items-stretch gap-2">
                      <select
                        className="df-input df-input--wide flex-1"
                        value={state.clientId ?? ''}
                        onChange={(e) => patch('clientId', e.target.value || null)}
                      >
                        <option value="">— Sélectionner —</option>
                        {(clients.data ?? []).map((c) => {
                          // AGENTS §5.8 — client dropdowns render as
                          // "Name · XXXXXXX (Particulier|Entreprise)" — the
                          // parenthesized kind already disambiguates CIN vs
                          // ICE, so no literal prefix. Missing identifier is
                          // still shown as '—' so the gap stays obvious.
                          const id = (c.idNumber ?? '').toString().trim();
                          const suffix = ` · ${id || '—'}`;
                          return (
                            <option key={c.id} value={c.id}>
                              {c.name}{suffix} {c.kind === 'ENTREPRISE' ? '(Entreprise)' : '(Particulier)'}
                            </option>
                          );
                        })}
                      </select>
                      <button
                        type="button"
                        className="df-btn df-btn--primary whitespace-nowrap"
                        onClick={() => {
                          setNewClientError(null);
                          setNewClientDrawerOpen(true);
                        }}
                      >
                        + Nouveau client
                      </button>
                    </div>
                  </div>
                  {/* Entreprise : la société ne conduit pas. On saisit donc
                      les locataires (personnes physiques). Locataire 1 =
                      conducteur autorisé — nom + CIN + permis obligatoires,
                      ce sont SES pièces (pas l'ICE de la société) qui
                      conditionnent la génération. Locataire 2 = optionnel.
                      Pour un particulier, le client EST le locataire 1 ;
                      on ne montre que le locataire 2 optionnel. */}
                  {selectedClient?.kind === 'ENTREPRISE' ? (
                    <>
                      <Field label="Locataire 1 — conducteur *">
                        <input
                          className="df-input"
                          placeholder="Nom du conducteur"
                          value={state.companySecondDriverName}
                          onChange={(e) => patch('companySecondDriverName', e.target.value)}
                        />
                      </Field>
                      <Field label="CIN conducteur *">
                        <input
                          className="df-input"
                          placeholder="CIN du conducteur"
                          value={state.companyDriverCin}
                          onChange={(e) => patch('companyDriverCin', e.target.value)}
                        />
                      </Field>
                      <Field label="Permis conducteur *">
                        <input
                          className="df-input"
                          placeholder="N° de permis du conducteur"
                          value={state.companyDriverLicense}
                          onChange={(e) => patch('companyDriverLicense', e.target.value)}
                        />
                      </Field>
                      <Field label="Réf. dossier assistance">
                        <input
                          className="df-input"
                          placeholder="Référence du dossier d'assistance"
                          value={state.assistanceRef}
                          onChange={(e) => patch('assistanceRef', e.target.value)}
                        />
                      </Field>
                      <Field label="Locataire 2 (optionnel)">
                        <input
                          className="df-input"
                          placeholder="Nom du 2e conducteur"
                          value={state.secondDriverName}
                          onChange={(e) => patch('secondDriverName', e.target.value)}
                        />
                      </Field>
                    </>
                  ) : (
                    <Field label="Client locataire 2 (optionnel)">
                      <input
                        className="df-input"
                        placeholder="Nom du 2e conducteur"
                        value={state.secondDriverName}
                        onChange={(e) => patch('secondDriverName', e.target.value)}
                      />
                    </Field>
                  )}
                  <Field label="Agent assigné">
                    {/* Verrouillé sur l'utilisateur courant : un contrat est
                        généré par l'agent qui le signe. */}
                    <select
                      className="df-input cursor-not-allowed opacity-80"
                      value={state.assignedAgent}
                      disabled
                      aria-disabled
                      title="L'agent assigné est automatiquement l'utilisateur connecté."
                    >
                      {state.assignedAgent ? (
                        <option value={state.assignedAgent}>{state.assignedAgent}</option>
                      ) : (
                        <option value="">— Chargement de la session… —</option>
                      )}
                    </select>
                  </Field>
                  {/* Véhicule disponible directement à côté du client. */}
                  <div className="min-w-[260px] flex-1">
                    <label className="df-label">Véhicule disponible</label>
                    <select
                      className="df-input df-input--wide"
                      value={state.vehicleId ?? ''}
                      onChange={(e) => patch('vehicleId', e.target.value || null)}
                    >
                      <option value="">— Sélectionner —</option>
                      {(vehicles.data ?? []).map((v) => {
                        // Build the human label. Fall back to "Véhicule" when
                        // both brand and model are empty so the option never
                        // collapses to just the registration.
                        const brandModel = [v.brand, v.model].filter(Boolean).join(' ').trim();
                        const label = brandModel || 'Véhicule';
                        const isSL = isSubRental(v.ownershipStatus);
                        const { label: statusFr, free } = vehicleAvailability(v);
                        return (
                          <option
                            key={v.id}
                            value={v.id}
                            // A contract created from a reservation arrives with
                            // that reservation's vehicle, which is reserved by
                            // definition — never lock the current choice out.
                            disabled={!free && state.vehicleId !== v.id}
                          >
                            {isSL ? '🟣 SL · ' : ''}{label} · {v.registration}{v.year ? ` · ${v.year}` : ''} — {statusFr}
                          </option>
                        );
                      })}
                    </select>
                    {isSubRental(selectedVehicle?.ownershipStatus) && (
                      <p className="mt-1 text-[11px] font-semibold text-amber-700">
                        ⚠️ Véhicule en sous-location (SL) — vérifiez les conditions de re-location.
                      </p>
                    )}
                  </div>
                </div>

                {!selectedClient && prefillClientName && (
                  <div className="rounded-xl border border-[color:var(--df-border)] bg-[color:var(--df-surface-sunk)] p-4">
                    <h4 className="text-[15px] font-bold">{prefillClientName}</h4>
                    <div className="mt-0.5 text-[12px] text-[color:var(--df-text-muted)]">Chargement des détails du client…</div>
                  </div>
                )}

                {selectedClient && (
                  <div className="rounded-xl border border-[color:var(--df-border)] bg-[color:var(--df-surface-sunk)] p-4">
                    <div className="flex items-start justify-between gap-3">
                      <div>
                        <div className="text-[11px] font-bold uppercase tracking-[0.14em] text-[color:var(--df-text-faint)]">{selectedClient.kind}</div>
                        <h4 className="text-[15px] font-bold">{selectedClient.name}</h4>
                        <div className="mt-0.5 text-[12px] text-[color:var(--df-text-muted)]">{selectedClient.email} · {selectedClient.phone}</div>
                      </div>
                      <StatusChip
                        label={selectedClient.complianceStatus}
                        tone={
                          selectedClient.complianceStatus === 'VERIFIED' ? 'success'
                          : selectedClient.complianceStatus === 'BLACKLISTED' || selectedClient.complianceStatus === 'REJECTED' ? 'danger'
                          : selectedClient.complianceStatus === 'UNDER_REVIEW' ? 'warning'
                          : 'neutral'
                        }
                        dot
                      />
                    </div>
                    <div className="mt-3 grid grid-cols-2 gap-3 text-[12px] md:grid-cols-3">
                      <InfoBit label="CIN / ID" value={selectedClient.idNumber ?? '—'} />
                      <InfoBit label="Passeport" value={selectedClient.passportNumber ?? '—'} />
                      <InfoBit label="ICE" value={selectedClient.ice ?? '—'} />
                      <InfoBit label="Permis" value={selectedClient.licenseNumber ?? '—'} />
                    </div>
                    {!identityComplete && (
                      <div className="mt-3 rounded-xl border border-rose-200 bg-rose-50 px-3 py-2.5 text-[12px] text-rose-800">
                        <div className="font-black">Documents obligatoires manquants</div>
                        <ul className="mt-1 list-disc pl-5 text-[11.5px]">
                          {!hasIdentityForContract && (
                            <li>
                              {isCompanyClient
                                ? 'CIN du conducteur — à saisir ci-dessus.'
                                : 'CIN ou passeport — ni numéro saisi ni document attaché.'}
                            </li>
                          )}
                          {!hasLicenseForContract && (
                            <li>
                              {isCompanyClient
                                ? 'Permis du conducteur — à saisir ci-dessus.'
                                : 'Permis de conduire — ni numéro saisi ni document attaché.'}
                            </li>
                          )}
                        </ul>
                        <div className="mt-1 text-[11px]">
                          {isCompanyClient
                            ? 'Pour une entreprise, la CIN et le permis sont ceux du conducteur autorisé.'
                            : 'Ajoutez les documents dans la fiche client puis revenez ici — le contrat ne peut pas être généré sans.'}
                        </div>
                      </div>
                    )}
                  </div>
                )}
              </>
            )}

            {step.key === 'setup' && (
              <>
                {!selectedVehicle && prefillVehicleName && (
                  <div className="rounded-xl border border-[color:var(--df-border)] bg-[color:var(--df-surface-sunk)] p-4">
                    <div className="text-[15px] font-bold">{prefillVehicleName}</div>
                    <div className="mt-0.5 text-[12px] text-[color:var(--df-text-muted)]">Chargement des détails du véhicule…</div>
                  </div>
                )}

                {selectedVehicle && (
                  <div className="rounded-xl border border-[color:var(--df-border)] bg-[color:var(--df-surface-sunk)] p-4">
                    <div className="flex items-start gap-3">
                      <div className="flex h-14 w-14 items-center justify-center rounded-xl bg-[color:var(--df-brand-50)] text-[color:var(--df-brand-600)] dark:bg-[color:var(--df-brand-100)]">
                        <Icon name="car" size={22} />
                      </div>
                      <div className="min-w-0 flex-1">
                        <div className="text-[15px] font-bold">{selectedVehicle.brand} {selectedVehicle.model}</div>
                        <div className="font-mono text-[11px] text-[color:var(--df-text-muted)]">{selectedVehicle.registration}</div>
                        <div className="mt-2 grid grid-cols-2 gap-2 text-[12px] md:grid-cols-4">
                          <InfoBit label="Année" value={String(selectedVehicle.year)} />
                          <InfoBit label="Carburant" value={selectedVehicle.fuel ?? '—'} />
                          <InfoBit label="Kilométrage" value={`${(selectedVehicle.mileageKm ?? 0).toLocaleString('fr-MA')} km`} />
                          <InfoBit label="Valeur nette" value={formatCurrencyMad(selectedVehicle.currentValueMad ?? 0)} />
                        </div>
                      </div>
                    </div>
                  </div>
                )}
              </>
            )}

            {step.key === 'setup' && (
              <div className="grid gap-3 md:grid-cols-2">
                {visibleContractTypes.map((t) => {
                  const active = state.type === t.value;
                  return (
                    <button
                      key={t.value}
                      type="button"
                      onClick={() => patch('type', t.value)}
                      className={`group relative flex items-center text-start gap-3 rounded-2xl border p-4 pe-10 min-h-[76px] transition ${
                        active
                          ? 'border-[color:var(--df-brand-500)] bg-[color:var(--df-brand-50)] dark:bg-[color:var(--df-brand-100)] shadow-[var(--df-ring)]'
                          : 'border-[color:var(--df-border)] bg-[color:var(--df-surface)] hover:border-[color:var(--df-border-strong)]'
                      }`}
                    >
                      <div
                        className="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl"
                        style={{
                          background: active ? 'linear-gradient(135deg, var(--df-brand-500), var(--df-brand-700))' : 'var(--df-surface-sunk)',
                          color: active ? '#fff' : 'var(--df-brand-600)',
                        }}
                      >
                        <Icon name={t.icon} size={18} />
                      </div>
                      <div className="min-w-0 flex-1">
                        <div className="text-[14px] font-bold leading-tight">{t.label}</div>
                        {t.sub && (
                          <div className="mt-0.5 text-[12px] text-[color:var(--df-text-muted)] leading-snug">{t.sub}</div>
                        )}
                      </div>
                      {active && (
                        <span className="absolute top-1/2 -translate-y-1/2 end-3 flex h-6 w-6 items-center justify-center rounded-full bg-[color:var(--df-brand-500)] text-white">
                          <Icon name="check" size={12} />
                        </span>
                      )}
                    </button>
                  );
                })}
              </div>
            )}

            {step.key === 'setup' && (
              <>
                <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                  {/* Date de début (date système, lecture seule) + Durée +
                      Date de fin sur la même rangée. Durée ET Date de fin se
                      recalculent l'un l'autre : Durée → endDate = start +
                      durée ; endDate → durée = endDate − start. */}
                  <Field label="Date & heure de début">
                    <DateField
                      withTime
                      className="df-input bg-slate-50 text-slate-500"
                      value={new Date().toISOString().slice(0, 16)}
                      onChange={() => {}}
                      disabled
                    />
                  </Field>
                  {/* Durée en mois ET jours : les deux champs sont saisissables.
                      La Date de fin est recalculée à chaque frappe. */}
                  <Field label="Durée (mois / jours) *">
                    <div className="flex items-center gap-2">
                      <div className="flex items-center gap-1">
                        <input
                          type="number"
                          min={0}
                          className="df-input w-20"
                          value={state.durationMonths || ''}
                          onChange={(e) => {
                            const months = Math.max(0, Number(e.target.value) || 0);
                            setState((s) => {
                              const next = { ...s, durationMonths: months };
                              if (s.startDate) {
                                next.endDate = addDurationIso(s.startDate, months, s.durationExtraDays);
                              }
                              return next;
                            });
                          }}
                        />
                        <span className="text-xs font-bold text-slate-500">mois</span>
                      </div>
                      <div className="flex items-center gap-1">
                        <input
                          type="number"
                          min={0}
                          className="df-input w-20"
                          value={state.durationExtraDays || ''}
                          onChange={(e) => {
                            const days = Math.max(0, Number(e.target.value) || 0);
                            setState((s) => {
                              const next = { ...s, durationExtraDays: days };
                              if (s.startDate) {
                                next.endDate = addDurationIso(s.startDate, s.durationMonths, days);
                              }
                              return next;
                            });
                          }}
                        />
                        <span className="text-xs font-bold text-slate-500">jours</span>
                      </div>
                    </div>
                    {(state.durationMonths === 0 && state.durationExtraDays === 0) && (
                      <div className="mt-1 text-[11px] font-semibold text-rose-600">
                        Requis pour continuer.
                      </div>
                    )}
                  </Field>
                  <Field label="Date & heure de fin *">
                    <DateField
                      withTime
                      className="df-input"
                      value={state.endDate ?? ''}
                      required
                      onChange={(dfValue) => {
                        const v = dfValue || null;
                        setState((s) => {
                          const next = { ...s, endDate: v };
                          if (v && s.startDate) {
                            // Durée toujours scindée en mois + jours restants,
                            // pour alimenter les deux champs de saisie.
                            const dur = durationBetween(s.startDate, v);
                            next.durationMonths = dur.months;
                            next.durationExtraDays = dur.days;
                          }
                          return next;
                        });
                      }}
                    />
                    {!state.endDate && (
                      <div className="mt-1 text-[11px] font-semibold text-rose-600">
                        Requis pour continuer.
                      </div>
                    )}
                  </Field>
                  <Field label={`${state.type === 'CREDIT_AUTO' ? 'Mensualité' : isDailyRent ? 'Loyer / jour' : 'Loyer mensuel'} (MAD) *`}>
                    <input
                      type="number"
                      min={1}
                      required
                      className="df-input"
                      value={state.monthlyRentMad || ''}
                      onChange={(e) => patch('monthlyRentMad', Number(e.target.value))}
                    />
                    {!state.monthlyRentMad && (
                      <div className="mt-1 text-[11px] font-semibold text-rose-600">
                        Requis pour continuer.
                      </div>
                    )}
                  </Field>
                  {/* Montant total — Loyer × Durée. Lecture seule : recalculé
                      à la volée pour que l'agent voit tout de suite ce qui
                      sera facturé au client. */}
                  <Field label="Montant total (MAD)">
                    <input
                      type="text"
                      readOnly
                      disabled
                      className="df-input bg-slate-50 font-black text-[color:var(--df-brand-600)]"
                      value={totalAmount > 0 ? formatCurrencyMad(totalAmount) : '—'}
                    />
                    <div className="mt-1 text-[10px] text-[color:var(--df-text-muted)]">
                      {isDailyRent
                        ? `${state.monthlyRentMad || 0} MAD × ${state.durationExtraDays || 0} jour${state.durationExtraDays > 1 ? 's' : ''}`
                        : `${state.monthlyRentMad || 0} MAD × ${state.durationMonths || 0} mois${state.durationExtraDays > 0 ? ` + ${state.durationExtraDays} j` : ''}`}
                    </div>
                  </Field>
                  <Field label="Kilométrage mensuel inclus *">
                    <input
                      type="number"
                      min={1}
                      required
                      className="df-input"
                      value={state.kmInclMonth || ''}
                      onChange={(e) => patch('kmInclMonth', Math.max(0, Number(e.target.value)))}
                    />
                    {!state.kmInclMonth && (
                      <div className="mt-1 text-[11px] font-semibold text-rose-600">
                        Requis pour continuer.
                      </div>
                    )}
                  </Field>
                  <Field label="Franchise d'assurance (MAD) *">
                    <input
                      type="number"
                      min={1}
                      required
                      className="df-input"
                      value={state.securityDepositMad || ''}
                      onChange={(e) => patch('securityDepositMad', Number(e.target.value))}
                    />
                    {!state.securityDepositMad && (
                      <div className="mt-1 text-[11px] font-semibold text-rose-600">
                        Requis pour continuer.
                      </div>
                    )}
                  </Field>
                  <Field label="Franchise encaissée par">
                    <select
                      className="df-input"
                      value={state.depositMethod}
                      onChange={(e) => patch('depositMethod', e.target.value as WizardState['depositMethod'])}
                    >
                      <option value="">— Pas encore encaissée —</option>
                      <option value="cash">Espèces</option>
                      <option value="cheque">Chèque</option>
                      <option value="bank_transfer">Virement</option>
                      <option value="card">Carte</option>
                      <option value="other">Autre</option>
                    </select>
                  </Field>
                  {state.depositMethod === 'cheque' && (
                    <>
                      <Field label="N° chèque franchise">
                        <input
                          className="df-input"
                          value={state.depositChequeNumber}
                          onChange={(e) => patch('depositChequeNumber', e.target.value)}
                        />
                      </Field>
                      <Field label="Banque">
                        <input
                          className="df-input"
                          placeholder="Ex : CIH Bank"
                          value={state.depositChequeBank}
                          onChange={(e) => patch('depositChequeBank', e.target.value)}
                        />
                      </Field>
                      <Field label="Date du chèque">
                        <DateField
                          className="df-input"
                          value={state.depositChequeDate}
                          onChange={(v) => patch('depositChequeDate', v)}
                        />
                      </Field>
                      <div className="md:col-span-2">
                        <ChequeDuplicateWarning
                          number={state.depositChequeNumber}
                          bank={state.depositChequeBank}
                          onResult={(message) =>
                            setChequeDuplicates((prev) =>
                              prev.__franchise === message ? prev : { ...prev, __franchise: message },
                            )
                          }
                        />
                      </div>
                      <div className="md:col-span-2">
                        <div className="flex flex-wrap items-center gap-2 rounded-xl border border-dashed border-indigo-300 bg-indigo-50/50 px-3 py-2.5">
                          <div className="min-w-0 flex-1">
                            <div className="text-xs font-black text-indigo-900">Scanner le chèque de franchise</div>
                            <div className="text-[11px] text-indigo-700/80">Extraction automatique du n°, banque, date et montant.</div>
                          </div>
                          <label
                            htmlFor="franchise-cheque-scan"
                            className={`inline-flex cursor-pointer items-center gap-1.5 rounded-lg px-3 py-1.5 text-[11px] font-black uppercase tracking-wider transition ${
                              scanningFranchise
                                ? 'bg-indigo-400 text-white cursor-wait'
                                : 'bg-indigo-600 text-white hover:bg-indigo-700'
                            }`}
                          >
                            <Icon name="scan" size={12} />
                            {scanningFranchise ? 'Analyse…' : 'Importer / Photo'}
                          </label>
                          <input
                            id="franchise-cheque-scan"
                            type="file"
                            accept="image/*,application/pdf"
                            className="hidden"
                            disabled={scanningFranchise}
                            onChange={(e) => {
                              const file = e.target.files?.[0];
                              if (file) handleFranchiseChequeScan(file);
                              e.target.value = '';
                            }}
                          />
                        </div>
                        {franchiseScanError && (
                          <div className="mt-1 text-[11px] font-semibold text-rose-700">⚠ {franchiseScanError}</div>
                        )}
                      </div>
                    </>
                  )}
                  {state.type === 'LOA' && (
                    <Field label="Valeur résiduelle (%)">
                      <input
                        type="number"
                        className="df-input"
                        value={state.residualValuePct}
                        onChange={(e) => patch('residualValuePct', Number(e.target.value))}
                      />
                    </Field>
                  )}
                </div>
                <div className="mt-6 space-y-4">
                  <div className="flex items-center justify-between">
                    <span className="df-label mb-0">Modes de paiement</span>
                    <button type="button" className="df-btn df-btn--subtle df-btn--sm" onClick={addPayment}>
                      <Icon name="plus" size={13} /> Ajouter un mode
                    </button>
                  </div>
                  {state.payments.map((p, i) => (
                    <div key={p.id} className="rounded-xl border border-[color:var(--df-border)] p-4 space-y-3">
                      <div className="flex items-center justify-between">
                        <span className="text-[12px] font-bold text-[color:var(--df-text-muted)]">Paiement {i + 1}</span>
                        {state.payments.length > 1 && (
                          <button type="button" className="df-btn df-btn--ghost df-btn--sm text-rose-600" onClick={() => removePayment(p.id)}>
                            <Icon name="close" size={12} /> Supprimer
                          </button>
                        )}
                      </div>
                      <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                        <Field label="Mode">
                          <select className="df-input" value={p.method} onChange={(e) => updatePayment(p.id, 'method', e.target.value)}>
                            <option value="virement">Virement</option>
                            <option value="cheque">Chèque</option>
                            <option value="espece">Espèce</option>
                            <option value="carte">Carte</option>
                            <option value="autre">Autre</option>
                          </select>
                        </Field>
                        <Field label="Montant (MAD) — optionnel">
                          <input
                            type="number"
                            className="df-input"
                            placeholder="—"
                            value={p.amount}
                            onChange={(e) => updatePayment(p.id, 'amount', e.target.value === '' ? '' : Number(e.target.value))}
                          />
                        </Field>
                        {(p.method === 'virement' || p.method === 'carte' || p.method === 'autre') && (
                          <Field label="Référence">
                            <input className="df-input" value={p.reference} onChange={(e) => updatePayment(p.id, 'reference', e.target.value)} />
                          </Field>
                        )}
                        {p.method === 'cheque' && (
                          <>
                            <Field label="N° chèque">
                              <input className="df-input" value={p.chequeNumber} onChange={(e) => updatePayment(p.id, 'chequeNumber', e.target.value)} />
                            </Field>
                            <Field label="Banque">
                              <input className="df-input" placeholder="Ex : Attijariwafa" value={p.chequeBank ?? ''} onChange={(e) => updatePayment(p.id, 'chequeBank', e.target.value)} />
                            </Field>
                            <Field label="Date chèque">
                              <DateField className="df-input" value={p.chequeDate ?? ''} onChange={(dfValue) => updatePayment(p.id, 'chequeDate', dfValue)} />
                            </Field>
                            <div className="md:col-span-2">
                              <ChequeDuplicateWarning
                                number={p.chequeNumber}
                                bank={p.chequeBank}
                                onResult={(message) =>
                                  setChequeDuplicates((prev) =>
                                    prev[p.id] === message ? prev : { ...prev, [p.id]: message },
                                  )
                                }
                              />
                            </div>
                            <div className="md:col-span-2">
                              <div className="flex flex-wrap items-center gap-2 rounded-xl border border-dashed border-indigo-300 bg-indigo-50/50 px-3 py-2.5">
                                <div className="min-w-0 flex-1">
                                  <div className="text-xs font-black text-indigo-900">Scanner le chèque</div>
                                  <div className="text-[11px] text-indigo-700/80">Extraction automatique du n°, banque, date et montant.</div>
                                </div>
                                <label
                                  htmlFor={`cheque-scan-${p.id}`}
                                  className={`inline-flex cursor-pointer items-center gap-1.5 rounded-lg px-3 py-1.5 text-[11px] font-black uppercase tracking-wider transition ${
                                    scanningPayment === p.id
                                      ? 'bg-indigo-400 text-white cursor-wait'
                                      : 'bg-indigo-600 text-white hover:bg-indigo-700'
                                  }`}
                                >
                                  <Icon name="scan" size={12} />
                                  {scanningPayment === p.id ? 'Analyse…' : 'Importer / Photo'}
                                </label>
                                <input
                                  id={`cheque-scan-${p.id}`}
                                  type="file"
                                  accept="image/*,application/pdf"
                                  className="hidden"
                                  disabled={scanningPayment === p.id}
                                  onChange={(e) => {
                                    const file = e.target.files?.[0];
                                    if (file) handleChequeScan(p.id, file);
                                    e.target.value = '';
                                  }}
                                />
                              </div>
                              {scanError[p.id] && (
                                <div className="mt-1 text-[11px] font-semibold text-rose-700">⚠ {scanError[p.id]}</div>
                              )}
                            </div>
                          </>
                        )}
                      </div>
                    </div>
                  ))}
                  <div className="grid grid-cols-1 gap-4 md:grid-cols-2 pt-2">
                    <Field label="Jour de paiement attendu (1–31)">
                      <input
                        type="number"
                        className="df-input"
                        min={1}
                        max={31}
                        value={state.expectedPaymentDay}
                        onChange={(e) => patch('expectedPaymentDay', e.target.value === '' ? '' : Number(e.target.value))}
                      />
                    </Field>
                    <Field label="Conditions de paiement">
                      <input className="df-input" value={state.paymentTerms} onChange={(e) => patch('paymentTerms', e.target.value)} />
                    </Field>
                  </div>
                </div>
              </>
            )}

            {step.key === 'annex' && (() => {
              // Les Annexes se calquent sur l'onglet Clients de /settings/parameters :
              // seuls les documents cochés par l'admin sont affichés, selon le type
              // de client sélectionné. Les documents déjà rattachés au client
              // apparaissent en lecture seule (ExistingDocRow) à la place du dropzone.
              const clientKind = selectedClient?.kind ?? 'PARTICULIER';
              const settingsCsv = clientKind === 'ENTREPRISE'
                ? settingsQ.data?.clients?.required_documents_entreprise
                : settingsQ.data?.clients?.required_documents_individual;
              const requiredDocs = requiredDocsFor(clientKind, settingsCsv);
              const existingByCode: Record<string, DocumentCenterItem | undefined> = {
                cin: cinDoc,
                passport: passportDoc,
                driving_license: permisDoc,
              };
              return (
              <>
                <div className="space-y-3">
                  <div className="text-[12px] font-bold uppercase tracking-[0.12em] text-[color:var(--df-text-faint)]">Documents client</div>
                  {requiredDocs.length === 0 ? (
                    <div className="rounded-xl border border-dashed border-[color:var(--df-border)] px-4 py-6 text-center text-xs text-[color:var(--df-text-faint)]">
                      Aucun document requis configuré pour ce type de client.
                      <Link to="/settings/parameters?tab=clients" className="ml-1 font-semibold text-[color:var(--df-brand-600)] underline">
                        Configurer dans Paramètres
                      </Link>
                    </div>
                  ) : (
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                      {requiredDocs.map((d) => {
                        const existing = existingByCode[d.code];
                        return existing
                          ? <ExistingDocRow key={d.code} doc={existing} label={d.label} />
                          : <UploadZone key={d.code} label={d.label} hint={d.sub} />;
                      })}
                    </div>
                  )}
                </div>
                <div className="mt-5 space-y-3">
                  <div className="text-[12px] font-bold uppercase tracking-[0.12em] text-[color:var(--df-text-faint)]">Documents du véhicule</div>
                  <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    <UploadZone label="Carte grise" hint="Recto / verso · JPG / PDF" />
                    <UploadZone label="Assurance" hint="Attestation en cours · JPG / PDF" />
                    <UploadZone label="Visite technique" hint="Certificat · JPG / PDF" />
                    <UploadZone label="Autorisation de circulation" hint="Vignette / TSAV · JPG / PDF" />
                  </div>
                </div>
                <div className="mt-5 space-y-3">
                  <div className="text-[12px] font-bold uppercase tracking-[0.12em] text-[color:var(--df-text-faint)]">Photos véhicule avant livraison</div>
                  <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    <UploadZone label="Avant" hint="JPG / PNG" />
                    <UploadZone label="Arrière" hint="JPG / PNG" />
                    <UploadZone label="Côté gauche" hint="JPG / PNG" />
                    <UploadZone label="Côté droit" hint="JPG / PNG" />
                    <UploadZone label="Intérieur / tableau de bord" hint="JPG / PNG" />
                  </div>
                </div>
              </>
              );
            })()}

            {step.key === 'review' && (
              <ContractPaperPreview
                values={{
                  contract_number: 'attribué à l’enregistrement',
                  customer_last_name: selectedClient?.name,
                  customer_cin: selectedClient?.idNumber,
                  customer_license: selectedClient?.licenseNumber,
                  customer_address: selectedClient?.address,
                  customer_phone: selectedClient?.phone,
                  driver_last_name: state.companySecondDriverName || state.secondDriverName,
                  // Entreprise : CIN / permis du conducteur autorisé.
                  driver_cin: isCompanyClient ? state.companyDriverCin || null : null,
                  driver_license: isCompanyClient ? state.companyDriverLicense || null : null,
                  vehicle_brand: selectedVehicle ? `${selectedVehicle.brand} ${selectedVehicle.model}`.trim() : null,
                  vehicle_plate: selectedVehicle?.registration,
                  start_date: state.startDate ? formatDate(state.startDate) : null,
                  end_date: state.endDate ? formatDate(state.endDate) : null,
                  fuel: selectedVehicle?.fuel,
                  days: state.durationMonths * 30 + state.durationExtraDays || null,
                  unit_price:
                    state.durationMonths * 30 + state.durationExtraDays > 0
                      ? formatCurrencyMad(totalAmount / (state.durationMonths * 30 + state.durationExtraDays))
                      : null,
                  // 'Assurance' row on the paper form carries the Franchise
                  // d'assurance amount — the agency's agreed deductible, not
                  // the fleet-level insurance expiry.
                  insurance: state.securityDepositMad > 0
                    ? formatCurrencyMad(state.securityDepositMad)
                    : null,
                  total_ttc: formatCurrencyMad(totalAmount),
                  payment_method: state.depositMethod
                    ? ({ cash: 'Espèces', cheque: 'Chèque', bank_transfer: 'Virement', card: 'Carte', other: 'Autre' } as Record<string, string>)[state.depositMethod]
                    : state.paymentTerms,
                }}
                papers={{
                  insurance: !!selectedVehicle?.insuranceExpiry && new Date(selectedVehicle.insuranceExpiry).getTime() >= Date.now(),
                  registration: !!selectedVehicle?.registration,
                  circulation: !!selectedVehicle?.registration,
                  vignette: !!selectedVehicle?.vignetteExpiry && new Date(selectedVehicle.vignetteExpiry).getTime() >= Date.now(),
                  inspection: !!selectedVehicle?.techControlExpiry && new Date(selectedVehicle.techControlExpiry).getTime() >= Date.now(),
                }}
              />
            )}
          </div>

          <div className="flex items-center justify-between gap-3 border-t border-[color:var(--df-border)] px-5 py-4">
            <button
              className="df-btn df-btn--ghost df-btn--sm"
              disabled={stepIdx === 0}
              onClick={() => {
                setStepIdx((s) => Math.max(0, s - 1));
                window.scrollTo({ top: 0, behavior: 'smooth' });
              }}
            >
              <Icon name="chevron-left" size={14} /> Précédent
            </button>
            <div className="flex items-center gap-2">
              <button className="df-btn df-btn--subtle df-btn--sm" disabled={draftBusy || hasUsedCheque} onClick={() => void handleSaveDraft()}>
                <Icon name="download" size={14} /> {draftBusy ? 'Traitement…' : 'Sauver brouillon'}
              </button>
              {stepIdx === STEPS.length - 1 ? (
                <button
                  className="df-btn df-btn--primary"
                  disabled={saving || !state.clientId || !state.vehicleId || state.kmInclMonth <= 0 || hasUsedCheque || !identityComplete}
                  onClick={() => void submit()}
                >
                  <Icon name="download" size={14} /> {saving ? 'Création…' : 'Sauvegarder & télécharger PDF'}
                </button>
              ) : (
                <button
                  className="df-btn df-btn--primary df-btn--sm"
                  disabled={!canNext}
                  onClick={() => {
                    setStepIdx((s) => {
                      const next = Math.min(STEPS.length - 1, s + 1);
                      setMaxStepIdx((m) => Math.max(m, next));
                      return next;
                    });
                    // Remonter en haut : sinon on reste collé au bas de
                    // l'étape précédente et on rate le début de la suivante.
                    window.scrollTo({ top: 0, behavior: 'smooth' });
                  }}
                >
                  Suivant <Icon name="chevron-right" size={14} />
                </button>
              )}
            </div>
          </div>
        </div>

        {/* Aside « Résumé contrat » volontairement retirée : l'écran
            unique Détails contrat porte déjà tous les champs, les doublons
            dans la colonne de droite n'apportaient plus rien. */}
      </section>

      <DrawerPanel
        open={newClientDrawerOpen}
        title="Nouveau client"
        onClose={() => setNewClientDrawerOpen(false)}
        widthClass="max-w-2xl"
      >
        <CustomerForm
          mode="create"
          error={newClientError}
          submitting={createCustomerMut.isPending}
          branches={branchesQ.data?.data ?? []}
          onCancel={() => setNewClientDrawerOpen(false)}
          onSubmit={(payload, scans) => {
            setNewClientError(null);
            createCustomerMut.mutate({ payload, scans });
          }}
        />
      </DrawerPanel>
    </div>
  );
};

const Field: React.FC<{ label: string; children: React.ReactNode }> = ({ label, children }) => (
  <div>
    <label className="df-label">{label}</label>
    {children}
  </div>
);

const InfoBit: React.FC<{ label: string; value: string }> = ({ label, value }) => (
  <div>
    <div className="text-[10px] font-bold uppercase tracking-[0.14em] text-[color:var(--df-text-faint)]">{label}</div>
    <div className="mt-0.5 font-semibold">{value}</div>
  </div>
);

const AIHint: React.FC<{ text: string; tone?: 'brand' | 'success' | 'warning' | 'info' }> = ({ text, tone = 'brand' }) => {
  const color =
    tone === 'success' ? 'var(--df-success-500)'
    : tone === 'warning' ? 'var(--df-warning-500)'
    : tone === 'info' ? 'var(--df-info-500)'
    : 'var(--df-brand-500)';
  return (
    <div
      className="mt-3 flex items-start gap-2 rounded-xl border p-3"
      style={{
        borderColor: `color-mix(in srgb, ${color} 30%, transparent)`,
        background: `color-mix(in srgb, ${color} 8%, transparent)`,
      }}
    >
      <Icon name="sparkles" size={14} style={{ color }} className="mt-0.5 shrink-0" />
      <span className="text-[12.5px] leading-relaxed">{text}</span>
    </div>
  );
};

const ExistingDocRow: React.FC<{ doc: DocumentCenterItem; label: string }> = ({ doc, label }) => (
  <div className="flex items-center justify-between rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 dark:border-emerald-900 dark:bg-emerald-950/40">
    <div className="flex items-center gap-2">
      <Icon name="check" size={14} className="text-emerald-600 dark:text-emerald-400 shrink-0" />
      <div>
        <div className="text-[12px] font-bold text-emerald-800 dark:text-emerald-300">{label}</div>
        <div className="text-[11px] text-emerald-700 dark:text-emerald-400">{doc.title}{doc.createdAt ? ` · ${formatDate(new Date(doc.createdAt))}` : ''}</div>
      </div>
    </div>
    <button
      type="button"
      className="df-btn df-btn--ghost df-btn--sm text-emerald-700 dark:text-emerald-400"
      onClick={() => void documentCenterApi.openInNewTab(doc.id)}
    >
      <Icon name="download" size={12} /> Voir
    </button>
  </div>
);


