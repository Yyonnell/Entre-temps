import { chf } from '../../shared/money';

export interface Figures {
  reserved_chf: number;
  measured_chf: number;
  calls: number;
  /** Appels dont le coût a été mesuré : au-dessous de `calls`, la mesure est partielle. */
  measured_calls: number;
}

export interface Month extends Figures {
  month: string;
  /** Rien d'inscrit au registre ce mois-là : ce n'est pas un coût nul constaté. */
  recorded: boolean;
  usages: (Figures & { key: string; label: string })[];
}

export interface Usage {
  month_spent_chf: number;
  month_measured_chf: number;
  monthly_cap_chf: number;
  alert: boolean;
  reached: boolean;
  remaining_chf: number;
  jobs_today: number;
  daily_jobs: number;
  history: Month[];
  first_month: string | null;
  usages: { key: string; label: string; cap_chf: number | null; spent_chf: number; calls: number; measured_chf: number }[];
}

export interface Call {
  at: string;
  usage: string;
  outcome: string;
  reserved_chf: number;
  measured_chf: number | null;
}

/** Un appel mesuré coûte souvent une fraction de centime : ne jamais l'afficher comme nul. */
export const fine = (n: number) => (n > 0 && n < 0.01 ? 'moins de 0,01\u00a0CHF' : chf(n));
/** Montant affiché : « < 0,01 CHF » à l'écran, lu en toutes lettres. */
export function Cost({ text }: { text: string }) {
  if (!text.startsWith('moins de')) return <>{text}</>;
  return (
    <>
      <span aria-hidden="true">{'<\u00a00,01\u00a0CHF'}</span>
      <span className="sr-only">{text}</span>
    </>
  );
}
/** Coût mesuré d'une période : sans aucune mesure, il est inconnu, pas nul. */
export const measuredText = (f: Figures) => (f.measured_calls > 0 ? fine(f.measured_chf) : f.calls > 0 ? 'non mesuré' : '—');
export const calls = (n: number) => `${n} appel${n > 1 ? 's' : ''}`;
export const monthName = (key: string, long = true) => {
  const t = new Date(`${key}-15T12:00:00`).toLocaleDateString('fr-CH', long ? { month: 'long', year: 'numeric' } : { month: 'short' });
  return t.charAt(0).toUpperCase() + t.slice(1);
};
const share = (n: number, max: number) => `${max > 0 ? Math.min(100, (n / max) * 100) : 0}%`;

/** Budget du mois : le montant engagé arrête l'IA, le coût mesuré reste indicatif (décisions 0070, 0077, 0100). */
export function IaDashboard({ usage }: { usage: Usage }) {
  const most = Math.max(1, ...usage.usages.map((u) => u.calls));
  const now = usage.history[usage.history.length - 1];
  const measured = (key: string) => now?.usages.find((u) => u.key === key);
  const percent = usage.monthly_cap_chf > 0 ? (usage.month_spent_chf / usage.monthly_cap_chf) * 100 : null;
  return (
    <div data-testid="ia-tableau">
      <div className="plus-block ia-budget">
        <div className="ia-budget-head">
          <h2>{now ? monthName(now.month) : 'Ce mois-ci'}</h2>
          <span>Plafond : {chf(usage.monthly_cap_chf)}</span>
        </div>
        <p className="ia-left">
          <strong data-testid="ia-reste">{chf(usage.remaining_chf)}</strong>
          <span>Budget encore disponible</span>
        </p>
        <div
          className={`ia-meter${usage.alert || usage.reached ? ' alert' : ''}`}
          role="meter"
          aria-label="Part du plafond déjà engagée"
          aria-valuemin={0}
          aria-valuemax={usage.monthly_cap_chf}
          aria-valuenow={Math.min(usage.month_spent_chf, usage.monthly_cap_chf)}
          aria-valuetext={`${chf(usage.month_spent_chf)} engagés sur ${chf(usage.monthly_cap_chf)}`}
        >
          <span style={{ width: share(usage.month_spent_chf, usage.monthly_cap_chf) }} />
        </div>
        <p className="muted small">{percent === null ? 'Plafond à 0 : aucune dépense possible' : `${percent.toLocaleString('fr-CH', { maximumFractionDigits: 1 }).replace('.', ',')}\u00a0% du plafond engagé`}</p>
        {usage.reached && usage.monthly_cap_chf > 0 ? (
          <p role="alert">Plafond mensuel atteint : plus aucun envoi facturable ce mois-ci.</p>
        ) : (
          usage.alert && !usage.reached && <p role="alert">Seuil d’alerte atteint : aucun envoi facturable au-delà du plafond.</p>
        )}
        <dl className="ia-tiles">
          <div>
            <dt>Coût mesuré*</dt>
            <dd data-testid="ia-mesure"><Cost text={now ? measuredText(now) : fine(usage.month_measured_chf)} /></dd>
          </div>
          <div>
            <dt>Montant engagé</dt>
            <dd data-testid="ia-reserve"><Cost text={fine(usage.month_spent_chf)} /></dd>
          </div>
        </dl>
        <p className="muted small">
          * Mesure indicative, pas une facture. Chaque appel engage son coût maximal avant de partir : c’est ce montant qui arrête l’IA, même s’il reste un peu de budget.
        </p>
      </div>

      <div className="plus-block ia-today" data-testid="ia-jour">
        <p>
          <b>Demandes hôtes aujourd’hui</b>
          <strong>
            {usage.jobs_today} / {usage.daily_jobs}
          </strong>
        </p>
        <span className="ia-bar" aria-hidden="true">
          <span style={{ width: share(usage.jobs_today, usage.daily_jobs) }} />
        </span>
      </div>

      <h2 className="stats-section">Consommation par usage</h2>
      <ul className="plus-block ia-usages" data-testid="ia-usages">
        {usage.usages.map((u) => {
          const m = measured(u.key);
          return (
            <li key={u.key}>
              <b>{u.label}</b>
              <span className="muted small">{calls(u.calls)}</span>
              <span className="ia-measured"><Cost text={m ? measuredText(m) : fine(u.measured_chf)} />{(!m || m.measured_calls > 0) && ' mesurés'}</span>
              <span className="muted small"><Cost text={fine(u.spent_chf)} /> engagés</span>
              <span className="ia-bar" aria-hidden="true">
                <span style={{ width: share(u.calls, most) }} />
              </span>
              {u.cap_chf !== null && <span className="muted small ia-own-cap">Plafond propre : {chf(u.cap_chf)}</span>}
            </li>
          );
        })}
      </ul>
    </div>
  );
}

/** Derniers appels : usage, issue et montants, sans contenu ni identité. */
export function RecentCalls({ calls: recent }: { calls: Call[] }) {
  return (
    <details className="plus-block plus-fold" data-testid="ia-appels">
      <summary>
        <h2>Derniers appels</h2>
      </summary>
      {recent.length === 0 && <p className="muted">Aucun appel au moteur facturable.</p>}
      <ul className="ia-calls">
        {recent.map((c, i) => (
          <li key={`${c.at}-${i}`}>
            {new Date(c.at).toLocaleString('fr-CH', { dateStyle: 'short', timeStyle: 'short' })} · {c.outcome}{' '}
            <span className="muted small">
              engagé {fine(c.reserved_chf)}
              {c.measured_chf !== null && `, mesuré ${fine(c.measured_chf)}`}
            </span>
          </li>
        ))}
      </ul>
    </details>
  );
}
