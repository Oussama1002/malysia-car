import { apiClient, endpoints, getApiBase } from '@/services/apiClient';

type ApiListResponse<T> = { data: T[]; meta?: unknown; links?: unknown };

function hasBackend(): boolean {
  return !!getApiBase();
}

export type ReservationDto = {
  id: string;
  reservation_number: string;
  customer_id: string;
  vehicle_id: string;
  reservation_type: string;
  status: string;
  desired_start_at: string;
  desired_end_at: string;
  pickup_address?: string | null;
  delivery_address?: string | null;
  estimated_price?: number | null;
  contract_id?: string | null;
  /** Vrai quand un contrat non annulé existe pour cette réservation. */
  has_contract?: boolean;
  /** Intention multi-véhicules : véhicules présélectionnés (brouillon). */
  candidate_vehicle_ids?: string[] | null;
  source?: 'website_lead' | 'manual' | string | null;
  created_at: string;
};

export type RentalAvailabilityDto = {
  available: boolean;
  reasons: string[];
  primary_code?: string | null;
  messages?: Record<string, string>;
};

export type MissionDto = {
  id: string;
  title?: string; // frontend convenience
  status: string;
  mission_type: string;
  scheduled_start_at?: string | null;
  scheduled_end_at?: string | null;
  actual_start_at?: string | null;
  actual_end_at?: string | null;
  reservation_id?: string | null;
  vehicle_id?: string | null;
  assigned_user_id?: string | null;
  origin_address?: string | null;
  destination_address?: string | null;
  notes?: string | null;
};

export const opsApi = {
  async missions(): Promise<any[]> {
    if (!hasBackend()) throw new Error('Backend API is required for missions.');
    const res = await apiClient<ApiListResponse<MissionDto>>(endpoints.missions.list);
    return res.data.map((m) => ({
      id: m.id,
      title: m.title ?? `${m.mission_type} #${m.id.slice(0, 6)}`,
      status: m.status === 'planned' ? 'PENDING' : m.status === 'in_progress' ? 'IN_PROGRESS' : m.status === 'completed' ? 'DONE' : 'PENDING',
      scheduledAt: m.scheduled_start_at ?? new Date().toISOString(),
      clientName: m.reservation_id ? `Reservation ${m.reservation_id.slice(0, 6)}` : 'Client',
      address: m.destination_address ?? m.origin_address ?? '',
    }));
  },

  async reservations(): Promise<ReservationDto[] | any[]> {
    if (!hasBackend()) throw new Error('Backend API is required for reservations.');
    const res = await apiClient<ApiListResponse<ReservationDto>>(endpoints.reservations.list);
    return res.data;
  },

  async reservation(id: string): Promise<any> {
    const res = await apiClient<{ data: any }>(endpoints.reservations.one(id));
    return res.data;
  },

  async createReservation(input: {
    customer_id: string;
    vehicle_id: string;
    vehicle_ids?: string[];
    reservation_type: string;
    desired_start_at: string;
    desired_end_at: string;
    pickup_address?: string;
    delivery_address?: string;
    estimated_price?: number;
    daily_rate?: number;
    deposit_amount?: number;
    allowed_km_per_day?: number;
    is_draft?: boolean;
    /** 'website_lead' when converted from a public landing-page lead;
     *  only this origin lets the backend carry a tarif forward. */
    source?: 'website_lead' | 'manual';
  }): Promise<ReservationDto> {
    const res = await apiClient<{ data: ReservationDto }>(endpoints.reservations.create, { method: 'POST', body: JSON.stringify(input) });
    return res.data;
  },

  async createMission(reservationId: string, input: { mission_type: string; priority?: 'low' | 'normal' | 'high' | 'urgent' | string; assigned_user_id?: string | null; scheduled_start_at?: string; scheduled_end_at?: string; origin_address?: string; destination_address?: string; pickup_address?: string; dropoff_address?: string; estimated_duration_minutes?: number; client_id?: string; contract_id?: string; client_instructions?: string; status?: 'planned' | 'assigned'; notes?: string; create_return_mission?: boolean; return_assigned_user_id?: string | null; return_scheduled_at?: string; return_notes?: string }): Promise<MissionDto> {
    const res = await apiClient<{ data: MissionDto }>(endpoints.reservations.createMission(reservationId), { method: 'POST', body: JSON.stringify(input) });
    return res.data;
  },

  async agentAvailability(agentId: string, scheduledAt: string, excludeReservationId?: string): Promise<{ agent_id: string; date: string; conflicts: { id: string; mission_type: string; status: string; scheduled_start_at: string; reservation?: { id: string; reservation_number: string } }[]; available: boolean }> {
    const res = await apiClient<{ data: { agent_id: string; date: string; conflicts: { id: string; mission_type: string; status: string; scheduled_start_at: string; reservation?: { id: string; reservation_number: string } }[]; available: boolean } }>(endpoints.reservations.agentAvailability, { method: 'POST', body: JSON.stringify({ agent_id: agentId, scheduled_at: scheduledAt, exclude_reservation_id: excludeReservationId }) });
    return res.data;
  },

  async rentalAvailability(
    vehicleId: string,
    startAt: string,
    endAt: string,
    ignoreReservationId?: string,
    ignoreContractId?: string
  ): Promise<RentalAvailabilityDto> {
    const params = new URLSearchParams({
      vehicle_id: vehicleId,
      start_at: startAt,
      end_at: endAt,
      ...(ignoreReservationId ? { ignore_reservation_id: ignoreReservationId } : {}),
      ...(ignoreContractId ? { ignore_contract_id: ignoreContractId } : {}),
    });
    const res = await apiClient<{ data: RentalAvailabilityDto }>(`${endpoints.rentals.availability}?${params.toString()}`);
    return res.data;
  },

  async confirmReservation(id: string): Promise<ReservationDto> {
    const res = await apiClient<{ data: ReservationDto }>(endpoints.reservations.confirm(id), { method: 'POST', body: JSON.stringify({}) });
    return res.data;
  },

  /** `vehicleId` : véhicule définitif choisi parmi les candidats présélectionnés. */
  async validateReservation(id: string, vehicleId?: string): Promise<ReservationDto> {
    const res = await apiClient<{ data: ReservationDto }>(endpoints.reservations.validate(id), {
      method: 'POST',
      body: JSON.stringify(vehicleId ? { vehicle_id: vehicleId } : {}),
    });
    return res.data;
  },

  async cancelReservation(id: string, reason?: string): Promise<ReservationDto> {
    const res = await apiClient<{ data: ReservationDto }>(endpoints.reservations.cancel(id), {
      method: 'POST',
      body: JSON.stringify(reason ? { reason } : {}),
    });
    return res.data;
  },

  async changeReservationStatus(id: string, status: string): Promise<ReservationDto> {
    const res = await apiClient<{ data: ReservationDto }>(endpoints.reservations.changeStatus(id), { method: 'POST', body: JSON.stringify({ status }) });
    return res.data;
  },

  async deleteReservation(id: string): Promise<void> {
    await apiClient(endpoints.reservations.one(id), { method: 'DELETE' });
  },

  async handoverPickup(id: string, payload: Record<string, unknown>): Promise<any> {
    const res = await apiClient<{ data: any }>(endpoints.reservations.handoverPickup(id), { method: 'POST', body: JSON.stringify(payload) });
    return res.data;
  },

  /* ── Franchise d'assurance — garantie, jamais un encaissement ── */

  async deposits(reservationId: string): Promise<any[]> {
    const res = await apiClient<{ data: any[] }>(`/v1/reservations/${reservationId}/deposits`);
    return res.data ?? [];
  },

  async createDeposit(reservationId: string, payload: Record<string, unknown>): Promise<any> {
    const res = await apiClient<{ data: any }>(`/v1/reservations/${reservationId}/deposits`, {
      method: 'POST',
      body: JSON.stringify(payload),
    });
    return res.data;
  },

  async releaseDeposit(depositId: string, notes?: string): Promise<any> {
    const res = await apiClient<{ data: any }>(`/v1/deposits/${depositId}/release`, {
      method: 'POST',
      body: JSON.stringify({ notes }),
    });
    return res.data;
  },

  async retainDeposit(depositId: string, notes: string): Promise<any> {
    const res = await apiClient<{ data: any }>(`/v1/deposits/${depositId}/retain`, {
      method: 'POST',
      body: JSON.stringify({ notes }),
    });
    return res.data;
  },

  async requestExtension(id: string, payload: Record<string, unknown>): Promise<any> {
    const res = await apiClient<{ data: any }>(endpoints.reservations.requestExtension(id), { method: 'POST', body: JSON.stringify(payload) });
    return res.data;
  },

  async handoverReturn(id: string, payload: Record<string, unknown>): Promise<any> {
    const res = await apiClient<{ data: any }>(endpoints.reservations.handoverReturn(id), { method: 'POST', body: JSON.stringify(payload) });
    return res.data;
  },

  async damageReport(id: string, payload: Record<string, unknown>): Promise<any> {
    const res = await apiClient<{ data: any }>(endpoints.reservations.damageReport(id), { method: 'POST', body: JSON.stringify(payload) });
    return res.data;
  },

  async closeBilling(id: string, payload?: Record<string, unknown>): Promise<any> {
    const res = await apiClient<{ data: any }>(endpoints.reservations.closeBilling(id), { method: 'POST', body: JSON.stringify(payload ?? {}) });
    return res.data;
  },

  async updateReservation(id: string, payload: Record<string, unknown>): Promise<any> {
    const res = await apiClient<{ data: any }>(endpoints.reservations.one(id), { method: 'PUT', body: JSON.stringify(payload) });
    return res.data;
  },

  async storeDriver(reservationId: string, payload: Record<string, unknown>): Promise<any> {
    const res = await apiClient<{ data: any }>(endpoints.reservations.drivers(reservationId), { method: 'POST', body: JSON.stringify(payload) });
    return res.data;
  },

  async updateDriver(reservationId: string, driverId: string, payload: Record<string, unknown>): Promise<any> {
    const res = await apiClient<{ data: any }>(endpoints.reservations.driver(reservationId, driverId), { method: 'PUT', body: JSON.stringify(payload) });
    return res.data;
  },

  async destroyDriver(reservationId: string, driverId: string): Promise<void> {
    await apiClient(endpoints.reservations.driver(reservationId, driverId), { method: 'DELETE' });
  },

  // ── Vehicle swaps ──────────────────────────────────────────────────
  async vehicleSwaps(params?: { contract_id?: string; reservation_id?: string }): Promise<any[]> {
    const qs = new URLSearchParams();
    if (params?.contract_id) qs.set('contract_id', params.contract_id);
    if (params?.reservation_id) qs.set('reservation_id', params.reservation_id);
    const path = `${endpoints.vehicleSwaps.list}${qs.toString() ? `?${qs}` : ''}`;
    const res = await apiClient<{ data: any[] }>(path);
    return res.data;
  },

  /**
   * Vehicles eligible for a swap, grouped by category (recommended / upgrade /
   * downgrade / all) and bundled with the rental period split (start, end,
   * pivot, total_days, elapsed_days, remaining_days) and the current vehicle
   * snapshot — everything VehicleSwapWizard needs for steps 3 (Véhicule) and
   * 4 (Impact financier).
   */
  async swapEligibleVehicles(params: { contract_id?: string; reservation_id?: string }): Promise<any> {
    const qs = new URLSearchParams();
    if (params.contract_id) qs.set('contract_id', params.contract_id);
    if (params.reservation_id) qs.set('reservation_id', params.reservation_id);
    const path = `${endpoints.vehicleSwaps.eligibleVehicles}${qs.toString() ? `?${qs}` : ''}`;
    const res = await apiClient<{ data: any }>(path);
    return res.data;
  },

  async swapFinancialImpact(payload: { contract_id?: string; reservation_id?: string; new_vehicle_id: string }): Promise<any> {
    const res = await apiClient<{ data: any }>(endpoints.vehicleSwaps.financialImpact, {
      method: 'POST',
      body: JSON.stringify(payload),
    });
    return res.data;
  },

  async requestVehicleSwap(payload: { contract_id?: string; reservation_id?: string; new_vehicle_id: string; reason?: string }): Promise<any> {
    const res = await apiClient<{ data: any }>(endpoints.vehicleSwaps.create, { method: 'POST', body: JSON.stringify(payload) });
    return res.data;
  },

  async instantVehicleSwap(payload: {
    contract_id?: string;
    reservation_id?: string;
    new_vehicle_id: string;
    reason?: string;
    note?: string;
    /** Tarif journalier du nouveau véhicule (le backend recalcule le total du contrat). */
    new_daily_rate?: number;
    financial_action?: 'charge' | 'free_upgrade' | 'refund' | 'ignore';
    create_missions?: boolean;
    old_vehicle_recovered?: boolean;
  }): Promise<any> {
    const res = await apiClient<{ data: any }>(endpoints.vehicleSwaps.instant, { method: 'POST', body: JSON.stringify(payload) });
    return res.data;
  },

  async approveVehicleSwap(swapId: string): Promise<any> {
    const res = await apiClient<{ data: any }>(endpoints.vehicleSwaps.approve(swapId), { method: 'POST', body: JSON.stringify({}) });
    return res.data;
  },

  async rejectVehicleSwap(swapId: string, reason?: string): Promise<any> {
    const res = await apiClient<{ data: any }>(endpoints.vehicleSwaps.reject(swapId), { method: 'POST', body: JSON.stringify({ rejection_reason: reason }) });
    return res.data;
  },

  async startMission(missionId: string): Promise<MissionDto> {
    const res = await apiClient<{ data: MissionDto }>(endpoints.missions.start(missionId), { method: 'POST', body: JSON.stringify({}) });
    return res.data;
  },

  async completeMission(missionId: string, status: 'completed' | 'failed', notes?: string): Promise<MissionDto> {
    const res = await apiClient<{ data: MissionDto }>(endpoints.missions.complete(missionId), { method: 'POST', body: JSON.stringify({ status, notes }) });
    return res.data;
  },

  async getMission(missionId: string): Promise<any> {
    const res = await apiClient<{ data: any }>(endpoints.missions.one(missionId));
    return res.data;
  },

  async addChecklistItem(missionId: string, input: { checklist_phase: string; item_label: string; item_value?: string; item_status?: string; notes?: string }): Promise<any> {
    const res = await apiClient<{ data: any }>(endpoints.missions.checklistItems(missionId), { method: 'POST', body: JSON.stringify(input) });
    return res.data;
  },

  async uploadPhoto(missionId: string, file: File, input?: { phase?: string; label?: string }): Promise<any> {
    const base = getApiBase();
    if (!base) throw new Error('Backend API is required for mission photo upload.');
    const raw = localStorage.getItem('df_session');
    const token = raw ? (JSON.parse(raw) as { token?: string }).token : undefined;

    const form = new FormData();
    form.append('file', file);
    if (input?.phase) form.append('phase', input.phase);
    if (input?.label) form.append('label', input.label);

    const res = await fetch(`${base}${endpoints.missions.photos(missionId)}`, {
      method: 'POST',
      headers: token ? { Authorization: `Bearer ${token}` } : undefined,
      body: form,
    });
    const text = await res.text();
    const json = text ? (JSON.parse(text) as any) : null;
    if (!res.ok) throw new Error(json?.message ?? res.statusText);
    return json.data;
  },
};

