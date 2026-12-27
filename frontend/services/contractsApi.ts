import { apiClient, endpoints, getApiBase } from '@/services/apiClient';
import type { ContractDto } from '@/services/dtos';

/** Montant du contrat : `baseAmount` est l'alias historique de `amountMad`. */
type ContractWritePayload = Partial<ContractDto> & { type: string; clientId: number | string; baseAmount?: number | null };

type ApiListResponse<T> = { data: T[]; meta?: unknown; links?: unknown };

export type ContractListFilters = {
  type?: string;
  status?: string;
  customer_id?: string;
  vehicle_id?: string;
  reservation_id?: string;
};

export type ContractDetailResponse = {
  contract: ContractDto;
  history: Array<{
    id: string;
    action: string;
    from_status?: string | null;
    to_status?: string | null;
    note?: string | null;
    actor_id?: string | null;
    at: string;
  }>;
};

function hasBackend(): boolean {
  return !!getApiBase();
}

export const contractsApi = {
  async list(filters?: ContractListFilters): Promise<ContractDto[]> {
    if (!hasBackend()) {
      throw new Error('Backend API is required for contracts.');
    }
    const qs = new URLSearchParams();
    if (filters?.type) qs.set('type', filters.type);
    if (filters?.status) qs.set('status', filters.status);
    if (filters?.customer_id) qs.set('customer_id', filters.customer_id);
    if (filters?.vehicle_id) qs.set('vehicle_id', filters.vehicle_id);
    if (filters?.reservation_id) qs.set('reservation_id', filters.reservation_id);
    const path = `${endpoints.contracts.list}${qs.toString() ? `?${qs.toString()}` : ''}`;
    const res = await apiClient<ApiListResponse<ContractDto>>(path);
    return res.data;
  },

  async create(payload: ContractWritePayload): Promise<ContractDto> {
    if (!hasBackend()) {
      throw new Error('Backend required for contract creation (set VITE_API_BASE).');
    }
    const body: Record<string, unknown> = {
      contract_type: payload.type,
      customer_id: String(payload.clientId),
      vehicle_id: payload.vehicleId ? String(payload.vehicleId) : null,
      reservation_id: (payload as any).reservationId ?? null,
      start_date: payload.startDate ?? null,
      end_date: payload.endDate ?? null,
      duration_months: (payload as any).durationMonths ?? null,
      currency_code: 'MAD',
      base_amount: payload.amountMad ?? payload.baseAmount ?? null,
      monthly_payment: (payload as any).monthlyPayment ?? null,
      allowed_km: (payload as any).allowedKm ?? null,
      excess_km_rate: (payload as any).excessKmRate ?? null,
      deposit_amount: (payload as any).depositAmount ?? null,
      deposit_method: (payload as any).depositMethod ?? undefined,
      deposit_check_number: (payload as any).depositCheckNumber ?? undefined,
      deposit_check_bank: (payload as any).depositCheckBank ?? undefined,
      deposit_check_date: (payload as any).depositCheckDate ?? undefined,
      notes: (payload as any).notes ?? null,
      assistance_ref: (payload as any).assistanceRef ?? null,
      payment_method: (payload as any).paymentMethod ?? null,
      payment_terms: (payload as any).paymentTerms ?? null,
      bank_reference: (payload as any).bankReference ?? null,
      cheque_number: (payload as any).chequeNumber ?? null,
      expected_payment_day: (payload as any).expectedPaymentDay ?? null,
      payment_entries: (payload as any).paymentEntries ?? [],
    };
    if ((payload as any).status) body.status = (payload as any).status;
    const res = await apiClient<{ data: ContractDto }>(endpoints.contracts.list, {
      method: 'POST',
      body: JSON.stringify(body),
    });
    return res.data;
  },

  async get(id: number | string): Promise<ContractDetailResponse> {
    if (!hasBackend()) {
      throw new Error('Backend API is required for contract details.');
    }
    const res = await apiClient<{ data: ContractDetailResponse }>(endpoints.contracts.one(id));
    return res.data;
  },

  async approve(id: number | string, note?: string): Promise<ContractDto> {
    const res = await apiClient<{ data: ContractDto }>(endpoints.contracts.approve(id), {
      method: 'POST',
      body: JSON.stringify({ note }),
    });
    return res.data;
  },

  async activate(id: number | string, note?: string): Promise<ContractDto> {
    const res = await apiClient<{ data: ContractDto }>(endpoints.contracts.activate(id), {
      method: 'POST',
      body: JSON.stringify({ note }),
    });
    return res.data;
  },

  async terminate(id: number | string, reason: string, note?: string): Promise<ContractDto> {
    const res = await apiClient<{ data: ContractDto }>(endpoints.contracts.terminate(id), {
      method: 'POST',
      body: JSON.stringify({ reason, note }),
    });
    return res.data;
  },

  /**
   * Prolongation en 1 clic : +N jours sur un contrat actif / approuvé.
   * Côté backend : re-vérifie la disponibilité du véhicule, décale
   * end_date et incrémente base_amount du prorata.
   */
  async extend(
    id: number | string,
    extraDays: number,
    notes?: string,
  ): Promise<{
    contract: ContractDto;
    extension: { id: string; old_end_at: string; new_end_at: string; additional_amount: number };
    delta: number;
    daily_rate: number;
  }> {
    const res = await apiClient<{
      data: {
        contract: ContractDto;
        extension: { id: string; old_end_at: string; new_end_at: string; additional_amount: number };
        delta: number;
        daily_rate: number;
      };
      meta?: { message?: string };
    }>(`/v1/contracts/${id}/extend`, {
      method: 'POST',
      body: JSON.stringify({ extra_days: extraDays, notes }),
    });
    return res.data;
  },

  async update(id: number | string, payload: ContractWritePayload): Promise<ContractDto> {
    if (!hasBackend()) {
      throw new Error('Backend required for contract update (set VITE_API_BASE).');
    }
    const body = {
      contract_type: payload.type,
      customer_id: String(payload.clientId),
      vehicle_id: payload.vehicleId ? String(payload.vehicleId) : null,
      start_date: payload.startDate ?? null,
      end_date: payload.endDate ?? null,
      duration_months: (payload as any).durationMonths ?? null,
      currency_code: 'MAD',
      base_amount: payload.amountMad ?? payload.baseAmount ?? null,
      monthly_payment: (payload as any).monthlyPayment ?? null,
      allowed_km: (payload as any).allowedKm ?? null,
      excess_km_rate: (payload as any).excessKmRate ?? null,
      deposit_amount: (payload as any).depositAmount ?? null,
      notes: (payload as any).notes ?? null,
      assistance_ref: (payload as any).assistanceRef ?? null,
      payment_method: (payload as any).paymentMethod ?? null,
      payment_terms: (payload as any).paymentTerms ?? null,
      bank_reference: (payload as any).bankReference ?? null,
      cheque_number: (payload as any).chequeNumber ?? null,
      expected_payment_day: (payload as any).expectedPaymentDay ?? null,
    };
    const res = await apiClient<{ data: ContractDto }>(endpoints.contracts.one(id), {
      method: 'PUT',
      body: JSON.stringify(body),
    });
    return res.data;
  },

  async changeStatus(id: number | string, status: string): Promise<ContractDto> {
    const res = await apiClient<{ data: ContractDto }>(endpoints.contracts.one(id), {
      method: 'PUT',
      body: JSON.stringify({ status }),
    });
    return res.data;
  },

  async destroy(id: number | string): Promise<void> {
    await apiClient(endpoints.contracts.one(id), { method: 'DELETE' });
  },

  async installments(id: number | string): Promise<unknown[]> {
    const res = await apiClient<{ data: unknown[] }>(endpoints.contracts.installments(id));
    return res.data;
  },

  async generateSchedule(
    id: number | string,
    input: { start_date?: string; months?: number; monthly_amount?: number; tax_rate?: number },
  ): Promise<{ installments: unknown[] }> {
    const res = await apiClient<{ data: { installments: unknown[] } }>(endpoints.contracts.generateSchedule(id), {
      method: 'POST',
      body: JSON.stringify(input),
    });
    return res.data;
  },
};

