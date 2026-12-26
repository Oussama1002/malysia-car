import React from 'react';
import { Link } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { StatusBadge } from '@/modules/shared/components/StatusBadge';
import { formatDate } from '@/modules/shared/formatters';
import { sinistresApi } from '@/services/sinistresApi';
import { SEVERITY_FR, STATUS_FR, STATUS_ORDER, STATUS_TONE } from '@/modules/sinistres/sinistreLabels';

/** Widget « Sinistres en cours » (spec §9.5) : compteurs par état + 3 derniers déclarés. Lecture seule. */
export const SinistresDashboardWidget: React.FC = () => {
  const q = useQuery({
    queryKey: ['sinistres', 'dashboard-widget'],
    queryFn: () => sinistresApi.list({ per_page: 3 }),
    staleTime: 60_000,
  });

  const counts = q.data?.meta.status_counts ?? {};
  const open = STATUS_ORDER.filter((s) => s !== 'closed');
  const openTotal = open.reduce((n, s) => n + (counts[s] ?? 0), 0);
  const latest = q.data?.data ?? [];

  return (
    <section className="df-card">
      <div className="df-card__header">
        <div>
          <div className="df-card__hint">Sinistres</div>
          <h3 className="text-lg font-bold tracking-tight">Sinistres en cours · {q.isLoading ? '…' : openTotal}</h3>
        </div>
        <Link to="/sinistres" className="text-sm font-bold text-[color:var(--df-brand-600)] hover:underline">Tout voir →</Link>
      </div>
      {q.isError ? (
        <p className="text-sm text-[color:var(--df-text-muted)]">Sinistres indisponibles.</p>
      ) : (
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-2">
          <div className="flex flex-wrap gap-2">
            {open.map((s) => (
              <Link
                key={s}
                to="/sinistres"
                className="rounded-xl border border-[color:var(--df-border)] px-3 py-2 hover:bg-[color:var(--df-surface-2)]"
              >
                <div className="text-[10px] font-black uppercase tracking-wider text-[color:var(--df-text-muted)]">{STATUS_FR[s]}</div>
                <div className="text-lg font-black tabular-nums">{counts[s] ?? 0}</div>
              </Link>
            ))}
          </div>
          <ul className="divide-y divide-[color:var(--df-border)]">
            {!q.isLoading && latest.length === 0 && (
              <li className="py-2 text-sm text-[color:var(--df-text-muted)]">Aucun sinistre déclaré.</li>
            )}
            {latest.map((a) => (
              <li key={a.id}>
                <Link to={`/sinistres/${a.id}`} className="flex items-center justify-between gap-3 py-2 hover:underline">
                  <span className="text-sm">
                    <span className="font-bold">{a.vehicleRegistration ?? '—'}</span>
                    <span className="text-[color:var(--df-text-muted)]"> · {formatDate(a.accidentDate)} · {SEVERITY_FR[a.severity]}</span>
                  </span>
                  <StatusBadge label={STATUS_FR[a.status] ?? a.status} tone={STATUS_TONE[a.status]} />
                </Link>
              </li>
            ))}
          </ul>
        </div>
      )}
    </section>
  );
};
