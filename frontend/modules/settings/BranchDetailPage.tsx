import React from 'react';
import { Link, useParams } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { getBranchDetail, type BranchUserRow, type BranchVehicleRow } from '@/services/adminApi';
import { StatusBadge } from '@/modules/shared/components/StatusBadge';

/**
 * Fiche détaillée d'une agence : identité, équipe (utilisateurs rattachés),
 * flotte (véhicules affectés) et infos de contact. Reliée depuis la liste
 * via /settings/branches/:id.
 */
export const BranchDetailPage: React.FC = () => {
  const { id } = useParams<{ id: string }>();
  const q = useQuery({
    queryKey: ['branches', id],
    queryFn: () => getBranchDetail(id!),
    enabled: !!id,
  });
  const branch = q.data?.data;

  if (q.isLoading) {
    return <div className="p-6 text-sm text-slate-500">Chargement…</div>;
  }
  if (q.isError || !branch) {
    return (
      <div className="p-6 text-sm text-rose-700">
        Impossible de charger l'agence. <Link to="/settings/branches" className="font-bold text-indigo-600">Retour</Link>
      </div>
    );
  }

  return (
    <div className="space-y-5">
      <header>
        <Link to="/settings/branches" className="text-xs font-bold text-indigo-600">← Agences</Link>
        <div className="mt-2 flex flex-wrap items-start justify-between gap-3">
          <div>
            <h1 className="text-2xl font-black text-slate-900">{branch.name}</h1>
            <p className="mt-1 text-sm text-slate-500">
              {[branch.code, branch.city].filter(Boolean).join(' · ') || '—'}
            </p>
          </div>
          <div className="flex items-center gap-2">
            <StatusBadge
              label={branch.is_active ? 'Active' : 'Inactive'}
              tone={branch.is_active ? 'success' : 'default'}
            />
            <Link
              to={`/settings/branches?edit=${branch.id}`}
              className="rounded-xl bg-indigo-600 px-4 py-2 text-xs font-black uppercase tracking-widest text-white shadow-sm hover:bg-indigo-700"
            >
              Modifier
            </Link>
          </div>
        </div>
      </header>

      <section className="grid grid-cols-1 gap-3 sm:grid-cols-4">
        <StatCard label="Équipe" value={branch.users_count} />
        <StatCard label="Flotte" value={branch.vehicles_count} />
        <StatCard
          label="Statut"
          value={branch.is_active ? 'Active' : 'Inactive'}
        />
        <StatCard label="Code" value={branch.code || '—'} />
      </section>

      <section className="grid grid-cols-1 gap-4 md:grid-cols-2">
        <Card title="Contact & adresse">
          <KV label="Ville" value={branch.city} />
          <KV label="Adresse" value={branch.address} />
          <KV label="Téléphone" value={branch.phone} />
          <KV label="E-mail" value={branch.email} />
          <KV label="Pays" value={branch.country_code} />
          {branch.google_maps_url && (
            <KV
              label="Maps"
              value={
                <a className="font-bold text-indigo-600 hover:underline" href={branch.google_maps_url} target="_blank" rel="noreferrer">
                  Ouvrir ↗
                </a>
              }
            />
          )}
        </Card>

        <Card title={`Équipe (${branch.users_count})`}>
          {branch.users.length === 0 ? (
            <p className="text-sm text-slate-500">Aucun utilisateur rattaché.</p>
          ) : (
            <ul className="divide-y divide-slate-100">
              {branch.users.map((u) => <UserRow key={u.id} user={u} />)}
            </ul>
          )}
        </Card>
      </section>

      <section>
        <Card title={`Flotte (${branch.vehicles_count})`}>
          <p className="mb-3 text-xs text-slate-500">
            Un véhicule apparaît ici quand son agence est renseignée sur sa fiche Flotte.
            Pour en rattacher d'autres : <Link className="font-bold text-indigo-600 hover:underline" to="/fleet">ouvrir la Flotte</Link> → fiche véhicule → Agence.
          </p>
          {branch.vehicles.length === 0 ? (
            <p className="text-sm text-slate-500">Aucun véhicule affecté à cette agence.</p>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-left text-sm">
                <thead>
                  <tr className="border-b border-slate-200 text-[10px] uppercase tracking-wide text-slate-500">
                    <th className="px-2 py-2">Immatriculation</th>
                    <th>Marque</th>
                    <th>Modèle</th>
                    <th>Statut</th>
                    <th className="text-right">Km</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {branch.vehicles.map((v) => <VehicleRow key={v.id} vehicle={v} />)}
                </tbody>
              </table>
            </div>
          )}
        </Card>
      </section>
    </div>
  );
};

const Card: React.FC<{ title: string; children: React.ReactNode }> = ({ title, children }) => (
  <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
    <div className="mb-3 text-xs font-black uppercase tracking-widest text-slate-500">{title}</div>
    {children}
  </div>
);

const StatCard: React.FC<{ label: string; value: React.ReactNode }> = ({ label, value }) => (
  <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
    <div className="text-[11px] font-black uppercase tracking-widest text-slate-500">{label}</div>
    <div className="mt-1 text-2xl font-black text-slate-900">{value}</div>
  </div>
);

const KV: React.FC<{ label: string; value: React.ReactNode }> = ({ label, value }) => (
  <div className="flex items-start gap-2 py-1.5">
    <span className="w-28 shrink-0 text-xs font-bold uppercase text-slate-500">{label}</span>
    <span className="text-sm text-slate-900">{value || '—'}</span>
  </div>
);

const UserRow: React.FC<{ user: BranchUserRow }> = ({ user }) => {
  const name = `${user.first_name ?? ''} ${user.last_name ?? ''}`.trim() || user.email;
  return (
    <li className="flex items-center gap-3 py-2">
      <div className="flex h-8 w-8 items-center justify-center rounded-full bg-indigo-50 text-xs font-black text-indigo-700">
        {(name.slice(0, 2) || '?').toUpperCase()}
      </div>
      <div className="min-w-0 flex-1">
        <div className="truncate text-sm font-bold text-slate-900">{name}</div>
        <div className="truncate text-xs text-slate-500">{user.email}</div>
      </div>
      {user.role && (
        <span className="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-bold text-slate-700">{user.role}</span>
      )}
      <StatusBadge
        label={user.status === 'active' ? 'Actif' : user.status === 'suspended' ? 'Suspendu' : 'Inactif'}
        tone={user.status === 'active' ? 'success' : user.status === 'suspended' ? 'warning' : 'default'}
      />
    </li>
  );
};

const VehicleRow: React.FC<{ vehicle: BranchVehicleRow }> = ({ vehicle }) => (
  <tr className="hover:bg-slate-50">
    <td className="px-2 py-2 font-mono text-xs font-bold text-slate-900">{vehicle.registration_number ?? '—'}</td>
    <td className="text-sm text-slate-700">{vehicle.brand ?? '—'}</td>
    <td className="text-sm text-slate-700">{vehicle.model ?? '—'}</td>
    <td>
      <StatusBadge label={vehicle.availability_status ?? vehicle.status ?? '—'} tone="default" />
    </td>
    <td className="text-right font-mono text-xs text-slate-600">
      {typeof vehicle.mileage_current === 'number' ? vehicle.mileage_current.toLocaleString('fr-FR') : '—'}
    </td>
  </tr>
);
