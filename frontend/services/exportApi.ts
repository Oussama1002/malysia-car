import { getApiBase } from '@/services/apiClient';

/**
 * Télécharge un export XLSX produit par le backend. Les mêmes filtres que la
 * liste visible sont rejoués (passés tels quels en `params`), pour que ce
 * que l'agent voit à l'écran corresponde à ce qu'il obtient dans Excel.
 *
 * Tourne au-dessus du fetch standard pour que le Bearer puisse être posé —
 * `window.open()` ne permettrait pas de poser l'Authorization header.
 */
export async function downloadExcel(
  path: string,
  params: Record<string, string | number | boolean | null | undefined>,
  fallbackFilename: string,
): Promise<void> {
  const base = getApiBase();
  const raw = localStorage.getItem('df_session');
  const token = raw ? (JSON.parse(raw) as { token?: string }).token : undefined;
  const qs = new URLSearchParams();
  Object.entries(params).forEach(([k, v]) => {
    if (v === undefined || v === null || v === '') return;
    qs.set(k, String(v));
  });
  const url = `${base}${path}${qs.toString() ? `?${qs.toString()}` : ''}`;
  const res = await fetch(url, {
    method: 'GET',
    headers: {
      Accept:
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/octet-stream,*/*',
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
    },
  });
  if (!res.ok) {
    throw new Error(`Export impossible (${res.status})`);
  }
  const blob = await res.blob();
  const disposition = res.headers.get('content-disposition') ?? '';
  const match = disposition.match(/filename\*?=(?:UTF-8''|")?([^";]+)/i);
  const filename = match?.[1]
    ? decodeURIComponent(match[1].replace(/"/g, ''))
    : fallbackFilename;
  const objectUrl = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = objectUrl;
  a.download = filename;
  a.rel = 'noopener';
  document.body.appendChild(a);
  a.click();
  window.setTimeout(() => {
    a.remove();
    URL.revokeObjectURL(objectUrl);
  }, 60_000);
}

export const exportApi = {
  customers: (params: Record<string, string | number | boolean | null | undefined>) =>
    downloadExcel('/v1/customers/export', params, 'clients.xlsx'),
  contracts: (params: Record<string, string | number | boolean | null | undefined>) =>
    downloadExcel('/v1/contracts/export', params, 'contrats.xlsx'),
  invoices: (params: Record<string, string | number | boolean | null | undefined>) =>
    downloadExcel('/v1/invoices/export', params, 'factures.xlsx'),
  payments: (params: Record<string, string | number | boolean | null | undefined>) =>
    downloadExcel('/v1/payments/export', params, 'paiements.xlsx'),
  reservations: (params: Record<string, string | number | boolean | null | undefined>) =>
    downloadExcel('/v1/reservations/export', params, 'reservations.xlsx'),
  vehicles: (params: Record<string, string | number | boolean | null | undefined>) =>
    downloadExcel('/v1/vehicles/export', params, 'vehicules.xlsx'),
};
