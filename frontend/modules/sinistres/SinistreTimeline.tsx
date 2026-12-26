import React from 'react';
import { formatDateTime } from '@/modules/shared/formatters';
import type { SinistreHistoryDto } from '@/services/sinistresApi';
import { STATUS_FR } from '@/modules/sinistres/sinistreLabels';

/** Rendu de accident_history (spec §9) — du plus récent au plus ancien. */
export const SinistreTimeline: React.FC<{ history: SinistreHistoryDto[] }> = ({ history }) => {
  if (!history.length) {
    return <p className="text-sm text-slate-500">Aucun changement d'état enregistré.</p>;
  }
  const items = [...history].sort((a, b) => (b.at ?? '').localeCompare(a.at ?? ''));

  return (
    <ol className="relative space-y-4 border-s-2 border-slate-100 ps-5">
      {items.map((h) => (
        <li key={h.id} className="relative">
          <span className="absolute -start-[27px] top-1 h-3 w-3 rounded-full border-2 border-white bg-indigo-500 shadow" />
          <div className="text-sm font-bold text-slate-900">
            {h.fromStatus ? `${STATUS_FR[h.fromStatus] ?? h.fromStatus} → ` : ''}
            {STATUS_FR[h.toStatus] ?? h.toStatus}
          </div>
          <div className="text-xs text-slate-500">
            {h.at ? formatDateTime(h.at) : '—'}
            {h.actor ? ` · ${h.actor}` : ''}
          </div>
          {h.note && <p className="mt-1 rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-700">{h.note}</p>}
        </li>
      ))}
    </ol>
  );
};
