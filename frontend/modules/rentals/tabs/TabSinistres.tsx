import React from 'react';
import { Link } from 'react-router-dom';
import { StatusBadge } from '@/modules/shared/components/StatusBadge';
import { formatDate } from '@/modules/shared/formatters';
import type { SinistreDto } from '@/services/sinistresApi';
import { SEVERITY_FR, SEVERITY_TONE, STATUS_FR, STATUS_TONE, mad } from '@/modules/sinistres/sinistreLabels';

/** Onglet « Sinistre » de la fiche réservation (spec §9.4) : accidents liés au contrat. */
const TabSinistres: React.FC<{ sinistres: SinistreDto[] }> = ({ sinistres }) => (
  <ul className="divide-y divide-slate-100 rounded-xl border border-slate-200">
    {sinistres.map((a) => (
      <li key={a.id}>
        <Link to={`/sinistres/${a.id}`} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 hover:bg-slate-50">
          <div className="min-w-0">
            <div className="flex flex-wrap items-center gap-2">
              <span className="text-sm font-bold text-slate-900">{formatDate(a.accidentDate)}</span>
              <StatusBadge label={STATUS_FR[a.status] ?? a.status} tone={STATUS_TONE[a.status]} />
              <StatusBadge label={SEVERITY_FR[a.severity] ?? a.severity} tone={SEVERITY_TONE[a.severity]} />
            </div>
            {a.location && <div className="mt-0.5 truncate text-xs text-slate-500">{a.location}</div>}
          </div>
          <span className="text-sm font-bold tabular-nums text-slate-700">{mad(a.finalCost ?? a.estimatedDamageCost)}</span>
        </Link>
      </li>
    ))}
  </ul>
);

export default TabSinistres;
