import React from 'react';
import { Link } from 'react-router-dom';

/**
 * Paramètres → Intégrations : accueil qui liste chaque intégration sur une
 * tuile séparée, puis renvoie vers une page dédiée (E-mail, GPS, …) pour
 * éviter de mélanger plusieurs connecteurs sur un même écran.
 */
export const IntegrationsPage: React.FC = () => (
  <div className="space-y-6">
    <header>
      <Link to="/settings" className="text-xs font-bold text-indigo-600">← Paramètres</Link>
      <h1 className="mt-2 text-2xl font-black text-slate-900">Intégrations</h1>
      <p className="mt-1 max-w-2xl text-sm text-slate-500">
        Connecteurs vers les services externes utilisés par l’ERP. Chaque intégration a
        sa propre page de configuration.
      </p>
    </header>

    <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
      <IntegrationCard
        title="E-mail (SMTP)"
        subtitle="Envoi des e-mails de l’application (réinitialisation de mot de passe, notifications)"
        href="/settings/integrations/email"
        tone="indigo"
        icon={
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="h-6 w-6">
            <path strokeLinecap="round" strokeLinejoin="round" d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z" />
            <polyline strokeLinecap="round" strokeLinejoin="round" points="22,6 12,13 2,6" />
          </svg>
        }
      />
      <IntegrationCard
        title="GPS"
        subtitle="Fournisseur de suivi flotte, endpoint API, clé, intervalle, alertes"
        href="/settings/parameters?tab=gps"
        tone="emerald"
        icon={
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="h-6 w-6">
            <path strokeLinecap="round" strokeLinejoin="round" d="M12 2a7 7 0 017 7c0 5-7 13-7 13S5 14 5 9a7 7 0 017-7z" />
            <circle cx="12" cy="9" r="2.5" />
          </svg>
        }
      />
    </div>
  </div>
);

const TONE_CLASSES: Record<string, { bg: string; text: string; hover: string }> = {
  indigo:  { bg: 'bg-indigo-50',  text: 'text-indigo-600',  hover: 'group-hover:bg-indigo-100' },
  emerald: { bg: 'bg-emerald-50', text: 'text-emerald-700', hover: 'group-hover:bg-emerald-100' },
};

const IntegrationCard: React.FC<{
  title: string;
  subtitle: string;
  href: string;
  icon: React.ReactNode;
  tone: keyof typeof TONE_CLASSES;
}> = ({ title, subtitle, href, icon, tone }) => {
  const t = TONE_CLASSES[tone];
  return (
    <Link
      to={href}
      className="group flex items-start gap-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm transition hover:border-indigo-300 hover:shadow-md"
    >
      <div className={`flex h-11 w-11 shrink-0 items-center justify-center rounded-xl transition-colors ${t.bg} ${t.text} ${t.hover}`}>
        {icon}
      </div>
      <div className="min-w-0 flex-1">
        <div className="text-[15px] font-black text-slate-900 transition-colors group-hover:text-indigo-700">{title}</div>
        <div className="mt-0.5 text-sm text-slate-500">{subtitle}</div>
      </div>
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="mt-1 h-4 w-4 shrink-0 text-slate-300 transition-colors group-hover:text-indigo-400">
        <path strokeLinecap="round" strokeLinejoin="round" d="M9 18l6-6-6-6" />
      </svg>
    </Link>
  );
};
