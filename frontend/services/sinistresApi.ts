import { apiClient, getApiBase } from '@/services/apiClient';

/** Backend enums (English) — the UI maps them via modules/sinistres/sinistreLabels.ts. */
export type SinistreStatus =
  | 'declared'
  | 'documented'
  | 'quoted'
  | 'under_repair'
  | 'repaired'
  | 'invoiced_insurer'
  | 'closed';
export type SinistrePdfLayout = 'declaration' | 'summary';
export type SinistreSeverity = 'minor' | 'major' | 'total_loss';
export type ResponsibleParty = 'client' | 'third_party' | 'company' | 'insurance';
export type InsurerDecision = 'pending' | 'approved' | 'rejected' | 'partial';
export type SinistreDocType =
  | 'photo'
  | 'amicable_report'
  | 'police_report'
  | 'expert_report'
  | 'repair_quote'
  | 'repair_invoice'
  | 'insurer_decision'
  | 'other';

export interface SinistreDocumentDto {
  id: string;
  document_ref: string;
  type: SinistreDocType;
  filename: string;
  mimeType: string | null;
  sizeBytes: number | null;
  capturedAt: string | null;
  latitude: number | null;
  longitude: number | null;
}

export interface SinistreHistoryDto {
  id: string;
  fromStatus: SinistreStatus | null;
  toStatus: SinistreStatus;
  at: string | null;
  actor: string | null;
  note: string | null;
}

export interface SinistreDto {
  id: string;
  vehicleId: string;
  vehicleRegistration: string | null;
  driverUserId: string | null;
  driverName: string | null;
  contractId: string | null;
  accidentDate: string;
  location: string | null;
  description: string | null;
  severity: SinistreSeverity;
  responsibleParty: ResponsibleParty | null;
  policeReportNumber: string | null;
  insuranceClaimNumber: string | null;
  estimatedDamageCost: number | null;
  finalCost: number | null;
  status: SinistreStatus;
  thirdPartyName: string | null;
  thirdPartyCin: string | null;
  thirdPartyInsurer: string | null;
  thirdPartyPolicyNumber: string | null;
  thirdPartyLicensePlate: string | null;
  declaredToInsurerAt: string | null;
  expertAppointedAt: string | null;
  expertReportReceivedAt: string | null;
  insurerDecision: InsurerDecision | null;
  deductibleWithheldMad: number;
  reimbursementReceivedMad: number;
  contractualDeductibleMad: number | null;
  locationLat: number | null;
  locationLng: number | null;
  documents: SinistreDocumentDto[];
  createdAt: string;
  /** Detail endpoint only. */
  history?: SinistreHistoryDto[];
  insurancePolicy?: {
    id: string;
    insurerName: string | null;
    policyNumber: string | null;
    contractualDeductibleMad: number;
    endDate: string | null;
  } | null;
}

export interface SinistreFinanceSummary {
  estimated: number;
  final: number;
  deductibleWithheld: number;
  reimbursementReceived: number;
  thirdPartyRecoveryPaid: number;
  thirdPartyRecoveryPaidHt: number;
  netCost: number;
  openBalance: number;
  cautionHeld: number;
  cautionWithheld: number;
  cautionAvailable: number;
}

export interface SinistreListFilters {
  status?: SinistreStatus | '';
  severity?: SinistreSeverity | '';
  vehicle_id?: string;
  customer_id?: string;
  contract_id?: string;
  from?: string;
  to?: string;
  per_page?: number;
  page?: number;
}

export interface SinistreListMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
  /** Count per status for the same filters, ignoring the status filter. */
  status_counts: Partial<Record<SinistreStatus, number>>;
}

/** Payload of POST /v1/vehicles/{vehicle}/accidents (snake_case, as validated by the backend). */
export interface SinistreCreatePayload {
  accident_date: string;
  severity: SinistreSeverity;
  location?: string | null;
  description?: string | null;
  responsible_party?: ResponsibleParty | null;
  contract_id?: string | null;
  police_report_number?: string | null;
  insurance_claim_number?: string | null;
  estimated_damage_cost?: number | null;
  third_party_name?: string | null;
  third_party_cin?: string | null;
  third_party_insurer?: string | null;
  third_party_policy_number?: string | null;
  third_party_license_plate?: string | null;
}

export type SinistreUpdatePayload = Partial<Omit<SinistreCreatePayload, 'contract_id'>> & {
  final_cost?: number | null;
  declared_to_insurer_at?: string | null;
  expert_appointed_at?: string | null;
  expert_report_received_at?: string | null;
  insurer_decision?: InsurerDecision;
};

type PaymentRef = { id: string; paymentNumber: string; amount: number; paymentDate: string | null };

const qs = (params: Record<string, string | number | undefined | null>) => {
  const q = new URLSearchParams();
  Object.entries(params).forEach(([k, v]) => {
    if (v !== undefined && v !== null && v !== '') q.set(k, String(v));
  });
  const s = q.toString();
  return s ? `?${s}` : '';
};

const json = (method: string, body: unknown): RequestInit => ({ method, body: JSON.stringify(body) });

export const sinistresApi = {
  list: (filters: SinistreListFilters = {}) =>
    apiClient<{ data: SinistreDto[]; meta: SinistreListMeta }>(`/v1/accidents${qs({ ...filters })}`),

  get: (id: string) => apiClient<{ data: SinistreDto }>(`/v1/accidents/${id}`),

  create: (vehicleId: string, payload: SinistreCreatePayload) =>
    apiClient<{ data: SinistreDto }>(`/v1/vehicles/${vehicleId}/accidents`, json('POST', payload)),

  update: (id: string, payload: SinistreUpdatePayload) =>
    apiClient<{ data: SinistreDto }>(`/v1/accidents/${id}`, json('PATCH', payload)),

  transition: (
    id: string,
    body: { to_status: Exclude<SinistreStatus, 'declared'>; note?: string; final_cost?: number; insurance_claim_number?: string },
  ) => apiClient<{ data: SinistreDto }>(`/v1/accidents/${id}/transition`, json('POST', body)),

  uploadDocument: (id: string, file: File, type: SinistreDocType) => {
    const fd = new FormData();
    fd.append('file', file);
    fd.append('type', type);
    return apiClient<{ data: SinistreDocumentDto }>(`/v1/accidents/${id}/documents`, { method: 'POST', body: fd });
  },

  uploadPhotos: (id: string, files: File[]) => {
    const fd = new FormData();
    files.slice(0, 10).forEach((f) => fd.append('files[]', f));
    return apiClient<{ data: SinistreDocumentDto[] }>(`/v1/accidents/${id}/photos`, { method: 'POST', body: fd });
  },

  deleteDocument: (id: string, docId: string) =>
    apiClient<{ data: { deleted: boolean } }>(`/v1/accidents/${id}/documents/${docId}`, { method: 'DELETE' }),

  financeSummary: (id: string) =>
    apiClient<{ data: SinistreFinanceSummary }>(`/v1/accidents/${id}/finance-summary`),

  withholdDeductible: (id: string, body: { amount_mad: number; note?: string; payment_id?: string }) =>
    apiClient<{ data: { payment: PaymentRef; summary: SinistreFinanceSummary } }>(
      `/v1/accidents/${id}/deductible-withholding`,
      json('POST', body),
    ),

  recordReimbursement: (
    id: string,
    body: { amount_mad: number; received_on: string; payment_method: string; reference?: string; note?: string },
  ) =>
    apiClient<{ data: { payment: PaymentRef; summary: SinistreFinanceSummary } }>(
      `/v1/accidents/${id}/insurer-reimbursement`,
      json('POST', body),
    ),

  recordThirdPartyRecovery: (
    id: string,
    body: { amount_mad: number; received_on: string; payment_method: string; reference?: string; note?: string },
  ) =>
    apiClient<{ data: { payment: PaymentRef; summary: SinistreFinanceSummary } }>(
      `/v1/accidents/${id}/third-party-recovery`,
      json('POST', body),
    ),

  generateRecoveryInvoice: (id: string, body: { tax_rate?: number; due_date?: string } = {}) =>
    apiClient<{
      data: {
        invoice: { id: string; invoiceNumber: string; totalAmount: number; issueDate: string | null; dueDate: string | null; status: string };
        summary: SinistreFinanceSummary;
      };
    }>(`/v1/accidents/${id}/third-party-invoice`, json('POST', body)),

  /**
   * GET /v1/accidents/{id}/pdf — generates the declaration (insurer) or the
   * internal summary PDF, archives it server-side and downloads it.
   */
  async downloadPdf(id: string, layout: SinistrePdfLayout = 'declaration'): Promise<void> {
    const raw = localStorage.getItem('df_session');
    const token = raw ? (JSON.parse(raw) as { token?: string }).token : undefined;
    const res = await fetch(`${getApiBase()}/v1/accidents/${id}/pdf?layout=${layout}`, {
      headers: { Accept: 'application/pdf', ...(token ? { Authorization: `Bearer ${token}` } : {}) },
    });
    if (!res.ok) throw new Error(`Génération du PDF impossible (${res.status})`);
    const blob = await res.blob();
    const disposition = res.headers.get('Content-Disposition') ?? '';
    const match = /filename="?([^";]+)"?/i.exec(disposition);
    const filename = match?.[1] ?? `${layout === 'summary' ? 'dossier' : 'declaration'}-sinistre-${id}.pdf`;
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    // Laisse le navigateur valider le blob avant de le libérer.
    setTimeout(() => URL.revokeObjectURL(url), 60_000);
  },

  /** Opens an accident document (photo, PV, devis…) through the authenticated document center. */
  async openDocument(doc: SinistreDocumentDto): Promise<void> {
    const raw = localStorage.getItem('df_session');
    const token = raw ? (JSON.parse(raw) as { token?: string }).token : undefined;
    const res = await fetch(`${getApiBase()}/v1/documents/${doc.document_ref}/download`, {
      headers: { Accept: '*/*', ...(token ? { Authorization: `Bearer ${token}` } : {}) },
    });
    if (!res.ok) throw new Error(`Ouverture impossible (${res.status})`);
    const blob = await res.blob();
    const url = URL.createObjectURL(blob);
    window.open(url, '_blank', 'noopener');
    setTimeout(() => URL.revokeObjectURL(url), 60_000);
  },
};

/* ── Rapports (spec §4.4) ───────────────────────────────────────────── */

export interface SinistreMoneyTotals {
  estimated: number;
  final: number;
  deductible: number;
  reimbursement: number;
  recovery_ht: number;
  net_cost: number;
}

export interface SinistreReportRow extends SinistreMoneyTotals {
  id: string | number;
  reference: string;
  accident_date: string | null;
  registration: string | null;
  model: string | null;
  contract_number: string | null;
  customer: string | null;
  location: string | null;
  severity: SinistreSeverity;
  responsible_party: ResponsibleParty | null;
  status: SinistreStatus;
  insurance_claim_number: string | null;
}

export interface SinistreMonthlyReport {
  period: { from: string; to: string; label: string };
  rows: SinistreReportRow[];
  totals: SinistreMoneyTotals & { count: number };
  by_status: Partial<Record<SinistreStatus, number>>;
  by_severity: Partial<Record<SinistreSeverity, number>>;
}

export interface SinistreVehicleReportRow extends SinistreMoneyTotals {
  vehicle_id: string;
  registration: string | null;
  model: string | null;
  count: number;
  major_count: number;
  last_date: string | null;
}

export interface SinistreDriverReportRow extends SinistreMoneyTotals {
  driver_name: string;
  driver_id_number: string | null;
  source: string;
  count: number;
  client_responsible_count: number;
  last_date: string | null;
}

export interface SinistreGroupedReport<Row> {
  rows: Row[];
  totals: SinistreMoneyTotals & { count: number };
  period: { from: string; to: string };
}

const periodQs = (from: string, to: string) => qs({ from: from || undefined, to: to || undefined });

export const sinistreReportsApi = {
  monthly: (month: string) =>
    apiClient<{ data: SinistreMonthlyReport }>(`/v1/reports/sinistres/monthly${qs({ month })}`),
  byVehicle: (from: string, to: string) =>
    apiClient<{ data: SinistreGroupedReport<SinistreVehicleReportRow> }>(`/v1/reports/sinistres/by-vehicle${periodQs(from, to)}`),
  byDriver: (from: string, to: string) =>
    apiClient<{ data: SinistreGroupedReport<SinistreDriverReportRow> }>(`/v1/reports/sinistres/by-driver${periodQs(from, to)}`),
};
