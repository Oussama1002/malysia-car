import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Link, useLocation, useNavigate } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ApiError, endpoints, getApiBase, apiClient } from '@/services/apiClient';
import { queryKeys } from '@/services/queryKeys';
import { opsApi, type RentalAvailabilityDto, type ReservationDto } from '@/services/opsApi';
import type { CustomerDto, FleetVehicleDto } from '@/services/dtos';
import { StatusBadge } from '@/modules/shared/components/StatusBadge';
import { SearchFilterBar } from '@/modules/shared/components/SearchFilterBar';
import { ReservationCalendar } from '@/modules/rentals/ReservationCalendar';
import { Modal } from '@/modules/shared/components/Modal';
import { DrawerPanel } from '@/modules/shared/components/DrawerPanel';
import { DateField } from '@/modules/shared/components/DateField';
import { CustomerForm } from '@/modules/customers/CustomerForm';
import type { ScannedDocument } from '@/modules/customers/CustomerIdentityScanner';
import { createCustomer, type CustomerCreatePayload } from '@/services/customersApi';
import { listBranches, getSettings } from '@/services/adminApi';
import { companySettingsApi } from '@/services/companySettingsApi';
import { documentReaderApi } from '@/services/documentReaderApi';
import { MissionCreationDrawer } from '@/modules/rentals/MissionCreationDrawer';
import type { FromLeadNavState } from '@/modules/rentals/WebsiteLeadsPage';
import { exportApi } from '@/services/exportApi';

/** Convertit un ISO date vers le format attendu par `<input type="datetime-local">`. */
function isoToLocalInput(iso?: string | null): string {
  if (!iso) return '';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return '';
  const pad = (n: number) => (n < 10 ? '0' + n : String(n));
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

/** Décompose un `full_name` en prénom / nom pour le profil Particulier. */
function splitFullName(full: string): { first: string; last: string } {
  const parts = full.trim().split(/\s+/).filter(Boolean);
  if (parts.length === 0) return { first: '—', last: '—' };
  if (parts.length === 1) return { first: parts[0], last: parts[0] };
  return { first: parts[0], last: parts.slice(1).join(' ') };
}

/** Normalise un numéro de téléphone pour comparaison (chiffres uniquement). */
function digitsOf(v: string | null | undefined): string {
  return (v ?? '').replace(/\D/g, '');
}

const RENTAL_REASON_LABELS: Record<string, string> = {
  vehicle_not_found: 'Véhicule introuvable.',
  invalid_range: 'Plage de dates invalide.',
  vehicle_status_unavailable: 'Statut flotte : véhicule non louable.',
  vehicle_availability_flag: 'Véhicule marqué indisponible à la location.',
  overlapping_reservation: 'Réservation concurrente sur la même période.',
  active_contract_overlap: 'Contrat actif (crédit / LOA) en chevauchement.',
  overlapping_mission: 'Mission planifiée sur ce créneau.',
  vehicle_in_maintenance: 'Réparation / atelier en cours.',
  vehicle_accident_hold: 'Dossier sinistre ouvert.',
};

function formatRentalConflict(r: RentalAvailabilityDto): string {
  const msgs = r.messages ?? {};
  return r.reasons.map((c) => msgs[c] ?? RENTAL_REASON_LABELS[c] ?? c).join(' · ');
}

function hasBackend(): boolean {
  return !!getApiBase();
}

type ApiListResponse<T> = { data: T[]; meta?: unknown; links?: unknown };
const FLOW = ['draft', 'reserved', 'confirmed', 'pickup_scheduled', 'handed_over', 'active', 'extension_requested', 'return_scheduled', 'returned', 'inspection_pending', 'damage_pending', 'billing_pending', 'closed', 'cancelled'];

const STATUS_FR: Record<string, string> = {
  draft:               'Brouillon',
  reserved:            'Réservé',
  confirmed:           'Confirmé',
  pickup_scheduled:    'Remise planifiée',
  handed_over:         'Remis',
  active:              'En cours',
  extension_requested: 'Prolongation demandée',
  return_scheduled:    'Retour planifié',
  returned:            'Retourné',
  inspection_pending:  'Inspection en attente',
  damage_pending:      'Dommages en attente',
  billing_pending:     'Facturation en attente',
  closed:              'Clôturé',
  cancelled:           'Annulé',
};

type BadgeTone = 'success' | 'danger' | 'brand' | 'info' | 'warning';

/**
 * Statut affiché d'une réservation — vocabulaire métier simple, indépendant du
 * statut interne du backend (qui peut renvoyer pickup_scheduled, handed_over…).
 *
 *  - Brouillon            : réservation encore en intention (draft)
 *  - Réservé (défaut)     : réservation validée, sans contrat
 *  - Confirmé             : un contrat a été généré
 *  - En cours             : contrat généré ET on est dans la durée de location
 *  - Annulé / Clôturé / Retourné : états terminaux conservés
 */
function reservationDisplayStatus(r: {
  status: string;
  has_contract?: boolean;
  desired_start_at?: string;
  desired_end_at?: string;
}): { label: string; tone: BadgeTone } {
  if (r.status === 'cancelled') return { label: 'Annulé', tone: 'danger' };
  if (r.status === 'closed') return { label: 'Clôturé', tone: 'success' };
  if (r.status === 'returned') return { label: 'Retourné', tone: 'success' };
  if (r.status === 'draft') return { label: 'Brouillon', tone: 'info' };

  const now = Date.now();
  const start = r.desired_start_at ? new Date(r.desired_start_at).getTime() : NaN;
  const end = r.desired_end_at ? new Date(r.desired_end_at).getTime() : NaN;
  const withinPeriod = !Number.isNaN(start) && !Number.isNaN(end) && now >= start && now <= end;

  if (r.has_contract) {
    if (withinPeriod || r.status === 'active' || r.status === 'handed_over') {
      return { label: 'En cours', tone: 'brand' };
    }
    return { label: 'Confirmé', tone: 'success' };
  }
  return { label: 'Réservé', tone: 'success' };
}

export const ReservationsOpsPage: React.FC = () => {
  const nav = useNavigate();
  const location = useLocation();
  const qc = useQueryClient();
  // Lead à marquer `converted` après création réussie — alimenté quand on
  // arrive depuis la page « Demandes du site ».
  const [convertingLeadId, setConvertingLeadId] = useState<string | null>(null);
  const [leadBanner, setLeadBanner] = useState<FromLeadNavState | null>(null);
  const leadConsumedRef = useRef(false);
  const [q, setQ] = useState('');
  const [selectedReservationId, setSelectedReservationId] = useState<string | null>(null);
  const [pickupForm, setPickupForm] = useState({ odometer: '', fuel_level: '', condition_notes: '', signature: '' });
  const [returnForm, setReturnForm] = useState({ odometer: '', fuel_level: '', condition_notes: '', signature: '' });
  const [extensionForm, setExtensionForm] = useState({ new_end_at: '', additional_amount: '' });
  const [damageForm, setDamageForm] = useState({ damage_type: 'body', description: '', estimated_cost: '', responsible_party: 'customer' });
  const [billingForm, setBillingForm] = useState({ issue_date: '', due_date: '' });
  const [createError, setCreateError] = useState<string | null>(null);
  const [newResOpen, setNewResOpen] = useState(false);
  const [availCheckOpen, setAvailCheckOpen] = useState(false);
  const [availForm, setAvailForm] = useState({ vehicle_id: '', start_at: '', end_at: '' });
  const [newClientDrawerOpen, setNewClientDrawerOpen] = useState(false);
  const [newClientError, setNewClientError] = useState<string | null>(null);

  const reservationsQ = useQuery({
    queryKey: queryKeys.reservations,
    queryFn: async () => opsApi.reservations(),
    enabled: hasBackend(),
  });

  const customersQ = useQuery({
    queryKey: queryKeys.customers.all,
    queryFn: async () => (await apiClient<ApiListResponse<CustomerDto>>(`${endpoints.customers.list}?per_page=500`)).data,
    enabled: hasBackend(),
    staleTime: 5 * 60_000,
  });

  const branchesQ = useQuery({ queryKey: ['admin', 'branches'], queryFn: () => listBranches(), enabled: hasBackend(), staleTime: 5 * 60_000 });

  const createCustomerMut = useMutation({
    mutationFn: async (vars: { payload: CustomerCreatePayload; scans: ScannedDocument[] }) => {
      const res = await createCustomer(vars.payload);
      for (const scan of vars.scans) {
        try { await documentReaderApi.link(scan.documentId, 'customer', String(res.data.id)); } catch { /* non-blocking */ }
      }
      return res;
    },
    onSuccess: async (res) => {
      setNewClientError(null);
      setNewClientDrawerOpen(false);
      setNewResOpen(true);
      await qc.invalidateQueries({ queryKey: queryKeys.customers.all });
      setForm((s) => ({ ...s, customer_id: String(res.data.id) }));
    },
    onError: (e) => setNewClientError(e instanceof Error ? e.message : 'Erreur de création du client'),
  });

  const vehiclesQ = useQuery({
    queryKey: queryKeys.fleet.all,
    queryFn: async () => (await apiClient<ApiListResponse<FleetVehicleDto>>(`${endpoints.fleet.list}?per_page=500`)).data,
    enabled: hasBackend(),
    staleTime: 5 * 60_000,
  });

  const contractSettingsQ = useQuery({
    queryKey: ['settings', 'contracts'],
    queryFn: () => getSettings('contracts'),
    enabled: hasBackend(),
    staleTime: 5 * 60_000,
  });
  const cSettings = contractSettingsQ.data?.data?.settings ?? {};
  // Configuration métier → Réservations : seuil LLD (en mois) + type par
  // défaut quand les dates ne sont pas encore saisies.
  const bizSettingsQ = useQuery({
    queryKey: ['company-settings'],
    queryFn: async () => (await companySettingsApi.get()).data,
    enabled: hasBackend(),
    staleTime: 5 * 60_000,
  });
  const lldThresholdMonths = Number(bizSettingsQ.data?.reservations?.lld_threshold_months) || 3;
  const lcdMaxDays = Math.max(1, Math.round(lldThresholdMonths * 30));
  const defaultReservationType = bizSettingsQ.data?.reservations?.default_type || 'SHORT_RENTAL';

  const [form, setForm] = useState({
    customer_id: '',
    vehicle_id: '',
    vehicle_ids: [] as string[],
    reservation_type: defaultReservationType,
    desired_start_at: '',
    desired_end_at: '',
    pickup_address: '',
    delivery_address: '',
    estimated_price: '',
    daily_rate: '',
    deposit_amount: '',
    allowed_km_per_day: '',
    is_draft: false,
  });

  const [vehicleSearch, setVehicleSearch] = useState('');
  const [vehicleDropdownOpen, setVehicleDropdownOpen] = useState(false);

  const reservationDetailQ = useQuery({
    queryKey: ['reservation', selectedReservationId],
    queryFn: async () => (selectedReservationId ? opsApi.reservation(selectedReservationId) : null),
    enabled: !!selectedReservationId,
  });

  const formAvailabilityQ = useQuery({
    queryKey: ['rentalAvailability', 'form', form.vehicle_id, form.desired_start_at, form.desired_end_at],
    queryFn: async () => opsApi.rentalAvailability(form.vehicle_id, form.desired_start_at, form.desired_end_at),
    enabled: hasBackend() && !!form.vehicle_id && !!form.desired_start_at && !!form.desired_end_at,
    staleTime: 10_000,
  });

  const availCheckQ = useQuery({
    queryKey: ['rentalAvailability', 'check', availForm.vehicle_id, availForm.start_at, availForm.end_at],
    queryFn: () => opsApi.rentalAvailability(availForm.vehicle_id, availForm.start_at, availForm.end_at),
    enabled: availCheckOpen && !!availForm.vehicle_id && !!availForm.start_at && !!availForm.end_at,
    staleTime: 10_000,
  });

  const detail = reservationDetailQ.data?.reservation;
  const confirmAvailabilityQ = useQuery({
    queryKey: [
      'rentalAvailability',
      'confirm',
      selectedReservationId,
      detail?.vehicle_id,
      detail?.desired_start_at,
      detail?.desired_end_at,
    ],
    queryFn: async () =>
      opsApi.rentalAvailability(
        String(detail?.vehicle_id ?? ''),
        String(detail?.desired_start_at ?? ''),
        String(detail?.desired_end_at ?? ''),
        selectedReservationId ?? undefined
      ),
    enabled:
      hasBackend() &&
      !!selectedReservationId &&
      !!detail?.vehicle_id &&
      !!detail?.desired_start_at &&
      !!detail?.desired_end_at,
    staleTime: 10_000,
  });

  const [validateChoice, setValidateChoice] = useState<ReservationDto | null>(null);
  const [validateVehicleId, setValidateVehicleId] = useState('');
  const [validateError, setValidateError] = useState<string | null>(null);

  const validateRes = useMutation({
    mutationFn: async (vars: { id: string; vehicle_id?: string }) => opsApi.validateReservation(vars.id, vars.vehicle_id),
    onSuccess: async () => {
      await qc.invalidateQueries({ queryKey: queryKeys.reservations });
      setValidateChoice(null);
      setValidateError(null);
    },
    onError: (e: unknown) => {
      if (e instanceof ApiError && e.body && typeof e.body === 'object') {
        const body = e.body as { errors?: Record<string, string[]>; message?: string };
        const parts = Object.values(body.errors ?? {}).flat();
        setValidateError(parts.length > 0 ? parts.join(' ') : body.message ?? e.message);
        return;
      }
      setValidateError(e instanceof Error ? e.message : 'Erreur lors de la validation');
    },
  });

  const createRes = useMutation({
    mutationFn: async () => {
      const draftIds = form.is_draft && form.vehicle_ids.length > 0 ? form.vehicle_ids : null;
      const base = {
        customer_id: form.customer_id,
        reservation_type: form.reservation_type,
        desired_start_at: form.desired_start_at,
        desired_end_at: form.desired_end_at,
        pickup_address: form.pickup_address || undefined,
        delivery_address: form.delivery_address || undefined,
        estimated_price: (() => {
          const rate = parseFloat(form.daily_rate);
          const start = form.desired_start_at ? new Date(form.desired_start_at).getTime() : NaN;
          const end = form.desired_end_at ? new Date(form.desired_end_at).getTime() : NaN;
          const days = (!isNaN(start) && !isNaN(end) && end > start) ? Math.ceil((end - start) / 86_400_000) : 0;
          return (rate > 0 && days > 0) ? rate * days : undefined;
        })(),
        daily_rate: form.daily_rate ? Number(form.daily_rate) : undefined,
        deposit_amount: form.deposit_amount ? Number(form.deposit_amount) : undefined,
        allowed_km_per_day: form.allowed_km_per_day ? Number(form.allowed_km_per_day) : undefined,
        is_draft: form.is_draft,
      };
      // A single reservation is created even for multi-vehicle intentions:
      // the shortlist travels in vehicle_ids and one vehicle is chosen at
      // validation time.
      await opsApi.createReservation({
        ...base,
        vehicle_id: draftIds ? draftIds[0] : form.vehicle_id,
        ...(draftIds && draftIds.length > 1 ? { vehicle_ids: draftIds } : {}),
        // Only tag the origin when the form was opened from a website lead
        // (Demandes du site). This is the sole case where the backend is
        // allowed to carry a tarif through to the contract.
        source: convertingLeadId ? 'website_lead' : 'manual',
      });
    },
    onMutate: () => setCreateError(null),
    onSuccess: async () => {
      await qc.invalidateQueries({ queryKey: queryKeys.reservations });
      setForm((s) => ({ ...s, desired_start_at: '', desired_end_at: '' }));
      setNewResOpen(false);
      // Si la création a été ouverte depuis une « Demande du site », on marque
      // la demande comme traitée. Non-bloquant : la réservation est bien
      // créée même si cette PATCH échoue.
      if (convertingLeadId) {
        const leadId = convertingLeadId;
        setConvertingLeadId(null);
        setLeadBanner(null);
        try {
          await apiClient(`/v1/website-leads/${leadId}`, {
            method: 'PATCH',
            body: JSON.stringify({ status: 'converted' }),
          });
          await qc.invalidateQueries({ queryKey: ['website-leads'] });
        } catch { /* non-bloquant */ }
      }
    },
    onError: (e: unknown) => {
      if (e instanceof ApiError && e.body && typeof e.body === 'object') {
        const err = e.body as { errors?: { vehicle_id?: string[]; rental?: string[] } };
        const parts = [...(err.errors?.vehicle_id ?? []), ...(err.errors?.rental?.map((c) => RENTAL_REASON_LABELS[c] ?? c) ?? [])];
        setCreateError(parts.join(' ') || e.message);
        return;
      }
      setCreateError(e instanceof Error ? e.message : 'Erreur création réservation');
    },
  });

  const [missionSuccess, setMissionSuccess] = useState<string | null>(null);
  const [missionDrawerRes, setMissionDrawerRes] = useState<ReservationDto | null>(null);

  const confirmRes = useMutation({
    mutationFn: async (id: string) => opsApi.confirmReservation(id),
    onSuccess: async () => {
      await qc.invalidateQueries({ queryKey: queryKeys.reservations });
      await qc.invalidateQueries({ queryKey: ['rentalAvailability'] });
      if (selectedReservationId) await qc.invalidateQueries({ queryKey: ['reservation', selectedReservationId] });
    },
  });
  const cancelRes = useMutation({
    mutationFn: async (id: string) => opsApi.cancelReservation(id),
    onSuccess: async () => {
      await qc.invalidateQueries({ queryKey: queryKeys.reservations });
      if (selectedReservationId) await qc.invalidateQueries({ queryKey: ['reservation', selectedReservationId] });
    },
  });
  const pickupM = useMutation({
    mutationFn: async (id: string) =>
      opsApi.handoverPickup(id, {
        odometer: pickupForm.odometer ? Number(pickupForm.odometer) : undefined,
        fuel_level: pickupForm.fuel_level ? Number(pickupForm.fuel_level) : undefined,
        condition_notes: pickupForm.condition_notes || undefined,
        signature: pickupForm.signature || undefined,
        checklist: [{ key: 'keys', ok: true }],
        photos: [],
      }),
    onSuccess: async () => {
      if (selectedReservationId) await qc.invalidateQueries({ queryKey: ['reservation', selectedReservationId] });
      await qc.invalidateQueries({ queryKey: queryKeys.reservations });
    },
  });
  const returnM = useMutation({
    mutationFn: async (id: string) =>
      opsApi.handoverReturn(id, {
        odometer: returnForm.odometer ? Number(returnForm.odometer) : undefined,
        fuel_level: returnForm.fuel_level ? Number(returnForm.fuel_level) : undefined,
        condition_notes: returnForm.condition_notes || undefined,
        signature: returnForm.signature || undefined,
        checklist: [{ key: 'body', ok: true }],
        photos: [],
      }),
    onSuccess: async () => {
      if (selectedReservationId) await qc.invalidateQueries({ queryKey: ['reservation', selectedReservationId] });
      await qc.invalidateQueries({ queryKey: queryKeys.reservations });
    },
  });
  const extensionM = useMutation({
    mutationFn: async (id: string) =>
      opsApi.requestExtension(id, {
        new_end_at: extensionForm.new_end_at,
        additional_amount: extensionForm.additional_amount ? Number(extensionForm.additional_amount) : 0,
      }),
    onSuccess: async () => {
      if (selectedReservationId) await qc.invalidateQueries({ queryKey: ['reservation', selectedReservationId] });
      await qc.invalidateQueries({ queryKey: queryKeys.reservations });
      await qc.invalidateQueries({ queryKey: ['rentalAvailability'] });
    },
  });
  const damageM = useMutation({
    mutationFn: async (id: string) =>
      opsApi.damageReport(id, {
        damage_type: damageForm.damage_type,
        description: damageForm.description,
        estimated_cost: damageForm.estimated_cost ? Number(damageForm.estimated_cost) : 0,
        responsible_party: damageForm.responsible_party,
      }),
    onSuccess: async () => {
      if (selectedReservationId) await qc.invalidateQueries({ queryKey: ['reservation', selectedReservationId] });
    },
  });
  const [billingError, setBillingError] = useState<string | null>(null);
  const [billingSuccess, setBillingSuccess] = useState<string | null>(null);
  const closeBillingM = useMutation({
    mutationFn: async (id: string) => opsApi.closeBilling(id, { issue_date: billingForm.issue_date || undefined, due_date: billingForm.due_date || undefined }),
    onSuccess: async (data) => {
      setBillingError(null);
      const invNum = data?.invoice_number ?? data?.data?.invoice_number ?? '';
      setBillingSuccess(invNum ? `Facture ${invNum} générée.` : 'Clôture effectuée.');
      await qc.invalidateQueries({ queryKey: queryKeys.reservations });
      if (selectedReservationId) await qc.invalidateQueries({ queryKey: ['reservation', selectedReservationId] });
      // Close modal after short delay so user can read the success message
      setTimeout(() => {
        setSelectedReservationId(null);
        setBillingSuccess(null);
        setBillingForm({ issue_date: '', due_date: '' });
      }, 1800);
    },
    onError: (e: unknown) => {
      setBillingError(e instanceof Error ? e.message : 'Erreur lors de la clôture.');
    },
  });

  // NOTE: endpoints.customers.list returns the raw API shape (display_name /
  // customer_type / customer_code), NOT the mapped CustomerDto (name / kind).
  // Reading c.name / c.kind here produced "undefined (undefined)" in the
  // dropdown. Read the actual API fields with sensible fallbacks instead.
  const customerOptions = useMemo(
    () =>
      (customersQ.data ?? [])
        // Un client blacklisté ne peut pas prendre de nouvelle réservation :
        // on l'exclut du dropdown. Il reste visible dans la fiche clients
        // (avec un badge Blacklist) pour qu'il puisse être réhabilité.
        .filter((raw) => !((raw as unknown as { is_blacklisted?: boolean }).is_blacklisted))
        .map((raw) => {
          const c = raw as unknown as {
            id: string | number;
            display_name?: string;
            customer_code?: string;
            customer_type?: string;
            individual_profile?: {
              national_id_number?: string | null;
              passport_number?: string | null;
            };
            company_profile?: { ice?: string | null };
            // Legacy fallbacks in case the shape ever flattens.
            id_number?: string | null;
            national_id_number?: string | null;
            cin?: string | null;
            cin_passport?: string | null;
            idNumber?: string | null;
          };
          const name = c.display_name || c.customer_code || String(c.id);
          const kind = c.customer_type === 'ENTREPRISE' ? 'Entreprise' : 'Particulier';
          // CIN right next to the name — just the value. The backend nests
          // CIN under individual_profile.national_id_number (and ICE under
          // company_profile.ice for entreprises) so read there first before
          // falling back to any flattened shape.
          const cin = (
            c.individual_profile?.national_id_number
            || c.individual_profile?.passport_number
            || c.company_profile?.ice
            || c.id_number
            || c.national_id_number
            || c.cin
            || c.cin_passport
            || c.idNumber
            || ''
          ).toString().trim();
          const suffix = cin ? ` · ${cin}` : '';
          return { id: String(c.id), label: `${name}${suffix} (${kind})` };
        }),
    [customersQ.data],
  );
  const formSlotBlocked = Boolean(formAvailabilityQ.data && formAvailabilityQ.data.available === false);
  const confirmSlotBlocked = Boolean(confirmAvailabilityQ.data && confirmAvailabilityQ.data.available === false);

  const vehicleOptions = useMemo(
    () =>
      (vehiclesQ.data ?? []).map((v) => {
        // Prefer the derived flags the list endpoint computes (same source
        // the swap wizard uses) because current_* columns on the vehicles
        // table drift in production. Fall back to availability_status, then
        // raw fleet status.
        const raw = v as any;
        const hasReservation = !!(raw.hasActiveReservation
          ?? raw.has_active_reservation
          ?? raw.current_reservation_id);
        const hasContract = !!(raw.hasActiveContract
          ?? raw.has_active_contract
          ?? raw.current_contract_id);
        const availability = String(
          raw.availabilityStatus ?? raw.availability_status ?? ''
        ).toLowerCase();
        const fleetStatus = String(raw.status ?? '').toLowerCase();
        const effective = hasContract
          ? 'rented'
          : hasReservation
            ? 'reserved'
            : (availability || fleetStatus);
        const isAvailable = effective === 'available' || effective === '';
        // Backend occasionally returns 'in_use', 'repair', 'immobilized',
        // 'accident' etc. as the availability_status — map every known one
        // to French so no raw enum leaks into the chip.
        const statusFr =
            effective === 'available'                                   ? 'Disponible'
          : effective === 'rented' || effective === 'in_use'            ? 'Loué'
          : effective === 'reserved'                                    ? 'Réservé'
          : effective === 'maintenance'                                 ? 'Maintenance'
          : effective === 'in_repair' || effective === 'repair'         ? 'Réparation'
          : effective === 'blocked' || effective === 'unavailable'
            || effective === 'immobilized' || effective === 'immobilised'
            || effective === 'accident'                                 ? 'Indisponible'
          : effective === 'sold'                                        ? 'Vendu'
          : effective === 'scrapped'                                    ? 'Rebut'
          : effective === 'pending'                                     ? 'En attente'
          : (effective
              ? effective.charAt(0).toUpperCase() + effective.slice(1).replace(/_/g, ' ')
              : 'Inconnu');
        return {
          id: String(v.id),
          label: `${v.brand} ${v.model} · ${v.registration}`,
          status: fleetStatus,
          statusLabel: statusFr,
          isAvailable,
          isSubRented: (v.ownershipStatus ?? '').toLowerCase() === 'sub_rented',
        };
      }),
    [vehiclesQ.data]
  );

  // ── Pré-remplissage depuis une « Demande du site » ─────────────────────
  // La page `WebsiteLeadsPage` navigue ici avec `location.state.fromLead`.
  // On ouvre la modale « Nouvelle réservation » avec Véhicule / Début / Fin
  // / Tarif pré-remplis et on ajoute le visiteur à la table clients.
  useEffect(() => {
    const state = location.state as { fromLead?: FromLeadNavState } | null;
    const lead = state?.fromLead;
    if (!lead || leadConsumedRef.current) return;
    // On attend que clients + véhicules soient chargés pour pouvoir matcher.
    if (customersQ.isLoading || vehiclesQ.isLoading) return;
    leadConsumedRef.current = true;

    setLeadBanner(lead);
    setConvertingLeadId(lead.id);
    setNewResOpen(true);

    const startInput = isoToLocalInput(lead.pickup_at);
    const endInput = isoToLocalInput(lead.return_at);

    // 1) Véhicule : lien direct si le lead a été laissé sur une fiche
    //    précise, sinon match "best-score" sur mots de ≥3 caractères.
    //    Tarif : exception à la règle feedback-no-vehicle-tarif —
    //    AGENTS.md autorise une réservation `website_lead` à hériter du
    //    tarif/jour affiché au client sur la landing. On le reçoit déjà
    //    pré-calculé dans `lead.daily_rate`.
    let matchedVehicleId = String(lead.vehicle_id ?? '');
    if (!matchedVehicleId) {
      const hint = (lead.vehicle_label ?? '').trim();
      if (hint) {
        const words = hint
          .toLowerCase()
          .split(/\s+/)
          .filter((w) => w.length >= 3);
        let bestScore = 0;
        let best: FleetVehicleDto | null = null;
        for (const v of vehiclesQ.data ?? []) {
          const hay = `${v.brand ?? ''} ${v.model ?? ''} ${v.registration ?? ''}`.toLowerCase();
          const score = words.reduce((s, w) => s + (hay.includes(w) ? 1 : 0), 0);
          if (score > bestScore) { bestScore = score; best = v; }
        }
        if (best) {
          matchedVehicleId = String(best.id);
        }
      }
    }

    const quotedDaily = Number(lead.daily_rate ?? 0);
    setForm((s) => ({
      ...s,
      desired_start_at: startInput || s.desired_start_at,
      desired_end_at: endInput || s.desired_end_at,
      vehicle_id: matchedVehicleId || s.vehicle_id,
      daily_rate: quotedDaily > 0 ? String(quotedDaily) : s.daily_rate,
    }));

    // 2) Client : match par les 8 derniers chiffres du téléphone, sinon on
    //    crée un nouveau Particulier avec nom + téléphone + email éventuel,
    //    puis on le présélectionne dans le formulaire.
    (async () => {
      const leadDigits = digitsOf(lead.phone);
      if (leadDigits.length >= 6) {
        const tail = leadDigits.slice(-Math.min(8, leadDigits.length));
        const match = (customersQ.data ?? []).find((raw) => {
          const c = raw as unknown as { contacts?: Array<{ contact_type?: string; value?: string }> };
          return (c.contacts ?? []).some((ct) => {
            const d = digitsOf(ct.value);
            return d.length > 0 && d.endsWith(tail);
          });
        });
        if (match) {
          setForm((s) => ({ ...s, customer_id: String((match as unknown as { id: string | number }).id) }));
          // Nettoie l'état de navigation pour ne pas re-déclencher au refresh.
          nav(location.pathname, { replace: true });
          return;
        }
      }

      try {
        const { first, last } = splitFullName(lead.full_name);
        const payload: CustomerCreatePayload = {
          customer_type: 'PARTICULIER',
          source_channel: 'website_lead',
          individual_profile: { first_name: first, last_name: last },
          contacts: [
            { contact_type: 'mobile', value: lead.phone, is_primary: true },
            ...(lead.email ? [{ contact_type: 'email' as const, value: lead.email, is_primary: true }] : []),
          ],
        };
        const res = await createCustomer(payload);
        await qc.invalidateQueries({ queryKey: queryKeys.customers.all });
        setForm((s) => ({ ...s, customer_id: String(res.data.id) }));
      } catch (e) {
        setCreateError(e instanceof Error ? e.message : 'Création du client impossible — sélectionnez-le manuellement.');
      } finally {
        nav(location.pathname, { replace: true });
      }
    })();
  }, [location, customersQ.isLoading, customersQ.data, vehiclesQ.isLoading, vehiclesQ.data, nav, qc]);

  const [showArchive, setShowArchive] = useState(false);

  const rows = useMemo(() => {
    const data = (reservationsQ.data ?? []) as ReservationDto[];
    // Les réservations annulées sont déplacées dans l'onglet « Archive » :
    // on ne les affiche jamais dans la liste principale.
    const scoped = data.filter((r) => showArchive ? r.status === 'cancelled' : r.status !== 'cancelled');
    if (!q.trim()) return scoped;
    const qq = q.toLowerCase();
    return scoped.filter((r) => {
      const clientName = customerOptions.find((c) => c.id === r.customer_id)?.label ?? '';
      const vehicleName = vehicleOptions.find((v) => v.id === r.vehicle_id)?.label ?? '';
      return `${r.reservation_number} ${r.status} ${clientName} ${vehicleName}`.toLowerCase().includes(qq);
    });
  }, [reservationsQ.data, q, customerOptions, vehicleOptions, showArchive]);

  const cancelledCount = useMemo(
    () => ((reservationsQ.data ?? []) as ReservationDto[]).filter((r) => r.status === 'cancelled').length,
    [reservationsQ.data],
  );

  const selected = useMemo(() => rows.find((r) => r.id === selectedReservationId) ?? null, [rows, selectedReservationId]);
  const timelineStatus = String(detail?.status ?? selected?.status ?? '');

  const today = useMemo(() => { const d = new Date(); d.setHours(0, 0, 0, 0); return d; }, []);
  const yesterday = useMemo(() => { const d = new Date(today); d.setDate(d.getDate() - 1); return d; }, [today]);

  const urgentReservations = useMemo(() => {
    const PRE_HANDOVER = ['reserved', 'confirmed', 'pickup_scheduled'];
    return (reservationsQ.data ?? []).filter((r) => {
      if (!PRE_HANDOVER.includes(r.status)) return false;
      const start = new Date(r.desired_start_at);
      start.setHours(0, 0, 0, 0);
      return start.getTime() === today.getTime() || start.getTime() === yesterday.getTime();
    });
  }, [reservationsQ.data, today, yesterday]);

  const [dismissedIds, setDismissedIds] = useState<Set<string>>(new Set());
  const visibleUrgent = urgentReservations.filter((r) => !dismissedIds.has(r.id));

  if (!hasBackend()) {
    return (
      <div className="rounded-2xl border border-slate-200 bg-white p-6 text-sm text-slate-600">
        Backend non configuré. Renseignez <span className="font-mono">VITE_API_BASE</span> pour activer les réservations/missions.
      </div>
    );
  }

  return (
    <div className="space-y-6">

      {/* ── Urgent contract alert banner ─────────────────────────────────── */}
      {visibleUrgent.length > 0 && (
        <div className="rounded-2xl border border-amber-200 bg-amber-50 p-4 space-y-3">
          <div className="flex items-center gap-2">
            <span className="text-lg">🔔</span>
            <div>
              {(() => {
                // On precise au client s'il s'agit de departs du jour, de la
                // veille, ou d'un mix — "aujourd'hui ou hier" n'etait pas
                // assez concret quand il n'y en avait qu'un des deux cas.
                const todayDay = new Date();
                todayDay.setHours(0, 0, 0, 0);
                const todayCount = visibleUrgent.filter((r) => {
                  const s = new Date(r.desired_start_at);
                  s.setHours(0, 0, 0, 0);
                  return s.getTime() === todayDay.getTime();
                }).length;
                const yesterdayCount = visibleUrgent.length - todayCount;
                const bits: string[] = [];
                if (todayCount > 0) bits.push(
                  `${todayCount} réservation${todayCount > 1 ? 's' : ''} sans contrat — départ aujourd'hui`,
                );
                if (yesterdayCount > 0) bits.push(
                  `${yesterdayCount} réservation${yesterdayCount > 1 ? 's' : ''} sans contrat — départ hier`,
                );
                return <div className="font-black text-amber-900">{bits.join(' · ')}</div>;
              })()}
              <div className="text-xs text-amber-700">Générez le contrat avant la remise des clés.</div>
            </div>
          </div>
          <div className="space-y-2">
            {visibleUrgent.map((r) => {
              const clientLabel = customerOptions.find((c) => c.id === r.customer_id)?.label.split(' (')[0]
                ?? `CLT-${r.customer_id.slice(0, 8).toUpperCase()}`;
              const vehicleLabel = vehicleOptions.find((v) => v.id === r.vehicle_id)?.label
                ?? `VHL-${r.vehicle_id.slice(0, 8).toUpperCase()}`;
              const startDate = new Date(r.desired_start_at);
              const isToday = startDate.toDateString() === new Date().toDateString();
              return (
                <div
                  key={r.id}
                  className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-200 bg-white px-4 py-3"
                >
                  <div className="flex items-center gap-3 min-w-0">
                    <span className={`shrink-0 rounded-full px-2 py-0.5 text-[10px] font-black uppercase ${isToday ? 'bg-rose-100 text-rose-700' : 'bg-amber-100 text-amber-700'}`}>
                      {isToday ? "Aujourd'hui" : 'Hier'}
                    </span>
                    <div className="min-w-0">
                      <div className="text-xs font-black text-slate-700 truncate">{r.reservation_number}</div>
                      <div className="text-xs text-slate-500 truncate">{clientLabel} · {vehicleLabel}</div>
                    </div>
                  </div>
                  <div className="flex items-center gap-2 shrink-0">
                    <button
                      type="button"
                      onClick={() => nav(`/reservations/${r.id}`)}
                      className="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                    >
                      Voir détail
                    </button>
                    <Link
                      to={`/contracts/new?from_reservation=${r.id}`}
                      className="rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-black text-white hover:bg-amber-700"
                    >
                      📄 Générer contrat
                    </Link>
                    <button
                      type="button"
                      onClick={() => setDismissedIds((s) => new Set([...s, r.id]))}
                      className="rounded-lg p-1.5 text-amber-400 hover:text-amber-700 hover:bg-amber-100"
                      title="Ignorer"
                    >
                      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" className="h-3.5 w-3.5">
                        <path strokeLinecap="round" strokeLinejoin="round" d="M6 18L18 6M6 6l12 12" />
                      </svg>
                    </button>
                  </div>
                </div>
              );
            })}
          </div>
        </div>
      )}

      {/* Filtre + actions sur la même ligne : le champ prend la place à
          gauche, les deux boutons restent alignés à droite. */}
      <SearchFilterBar placeholder="Filtrer réservations…" value={q} onChange={setQ}>
        <button
          type="button"
          className="inline-flex items-center gap-2 rounded-2xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-black text-slate-700 shadow-sm hover:bg-slate-50"
          title="Exporter la liste filtrée au format Excel"
          onClick={() =>
            exportApi.reservations({
              status: showArchive ? 'cancelled' : undefined,
            })
          }
        >
          Exporter Excel
        </button>
        <button
          type="button"
          className="inline-flex items-center gap-2 rounded-2xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-black text-slate-700 shadow-sm hover:bg-slate-50"
          onClick={() => setAvailCheckOpen(true)}
        >
          Vérifier disponibilité
        </button>
        <button
          type="button"
          className="inline-flex items-center gap-2 rounded-2xl bg-indigo-600 px-4 py-2.5 text-sm font-black text-white shadow-lg shadow-indigo-100 hover:bg-indigo-700"
          onClick={() => setNewResOpen(true)}
        >
          + Nouvelle réservation
        </button>
      </SearchFilterBar>

      {/* Onglets : actives · archive (annulées) */}
      <div className="flex gap-1 border-b border-slate-200">
        <button
          type="button"
          onClick={() => setShowArchive(false)}
          className={`px-4 py-2.5 text-sm font-black transition border-b-2 ${
            !showArchive ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-500 hover:text-slate-800'
          }`}
        >
          Réservations
        </button>
        <button
          type="button"
          onClick={() => setShowArchive(true)}
          className={`px-4 py-2.5 text-sm font-black transition border-b-2 ${
            showArchive ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-500 hover:text-slate-800'
          }`}
        >
          Archive
          {cancelledCount > 0 && (
            <span className="ml-2 rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-bold text-slate-600">
              {cancelledCount}
            </span>
          )}
        </button>
      </div>

      <div className="rounded-2xl border border-slate-100 bg-white shadow-sm overflow-hidden">
        <div className="divide-y divide-slate-100">
          {rows.map((r) => (
            <div
              key={r.id}
              className="p-5 flex flex-col gap-3 md:flex-row md:items-center md:justify-between cursor-pointer hover:bg-slate-50 transition-colors"
              onClick={() => nav(`/reservations/${r.id}`)}
            >
              <div>
                <div className="text-xs font-black text-slate-400 uppercase tracking-widest">{r.reservation_number}</div>
                <div className="mt-1 text-sm font-bold text-slate-900">
                  {customerOptions.find((c) => c.id === r.customer_id)?.label.split(' (')[0]
                    ?? <span className="font-mono text-xs">CLT-{r.customer_id.slice(0, 8).toUpperCase()}</span>}
                  <span className="mx-1.5 text-slate-300">·</span>
                  {(() => {
                    const candidates = (r as ReservationDto).candidate_vehicle_ids ?? [];
                    if (r.status === 'draft' && candidates.length > 1) {
                      return candidates
                        .map((vid: string) => vehicleOptions.find((v) => v.id === String(vid))?.label ?? `VHL-${String(vid).slice(0, 8).toUpperCase()}`)
                        .join('  /  ');
                    }
                    return vehicleOptions.find((v) => v.id === r.vehicle_id)?.label
                      ?? <span className="font-mono text-xs">VHL-{r.vehicle_id.slice(0, 8).toUpperCase()}</span>;
                  })()}
                </div>
                <div className="mt-1 text-xs text-slate-500">
                  {new Date(r.desired_start_at).toLocaleString('fr-MA')} → {new Date(r.desired_end_at).toLocaleString('fr-MA')}
                </div>
              </div>
              <div className="flex items-center gap-3">
                {r.status === 'draft' ? (
                  <span className="inline-flex items-center gap-1 rounded-full border-2 border-dashed border-amber-300 bg-amber-50 px-3 py-1 text-[11px] font-black text-amber-700">
                    ⏳ Intention · Non validée
                  </span>
                ) : (
                  <StatusBadge
                    label={reservationDisplayStatus(r).label}
                    tone={reservationDisplayStatus(r).tone}
                  />
                )}
                {r.status === 'draft' && (
                  <button
                    className="rounded-2xl bg-emerald-600 px-4 py-2 text-xs font-black text-white hover:bg-emerald-700 transition-colors disabled:opacity-50"
                    disabled={validateRes.isPending}
                    onClick={(e) => {
                      e.stopPropagation();
                      const candidates = (r as ReservationDto).candidate_vehicle_ids ?? [];
                      if (candidates.length > 1) {
                        setValidateError(null);
                        setValidateVehicleId(String(r.vehicle_id));
                        setValidateChoice(r as ReservationDto);
                      } else {
                        validateRes.mutate({ id: r.id });
                      }
                    }}
                  >
                    ✓ Valider
                  </button>
                )}
                <button
                  className="whitespace-nowrap shrink-0 rounded-2xl bg-indigo-600 px-4 py-2 text-xs font-black text-white hover:bg-indigo-700 transition-colors"
                  onClick={(e) => { e.stopPropagation(); nav(`/reservations/${r.id}`); }}
                >
                  Détail →
                </button>
                {!['cancelled', 'closed', 'draft'].includes(r.status) && !r.has_contract && (
                  <Link
                    to={`/contracts/new?from_reservation=${r.id}`}
                    className="whitespace-nowrap shrink-0 rounded-2xl bg-amber-600 px-4 py-2 text-xs font-black text-white hover:bg-amber-700 transition-colors"
                    onClick={(e) => e.stopPropagation()}
                  >
                    Générer contrat
                  </Link>
                )}
                {r.status !== 'draft' && (
                  <button
                    className="whitespace-nowrap shrink-0 rounded-2xl bg-slate-900 px-4 py-2 text-xs font-black text-white"
                    onClick={(e) => { e.stopPropagation(); setMissionDrawerRes(r as ReservationDto); }}
                  >
                    Créer mission
                  </button>
                )}
              </div>
            </div>
          ))}
          {rows.length === 0 && (
            <div className="p-10 text-center text-sm text-slate-500">
              {showArchive ? 'Aucune réservation annulée.' : 'Aucune réservation.'}
            </div>
          )}
        </div>
        {missionSuccess && (
          <div className="mt-2 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 font-semibold">
            {missionSuccess}
          </div>
        )}
      </div>

      <MissionCreationDrawer
        open={!!missionDrawerRes}
        onClose={() => setMissionDrawerRes(null)}
        reservation={missionDrawerRes}
        customers={(customersQ.data ?? []) as CustomerDto[]}
        vehicles={(vehiclesQ.data ?? []) as FleetVehicleDto[]}
        branches={(branchesQ.data?.data ?? []) as any[]}
        onSuccess={() => { setMissionSuccess('Mission créée avec succès.'); setTimeout(() => setMissionSuccess(null), 4000); }}
      />

      <ReservationCalendar
        reservations={(reservationsQ.data ?? []) as ReservationDto[]}
        vehicles={vehicleOptions}
        customers={customerOptions}
        onCreateAt={(startISO, endISO) => {
          setForm((s) => ({ ...s, desired_start_at: startISO, desired_end_at: endISO }));
          setNewResOpen(true);
        }}
        onSelect={(id) => nav(`/reservations/${id}`)}
      />

      {/* Nouvelle réservation modal */}
      <Modal open={newResOpen} title="Nouvelle réservation" onClose={() => { setNewResOpen(false); setLeadBanner(null); setConvertingLeadId(null); }} widthClass="max-w-2xl">
        <div className="space-y-4">
          {leadBanner && (
            <div className="rounded-xl border border-indigo-200 bg-indigo-50 px-4 py-3 text-sm">
              <div className="text-[10px] font-black uppercase tracking-widest text-indigo-700">
                Demande du site
              </div>
              <div className="mt-1 font-black text-slate-900">{leadBanner.full_name}</div>
              <div className="mt-0.5 flex flex-wrap gap-x-3 gap-y-0.5 text-xs text-slate-600">
                <a className="font-bold text-indigo-700" href={`tel:${leadBanner.phone}`}>{leadBanner.phone}</a>
                {leadBanner.email && <a className="text-slate-500" href={`mailto:${leadBanner.email}`}>{leadBanner.email}</a>}
                {leadBanner.vehicle_label && <span className="text-slate-500">Souhait : {leadBanner.vehicle_label}</span>}
              </div>
              <div className="mt-1.5 text-[11px] text-indigo-900/80">
                Client ajouté à la fiche clients. Vérifiez le véhicule et les dates pré-remplis, puis créez la réservation — la demande sera marquée « traitée ».
              </div>
            </div>
          )}
          <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
            <div>
              <label className="mb-1 flex min-h-[28px] items-center justify-between text-xs font-bold text-slate-500">
                <span>Client</span>
                <button
                  type="button"
                  onClick={() => { setNewClientError(null); setNewResOpen(false); setNewClientDrawerOpen(true); }}
                  className="rounded-lg bg-indigo-600 px-2.5 py-1 text-[10px] font-black text-white hover:bg-indigo-700"
                >
                  + Nouveau
                </button>
              </label>
              <select className="w-full rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm font-semibold" value={form.customer_id} onChange={(e) => {
                if (e.target.value === '__new__') { setNewClientError(null); setNewResOpen(false); setNewClientDrawerOpen(true); e.target.value = form.customer_id; return; }
                setForm((s) => ({ ...s, customer_id: e.target.value }));
              }}>
                <option value="">Client…</option>
                {customerOptions.map((c) => (
                  <option key={c.id} value={c.id}>{c.label}</option>
                ))}
                <option value="__new__">+ Nouveau client</option>
              </select>
            </div>
            <div className="relative">
              <label className="mb-1 flex min-h-[28px] items-center text-xs font-bold text-slate-500">
                Véhicule{form.is_draft ? 's (plusieurs possibles)' : ''}
              </label>
              {form.is_draft && form.vehicle_ids.length > 0 && (
                <div className="mb-2 flex flex-wrap gap-1.5">
                  {form.vehicle_ids.map((vid) => {
                    const vl = vehicleOptions.find((v) => v.id === vid)?.label ?? vid;
                    return (
                      <span key={vid} className="inline-flex items-center gap-1 rounded-full bg-indigo-100 border border-indigo-200 px-2.5 py-1 text-xs font-bold text-indigo-800">
                        {vl}
                        <button type="button" className="ml-0.5 text-indigo-400 hover:text-indigo-700" onClick={() => setForm((s) => ({ ...s, vehicle_ids: s.vehicle_ids.filter((x) => x !== vid), vehicle_id: s.vehicle_ids.filter((x) => x !== vid)[0] ?? '' }))}>&times;</button>
                      </span>
                    );
                  })}
                </div>
              )}
              <input
                className="w-full rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm font-semibold"
                placeholder="Rechercher marque, modèle ou immatriculation…"
                value={vehicleSearch || (!form.is_draft && form.vehicle_id ? (vehicleOptions.find((v) => v.id === form.vehicle_id)?.label ?? '') : '')}
                onChange={(e) => {
                  setVehicleSearch(e.target.value);
                  setVehicleDropdownOpen(true);
                  if (!e.target.value && !form.is_draft) setForm((s) => ({ ...s, vehicle_id: '' }));
                }}
                onFocus={() => setVehicleDropdownOpen(true)}
                onBlur={() => setTimeout(() => setVehicleDropdownOpen(false), 200)}
              />
              {!form.is_draft && form.vehicle_id && (
                <button className="absolute right-3 top-[34px] text-slate-400 hover:text-slate-600 text-sm" onClick={() => { setForm((s) => ({ ...s, vehicle_id: '' })); setVehicleSearch(''); }}>&times;</button>
              )}
              {vehicleDropdownOpen && (
                <div
                  className="absolute z-20 mt-1 max-h-60 w-full overflow-y-auto rounded-xl border border-slate-200 bg-white shadow-lg"
                  // Keep the input focused while interacting with the list:
                  // otherwise its onBlur unmounts the options mid-click and
                  // selections are lost (especially in multi-select mode).
                  onMouseDown={(e) => e.preventDefault()}
                >
                  {vehicleOptions
                    .filter((v) => !vehicleSearch || v.label.toLowerCase().includes(vehicleSearch.toLowerCase()))
                    .map((v) => {
                      const selected = form.is_draft ? form.vehicle_ids.includes(v.id) : form.vehicle_id === v.id;
                      // Unavailable vehicles stay listed so the agent can
                      // SEE why they can't pick a specific car, but the
                      // button is disabled and dimmed and shows the real
                      // reason (Loué / Réservé / Maintenance / …).
                      const chipTone = v.isAvailable
                        ? 'bg-emerald-100 text-emerald-700 border-emerald-200'
                        : 'bg-rose-100 text-rose-700 border-rose-200';
                      return (
                        <button
                          key={v.id}
                          type="button"
                          disabled={!v.isAvailable}
                          title={!v.isAvailable ? `Véhicule indisponible : ${v.statusLabel}` : undefined}
                          className={`flex w-full items-center gap-2 px-4 py-2.5 text-left text-sm ${
                            !v.isAvailable
                              ? 'cursor-not-allowed opacity-55'
                              : selected ? 'bg-indigo-50 font-bold hover:bg-indigo-50' : 'hover:bg-slate-50'
                          }`}
                          onClick={() => {
                            // Picking a vehicle must NOT pull a tarif off its
                            // fleet record — the price is landing-page only
                            // (see feedback-no-vehicle-tarif memory). The
                            // agent types the daily rate manually.
                            if (form.is_draft) {
                              setForm((s) => {
                                const ids = s.vehicle_ids.includes(v.id) ? s.vehicle_ids.filter((x) => x !== v.id) : [...s.vehicle_ids, v.id];
                                return { ...s, vehicle_ids: ids, vehicle_id: ids[0] ?? '' };
                              });
                              setVehicleSearch('');
                            } else {
                              setForm((s) => ({ ...s, vehicle_id: v.id }));
                              setVehicleSearch('');
                              setVehicleDropdownOpen(false);
                            }
                          }}
                        >
                          {form.is_draft && <span className={`inline-flex h-4 w-4 items-center justify-center rounded border text-[10px] ${selected ? 'border-indigo-500 bg-indigo-500 text-white' : 'border-slate-300'}`}>{selected ? '✓' : ''}</span>}
                          <span className="flex-1 truncate">{v.label}</span>
                          {v.isSubRented && <span className="rounded-full bg-amber-100 border border-amber-300 px-2 py-0.5 text-[10px] font-black text-amber-700">SL</span>}
                          <span className={`rounded-full border px-2 py-0.5 text-[10px] font-black uppercase tracking-wide ${chipTone}`}>
                            {v.statusLabel}
                          </span>
                        </button>
                      );
                    })}
                  {vehicleOptions.filter((v) => !vehicleSearch || v.label.toLowerCase().includes(vehicleSearch.toLowerCase())).length === 0 && (
                    <div className="px-4 py-3 text-xs text-slate-400">Aucun véhicule trouvé</div>
                  )}
                </div>
              )}
            </div>
            <div>
              <label className="mb-1 block text-xs font-bold text-slate-500">Début</label>
              <input className="w-full rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm font-semibold" type="datetime-local" value={form.desired_start_at} onChange={(e) => setForm((s) => ({ ...s, desired_start_at: e.target.value }))} />
            </div>
            <div>
              <label className="mb-1 block text-xs font-bold text-slate-500">Fin</label>
              <input className="w-full rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm font-semibold" type="datetime-local" value={form.desired_end_at} onChange={(e) => setForm((s) => ({ ...s, desired_end_at: e.target.value }))} />
            </div>
            {(() => {
              const s0 = form.desired_start_at ? new Date(form.desired_start_at).getTime() : NaN;
              const e0 = form.desired_end_at ? new Date(form.desired_end_at).getTime() : NaN;
              const days = (!isNaN(s0) && !isNaN(e0) && e0 > s0) ? Math.ceil((e0 - s0) / 86_400_000) : 0;
              const autoType = days > lcdMaxDays ? 'LONG_RENTAL' : 'SHORT_RENTAL';
              const label = autoType === 'LONG_RENTAL' ? 'Location longue durée (LLD)' : 'Location courte durée (LCD)';
              if (days > 0 && form.reservation_type !== autoType) {
                setTimeout(() => setForm((p) => ({ ...p, reservation_type: autoType })), 0);
              }
              return (
                <div>
                  <label className="mb-1 block text-xs font-bold text-slate-500">Type de réservation</label>
                  <div className="w-full rounded-2xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm font-semibold text-slate-600">
                    {days > 0 ? `${label} — ${(() => { const m = Math.floor(days / 30); const d = days % 30; if (m === 0) return `${days} jour${days > 1 ? 's' : ''}`; return `${m} mois${d > 0 ? ` et ${d} jour${d > 1 ? 's' : ''}` : ''}`; })()}` : 'Sélectionnez les dates'}
                  </div>
                </div>
              );
            })()}
            <div>
              <label className="mb-1 block text-xs font-bold text-slate-500">Adresse pickup (optionnel)</label>
              <input className="w-full rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm font-semibold" placeholder="Adresse pickup" value={form.pickup_address} onChange={(e) => setForm((s) => ({ ...s, pickup_address: e.target.value }))} />
            </div>
            <div>
              <label className="mb-1 block text-xs font-bold text-slate-500">Adresse livraison (optionnel)</label>
              <input className="w-full rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm font-semibold" placeholder="Adresse livraison" value={form.delivery_address} onChange={(e) => setForm((s) => ({ ...s, delivery_address: e.target.value }))} />
            </div>
            <div>
              <label className="mb-1 block text-xs font-bold text-slate-500">Tarif / jour (MAD)</label>
              <input className="w-full rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm font-semibold" placeholder="Tarif / jour" value={form.daily_rate} onChange={(e) => setForm((s) => ({ ...s, daily_rate: e.target.value }))} />
            </div>
            {(() => {
              const rate = parseFloat(form.daily_rate);
              const start = form.desired_start_at ? new Date(form.desired_start_at).getTime() : NaN;
              const end = form.desired_end_at ? new Date(form.desired_end_at).getTime() : NaN;
              const days = (!isNaN(start) && !isNaN(end) && end > start) ? Math.ceil((end - start) / 86_400_000) : 0;
              const est = (rate > 0 && days > 0) ? (rate * days) : 0;
              return est > 0 ? (
                <div className="rounded-2xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm font-semibold text-slate-600">
                  Prix estimé : {est.toLocaleString('fr-MA')} MAD ({days} jour{days > 1 ? 's' : ''} × {rate.toLocaleString('fr-MA')} MAD)
                </div>
              ) : null;
            })()}
          </div>
          {!form.is_draft && formAvailabilityQ.isFetching && form.vehicle_id && form.desired_start_at && form.desired_end_at && (
            <div className="text-xs font-semibold text-slate-500">Vérification disponibilité…</div>
          )}
          {!form.is_draft && formSlotBlocked && formAvailabilityQ.data && (
            <div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
              <span className="font-black">Créneau indisponible.</span> {formatRentalConflict(formAvailabilityQ.data)}
            </div>
          )}
          {!form.is_draft && formAvailabilityQ.data?.available && form.vehicle_id && form.desired_start_at && form.desired_end_at && (
            <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-bold text-emerald-800">Créneau disponible pour ce véhicule.</div>
          )}
          {/* Draft / Confirmed toggle */}
          <div className="rounded-xl border border-slate-200 bg-slate-50 p-3">
            <div className="flex items-center gap-3">
              <label className="flex items-center gap-2 cursor-pointer">
                <input
                  type="radio"
                  name="res_mode"
                  checked={!form.is_draft}
                  onChange={() => setForm((s) => ({ ...s, is_draft: false, vehicle_id: s.vehicle_ids[0] ?? s.vehicle_id, vehicle_ids: [] }))}
                  className="accent-indigo-600"
                />
                <div>
                  <div className="text-xs font-black text-slate-800">Réservation confirmée</div>
                  <div className="text-[10px] text-slate-500">1 véhicule bloqué · créneau réservé</div>
                </div>
              </label>
              <label className="flex items-center gap-2 cursor-pointer">
                <input
                  type="radio"
                  name="res_mode"
                  checked={form.is_draft}
                  onChange={() => setForm((s) => ({ ...s, is_draft: true, vehicle_ids: s.vehicle_id ? [s.vehicle_id] : [] }))}
                  className="accent-amber-600"
                />
                <div>
                  <div className="text-xs font-black text-slate-800">Intention (brouillon)</div>
                  <div className="text-[10px] text-slate-500">Plusieurs véhicules possibles · non bloqués</div>
                </div>
              </label>
            </div>
          </div>
          {createError && <div className="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">{createError}</div>}
          <div className="flex justify-end gap-2 pt-2">
            <button type="button" className="rounded-2xl border border-slate-200 px-4 py-2.5 text-sm font-black text-slate-600 hover:bg-slate-50" onClick={() => { setNewResOpen(false); setLeadBanner(null); setConvertingLeadId(null); }}>Annuler</button>
            <button
              type="button"
              className={`inline-flex items-center justify-center rounded-2xl px-5 py-2.5 text-sm font-black text-white shadow-lg disabled:opacity-50 ${form.is_draft ? 'bg-amber-600 shadow-amber-100 hover:bg-amber-700' : 'bg-indigo-600 shadow-indigo-100 hover:bg-indigo-700'}`}
              disabled={!form.customer_id || !(form.is_draft ? form.vehicle_ids.length > 0 : form.vehicle_id) || !form.desired_start_at || !form.desired_end_at || createRes.isPending || (!form.is_draft && formSlotBlocked)}
              onClick={() => createRes.mutate()}
            >
              {createRes.isPending ? 'Création…' : form.is_draft ? `Créer intention${form.vehicle_ids.length > 1 ? ` (${form.vehicle_ids.length} véhicules)` : ''}` : 'Créer réservation'}
            </button>
          </div>
        </div>
      </Modal>

      {/* Choix du véhicule pour valider une intention multi-véhicules */}
      <Modal
        open={!!validateChoice}
        title="Valider l'intention — choisir le véhicule"
        onClose={() => { setValidateChoice(null); setValidateError(null); }}
        widthClass="max-w-md"
      >
        {validateChoice && (
          <div className="space-y-4">
            <p className="text-sm text-slate-600">
              Cette intention comporte plusieurs véhicules présélectionnés. Choisissez le véhicule définitif :
              les autres seront libérés.
            </p>
            <div className="space-y-2">
              {(validateChoice.candidate_vehicle_ids ?? []).map((vid) => {
                const label = vehicleOptions.find((v) => v.id === String(vid))?.label ?? `VHL-${String(vid).slice(0, 8).toUpperCase()}`;
                const checked = validateVehicleId === String(vid);
                return (
                  <label
                    key={String(vid)}
                    className={`flex items-center gap-3 rounded-xl border px-4 py-3 cursor-pointer transition-colors ${checked ? 'border-emerald-400 bg-emerald-50' : 'border-slate-200 hover:bg-slate-50'}`}
                  >
                    <input
                      type="radio"
                      name="validate_vehicle"
                      className="accent-emerald-600"
                      checked={checked}
                      onChange={() => setValidateVehicleId(String(vid))}
                    />
                    <span className="text-sm font-semibold text-slate-800">{label}</span>
                  </label>
                );
              })}
            </div>
            {validateError && (
              <div className="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">{validateError}</div>
            )}
            <div className="flex justify-end gap-2 pt-1">
              <button
                type="button"
                className="rounded-2xl border border-slate-200 px-4 py-2.5 text-sm font-black text-slate-600 hover:bg-slate-50"
                onClick={() => { setValidateChoice(null); setValidateError(null); }}
              >
                Annuler
              </button>
              <button
                type="button"
                className="rounded-2xl bg-emerald-600 px-5 py-2.5 text-sm font-black text-white hover:bg-emerald-700 disabled:opacity-50"
                disabled={!validateVehicleId || validateRes.isPending}
                onClick={() => validateRes.mutate({ id: validateChoice.id, vehicle_id: validateVehicleId })}
              >
                {validateRes.isPending ? 'Validation…' : '✓ Valider avec ce véhicule'}
              </button>
            </div>
          </div>
        )}
      </Modal>

      {/* Vérifications de disponibilité modal */}
      <Modal open={availCheckOpen} title="Vérifications de disponibilité" onClose={() => setAvailCheckOpen(false)} widthClass="max-w-lg">
        <div className="space-y-4">
          <p className="text-sm text-slate-500">Sélectionnez un véhicule et une plage de dates pour vérifier la disponibilité en temps réel.</p>
          <select className="w-full rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm font-semibold" value={availForm.vehicle_id} onChange={(e) => setAvailForm((s) => ({ ...s, vehicle_id: e.target.value }))}>
            <option value="">Véhicule…</option>
            {vehicleOptions.map((v) => (
              <option key={v.id} value={v.id}>{v.label}</option>
            ))}
          </select>
          <div className="grid grid-cols-2 gap-3">
            <div>
              <label className="mb-1 block text-xs font-bold text-slate-500">Début</label>
              <input className="w-full rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm font-semibold" type="datetime-local" value={availForm.start_at} onChange={(e) => setAvailForm((s) => ({ ...s, start_at: e.target.value }))} />
            </div>
            <div>
              <label className="mb-1 block text-xs font-bold text-slate-500">Fin</label>
              <input className="w-full rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm font-semibold" type="datetime-local" value={availForm.end_at} onChange={(e) => setAvailForm((s) => ({ ...s, end_at: e.target.value }))} />
            </div>
          </div>
          {availCheckQ.isFetching && (
            <div className="text-xs font-semibold text-slate-500">Vérification en cours…</div>
          )}
          {availCheckQ.data?.available === true && (
            <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-4 text-sm">
              <div className="font-black text-emerald-800">✓ Véhicule disponible</div>
              <div className="mt-1 text-emerald-700">Ce véhicule est libre sur la période sélectionnée.</div>
            </div>
          )}
          {availCheckQ.data?.available === false && (
            <div className="rounded-xl border border-rose-200 bg-rose-50 px-4 py-4 text-sm">
              <div className="font-black text-rose-800">✗ Véhicule indisponible</div>
              <div className="mt-1 text-rose-700">{formatRentalConflict(availCheckQ.data)}</div>
            </div>
          )}
          {availCheckQ.data && availCheckQ.data.available && (
            <div className="flex justify-end">
              <button
                type="button"
                className="rounded-2xl bg-indigo-600 px-5 py-2.5 text-sm font-black text-white hover:bg-indigo-700"
                onClick={() => {
                  setForm((s) => ({ ...s, vehicle_id: availForm.vehicle_id, desired_start_at: availForm.start_at, desired_end_at: availForm.end_at }));
                  setAvailCheckOpen(false);
                  setNewResOpen(true);
                }}
              >
                Créer une réservation sur ce créneau →
              </button>
            </div>
          )}
        </div>
      </Modal>

      {/* ── Détail réservation popup ── */}
      <Modal
        open={!!selectedReservationId}
        title={selected?.reservation_number ?? 'Détail réservation'}
        onClose={() => { setSelectedReservationId(null); setBillingError(null); setBillingSuccess(null); }}
        widthClass="max-w-2xl"
      >
        {reservationDetailQ.isLoading ? (
          <div className="py-8 text-center text-sm text-slate-500">Chargement…</div>
        ) : selectedReservationId ? (
          <div className="space-y-5">

            {/* Summary row */}
            <div className="rounded-xl bg-slate-50 px-4 py-3 text-sm">
              <div className="font-bold text-slate-900">
                {customerOptions.find((c) => c.id === selected?.customer_id)?.label.split(' (')[0] ?? '—'}
                <span className="mx-2 text-slate-300">·</span>
                {vehicleOptions.find((v) => v.id === selected?.vehicle_id)?.label ?? '—'}
              </div>
              <div className="mt-1 text-xs text-slate-500">
                {selected ? `${new Date(selected.desired_start_at).toLocaleString('fr-MA')} → ${new Date(selected.desired_end_at).toLocaleString('fr-MA')}` : '—'}
              </div>
            </div>

            {/* Status timeline */}
            <div>
              <div className="mb-2 text-[10px] font-black uppercase tracking-widest text-slate-400">Statut</div>
              <div className="flex flex-wrap gap-2">
                {FLOW.map((step) => (
                  <span key={step} className={`rounded-full px-3 py-1 text-[11px] font-bold ${step === timelineStatus ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-500'}`}>
                    {STATUS_FR[step] ?? step}
                  </span>
                ))}
              </div>
            </div>

            {/* Availability notices */}
            {confirmAvailabilityQ.isFetching && <div className="text-xs font-semibold text-slate-500">Vérification disponibilité…</div>}
            {confirmSlotBlocked && confirmAvailabilityQ.data && (
              <div className="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-xs text-rose-800">
                <span className="font-black">Confirmation bloquée.</span> {formatRentalConflict(confirmAvailabilityQ.data)}
              </div>
            )}
            {confirmAvailabilityQ.data?.available && detail?.status === 'reserved' && (
              <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-bold text-emerald-800">Véhicule disponible sur la période.</div>
            )}

            {/* ── Generate contract alert when start date is today ── */}
            {(() => {
              if (!selected) return null;
              const startD = new Date(selected.desired_start_at);
              startD.setHours(0, 0, 0, 0);
              const nowD = new Date();
              nowD.setHours(0, 0, 0, 0);
              const isStartToday = startD.getTime() === nowD.getTime();
              const isStartPast  = startD.getTime() < nowD.getTime();
              const PRE_CONTRACT = ['reserved', 'confirmed', 'pickup_scheduled', 'draft'];
              const needsContract = PRE_CONTRACT.includes(selected.status);
              if (!needsContract || (!isStartToday && !isStartPast)) return null;
              const clientLabel = customerOptions.find((c) => c.id === selected.customer_id)?.label.split(' (')[0] ?? '—';
              const vehicleLabel = vehicleOptions.find((v) => v.id === selected.vehicle_id)?.label ?? '—';
              const price = selected.estimated_price ? `${Number(selected.estimated_price).toLocaleString('fr-MA')} MAD` : '—';
              return (
                <div className="rounded-xl border-2 border-amber-300 bg-amber-50 p-4 space-y-3">
                  <div className="flex items-start gap-3">
                    <span className="text-2xl">⚠️</span>
                    <div>
                      <div className="text-sm font-black text-amber-900">
                        {isStartToday ? 'Départ prévu aujourd\'hui' : 'Départ dépassé'} — contrat requis
                      </div>
                      <div className="mt-1 text-xs text-amber-700">
                        Un contrat doit être généré avant la remise des clés. Toutes les informations de la réservation seront pré-remplies automatiquement.
                      </div>
                    </div>
                  </div>
                  <div className="grid grid-cols-2 gap-x-4 gap-y-1 text-xs rounded-lg bg-white/60 px-3 py-2">
                    <div><span className="font-bold text-slate-500">Client :</span> <span className="font-semibold text-slate-800">{clientLabel}</span></div>
                    <div><span className="font-bold text-slate-500">Véhicule :</span> <span className="font-semibold text-slate-800">{vehicleLabel}</span></div>
                    <div><span className="font-bold text-slate-500">Début :</span> <span className="font-semibold text-slate-800">{new Date(selected.desired_start_at).toLocaleDateString('fr-MA')}</span></div>
                    <div><span className="font-bold text-slate-500">Fin :</span> <span className="font-semibold text-slate-800">{new Date(selected.desired_end_at).toLocaleDateString('fr-MA')}</span></div>
                    <div><span className="font-bold text-slate-500">Prix estimé :</span> <span className="font-semibold text-slate-800">{price}</span></div>
                    <div><span className="font-bold text-slate-500">N° résa :</span> <span className="font-semibold text-slate-800">{selected.reservation_number}</span></div>
                  </div>
                  <Link
                    to={`/contracts/new?from_reservation=${selected.id}`}
                    className="inline-flex items-center gap-2 rounded-xl bg-amber-600 px-5 py-2.5 text-sm font-black text-white shadow-md hover:bg-amber-700 transition-colors"
                  >
                    📄 Générer le contrat maintenant
                  </Link>
                </div>
              );
            })()}

            {/* Primary actions */}
            <div>
              <div className="mb-2 text-[10px] font-black uppercase tracking-widest text-slate-400">Actions</div>
              <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                <button className="rounded-xl bg-indigo-600 px-3 py-2.5 text-xs font-black text-white disabled:opacity-50 hover:bg-indigo-700 transition-colors"
                  onClick={() => selectedReservationId && confirmRes.mutate(selectedReservationId)}
                  disabled={confirmRes.isPending || confirmSlotBlocked}>
                  ✓ Confirmer
                </button>
                <button className="rounded-xl bg-slate-700 px-3 py-2.5 text-xs font-black text-white disabled:opacity-50 hover:bg-slate-800 transition-colors"
                  onClick={() => cancelRes.mutate(selectedReservationId)} disabled={cancelRes.isPending}>
                  ✕ Annuler
                </button>
                <button className="rounded-xl bg-emerald-600 px-3 py-2.5 text-xs font-black text-white disabled:opacity-50 hover:bg-emerald-700 transition-colors"
                  onClick={() => pickupM.mutate(selectedReservationId)} disabled={pickupM.isPending}>
                  ↑ Remise
                </button>
                <button className="rounded-xl bg-cyan-600 px-3 py-2.5 text-xs font-black text-white disabled:opacity-50 hover:bg-cyan-700 transition-colors"
                  onClick={() => returnM.mutate(selectedReservationId)} disabled={returnM.isPending}>
                  ↓ Retour
                </button>
              </div>
              {/* Always-visible Generate Contract button */}
              {selected && !['cancelled', 'closed'].includes(selected.status) && (
                <Link
                  to={`/contracts/new?from_reservation=${selected.id}`}
                  className="mt-2 inline-flex items-center gap-2 rounded-xl border-2 border-amber-200 bg-amber-50 px-4 py-2.5 text-xs font-black text-amber-800 hover:bg-amber-100 transition-colors"
                >
                  📄 Générer contrat depuis cette réservation
                </Link>
              )}
            </div>

            {/* Pickup / Return forms */}
            <div>
              <div className="mb-2 text-[10px] font-black uppercase tracking-widest text-slate-400">Handover pickup</div>
              <div className="grid grid-cols-2 gap-2">
                <input className="rounded-xl border border-slate-200 px-3 py-2 text-xs" placeholder="Km départ" value={pickupForm.odometer} onChange={(e) => setPickupForm((s) => ({ ...s, odometer: e.target.value }))} />
                <input className="rounded-xl border border-slate-200 px-3 py-2 text-xs" placeholder="Carburant %" value={pickupForm.fuel_level} onChange={(e) => setPickupForm((s) => ({ ...s, fuel_level: e.target.value }))} />
                <input className="col-span-2 rounded-xl border border-slate-200 px-3 py-2 text-xs" placeholder="Observations / signature" value={pickupForm.condition_notes} onChange={(e) => setPickupForm((s) => ({ ...s, condition_notes: e.target.value }))} />
              </div>
            </div>
            <div>
              <div className="mb-2 text-[10px] font-black uppercase tracking-widest text-slate-400">Handover retour</div>
              <div className="grid grid-cols-2 gap-2">
                <input className="rounded-xl border border-slate-200 px-3 py-2 text-xs" placeholder="Km retour" value={returnForm.odometer} onChange={(e) => setReturnForm((s) => ({ ...s, odometer: e.target.value }))} />
                <input className="rounded-xl border border-slate-200 px-3 py-2 text-xs" placeholder="Carburant %" value={returnForm.fuel_level} onChange={(e) => setReturnForm((s) => ({ ...s, fuel_level: e.target.value }))} />
                <input className="col-span-2 rounded-xl border border-slate-200 px-3 py-2 text-xs" placeholder="Observations / signature" value={returnForm.condition_notes} onChange={(e) => setReturnForm((s) => ({ ...s, condition_notes: e.target.value }))} />
              </div>
            </div>

            {/* Extension */}
            <div>
              <div className="mb-2 text-[10px] font-black uppercase tracking-widest text-slate-400">Prolongation</div>
              <div className="grid grid-cols-2 gap-2">
                <input className="rounded-xl border border-slate-200 px-3 py-2 text-xs" type="datetime-local" value={extensionForm.new_end_at} onChange={(e) => setExtensionForm((s) => ({ ...s, new_end_at: e.target.value }))} />
                <input className="rounded-xl border border-slate-200 px-3 py-2 text-xs" placeholder="Montant additionnel" value={extensionForm.additional_amount} onChange={(e) => setExtensionForm((s) => ({ ...s, additional_amount: e.target.value }))} />
                <button className="rounded-xl bg-amber-600 px-3 py-2 text-xs font-black text-white disabled:opacity-50 hover:bg-amber-700 transition-colors"
                  onClick={() => extensionM.mutate(selectedReservationId)} disabled={extensionM.isPending || !extensionForm.new_end_at}>
                  Appliquer prolongation
                </button>
              </div>
            </div>

            {/* Damage report */}
            <div>
              <div className="mb-2 text-[10px] font-black uppercase tracking-widest text-slate-400">Rapport de dommages</div>
              <div className="grid grid-cols-2 gap-2">
                <input className="rounded-xl border border-slate-200 px-3 py-2 text-xs" placeholder="Type de dommage" value={damageForm.damage_type} onChange={(e) => setDamageForm((s) => ({ ...s, damage_type: e.target.value }))} />
                <input className="rounded-xl border border-slate-200 px-3 py-2 text-xs" placeholder="Partie responsable" value={damageForm.responsible_party} onChange={(e) => setDamageForm((s) => ({ ...s, responsible_party: e.target.value }))} />
                <input className="col-span-2 rounded-xl border border-slate-200 px-3 py-2 text-xs" placeholder="Description" value={damageForm.description} onChange={(e) => setDamageForm((s) => ({ ...s, description: e.target.value }))} />
                <input className="rounded-xl border border-slate-200 px-3 py-2 text-xs" placeholder="Coût estimé (MAD)" value={damageForm.estimated_cost} onChange={(e) => setDamageForm((s) => ({ ...s, estimated_cost: e.target.value }))} />
                <button className="rounded-xl bg-rose-600 px-3 py-2 text-xs font-black text-white disabled:opacity-50 hover:bg-rose-700 transition-colors"
                  onClick={() => damageM.mutate(selectedReservationId)} disabled={damageM.isPending}>
                  Enregistrer dommage
                </button>
              </div>
            </div>

            {/* Close billing */}
            <div>
              <div className="mb-2 text-[10px] font-black uppercase tracking-widest text-slate-400">Clôture & facturation</div>
              {billingSuccess ? (
                <div className="flex items-center gap-2 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-700">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" className="h-4 w-4 shrink-0">
                    <path strokeLinecap="round" strokeLinejoin="round" d="M5 13l4 4L19 7" />
                  </svg>
                  {billingSuccess}
                </div>
              ) : (
                <div className="grid grid-cols-2 gap-2">
                  <div>
                    <label className="mb-1 block text-[11px] font-semibold text-slate-500">Date émission</label>
                    <DateField className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs" value={billingForm.issue_date} onChange={(v) => { setBillingError(null); setBillingForm((s) => ({ ...s, issue_date: v })); }} />
                  </div>
                  <div>
                    <label className="mb-1 block text-[11px] font-semibold text-slate-500">Date échéance</label>
                    <DateField className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs" value={billingForm.due_date} onChange={(v) => { setBillingError(null); setBillingForm((s) => ({ ...s, due_date: v })); }} />
                  </div>
                  {billingError && (
                    <div className="col-span-2 rounded-xl border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">
                      {billingError}
                    </div>
                  )}
                  <button
                    className="col-span-2 rounded-xl bg-violet-700 px-3 py-2 text-xs font-black text-white disabled:opacity-50 hover:bg-violet-800 transition-colors flex items-center justify-center gap-2"
                    onClick={() => {
                      if (!selectedReservationId) return;
                      setBillingError(null);
                      closeBillingM.mutate(selectedReservationId);
                    }}
                    disabled={closeBillingM.isPending || !selectedReservationId}
                  >
                    {closeBillingM.isPending ? (
                      <>
                        <svg className="h-3 w-3 animate-spin" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5">
                          <path strokeLinecap="round" d="M12 2v4M12 18v4M4.93 4.93l2.83 2.83M16.24 16.24l2.83 2.83M2 12h4M18 12h4M4.93 19.07l2.83-2.83M16.24 7.76l2.83-2.83" />
                        </svg>
                        Clôture en cours…
                      </>
                    ) : 'Clôturer & générer facture'}
                  </button>
                </div>
              )}
            </div>

            {/* Summary counts */}
            <div className="flex gap-4 text-xs text-slate-400 border-t border-slate-100 pt-3">
              <span>Handovers : <strong className="text-slate-600">{(reservationDetailQ.data?.handover_reports ?? []).length}</strong></span>
              <span>Prolongations : <strong className="text-slate-600">{(reservationDetailQ.data?.extensions ?? []).length}</strong></span>
              <span>Dommages : <strong className="text-slate-600">{(reservationDetailQ.data?.damage_reports ?? []).length}</strong></span>
            </div>
          </div>
        ) : null}
      </Modal>

      {/* New client drawer */}
      <DrawerPanel
        open={newClientDrawerOpen}
        title="Nouveau client"
        onClose={() => { setNewClientDrawerOpen(false); setNewResOpen(true); }}
        widthClass="max-w-2xl"
      >
        <CustomerForm
          mode="create"
          error={newClientError}
          submitting={createCustomerMut.isPending}
          branches={branchesQ.data?.data ?? []}
          onCancel={() => { setNewClientDrawerOpen(false); setNewResOpen(true); }}
          onSubmit={(payload, scans) => {
            setNewClientError(null);
            createCustomerMut.mutate({ payload, scans });
          }}
        />
      </DrawerPanel>
    </div>
  );
};

