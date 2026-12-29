import { chf } from '../../shared/money';

export interface Usage {
  month_spent_chf: number;
  month_measured_chf: number;
  monthly_cap_chf: number;
  alert: boolean;
  reached: boolean;
  remaining_chf: number;
  jobs_today: number;
  daily_jobs: number;
  history: { month: string; reserved_chf: number; measured_chf: number; calls: number }[];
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
const fine = (n: number) => (n > 0 && n < 0.01 ? 'moins de 0.01\u00a0CHF' : chf(n));
const calls = (n: number) => `${n} appel${n > 1 ? 's' : ''}`;
const month = (key: string) => new Date(`${key}-15T12:00:00`).toLocaleDateString('fr-CH', { month: 'short' });
const share = (n: number, max: number) => `${max > 0 ? Math.min(100, (n / max) * 100) : 0}%`;

/** Tableau de bord des coûts (décision 0077) : quatre montants, puis les appels par fonctionnalité et par mois. */
export function IaDashboard({ usage, calls: recent }: { usage: Usage; calls: Call[] }) {
  const most = Math.max(1, ...usage.usages.map((u) => u.calls));
  const peak = Math.max(1, ...usage.history.map((h) => h.calls));
  return (
    <div className="plus-block" data-testid="ia-tableau">
      <h2>Ce mois-ci</h2>
      <dl className="ia-tiles">
        <div>
          <dt>Mesuré</dt>
          <dd data-testid="ia-mesure">{fine(usage.month_measured_chf)}</dd>
        </div>
        <div>
          <dt>Réservé</dt>
          <dd data-testid="ia-reserve">{chf(usage.month_spent_chf)}</dd>
        </div>
        <div>
          <dt>Disponible</dt>
          <dd data-testid="ia-reste">{chf(usage.remaining_chf)}</dd>
        </div>
        <div>
          <dt>Plafond</dt>
          <dd>{chf(usage.monthly_cap_chf)}</dd>
        </div>
      </dl>
      <div
        className={`ia-meter${usage.alert || usage.reached ? ' alert' : ''}`}
        role="meter"
        aria-label="Part du plafond déjà réservée"
        aria-valuemin={0}
        aria-valuemax={usage.monthly_cap_chf}
        aria-valuenow={Math.min(usage.month_spent_chf, usage.monthly_cap_chf)}
        aria-valuetext={`${chf(usage.month_spent_chf)} réservés sur ${chf(usage.monthly_cap_chf)}`}
      >
        <span style={{ width: share(usage.month_spent_chf, usage.monthly_cap_chf) }} />
      </div>
      <p className="muted small">
        Chaque appel réserve son coût maximal avant de partir : c’est ce montant qui arrête l’IA au plafond. Le coût mesuré est indicatif. Aujourd’hui : {usage.jobs_today} sur{' '}
        {usage.daily_jobs}.
      </p>
      {usage.reached ? (
        <p role="alert">Plafond mensuel atteint : plus aucun envoi facturable ce mois-ci.</p>
      ) : (
        usage.alert && <p role="alert">Seuil d’alerte atteint : aucun envoi facturable au-delà du plafond.</p>
      )}

      <h3>Appels par fonctionnalité</h3>
      <ul className="ia-bars" data-testid="ia-usages">
        {usage.usages.map((u) => (
          <li key={u.key}>
            <span>{u.label}</span>
            <span className="ia-bar" aria-hidden="true">
              <span style={{ width: share(u.calls, most) }} />
            </span>
            <span className="muted small">
              {calls(u.calls)} · mesuré {fine(u.measured_chf)} · réservé {chf(u.spent_chf)}
              {u.cap_chf !== null && ` sur ${chf(u.cap_chf)}`}
            </span>
          </li>
        ))}
      </ul>

      <h3>Six derniers mois</h3>
      <ol className="ia-months" data-testid="ia-mois">
        {usage.history.map((h) => {
          const label = `${month(h.month)} : ${calls(h.calls)}, mesuré ${fine(h.measured_chf)}, réservé ${chf(h.reserved_chf)}`;
          return (
            <li key={h.month} title={label}>
              <span className="sr-only">{label}</span>
              <span aria-hidden="true">{h.calls}</span>
              <span className="ia-col" aria-hidden="true">
                <span style={{ height: share(h.calls, peak) }} />
              </span>
              <span className="muted small" aria-hidden="true">
                {month(h.month)}
              </span>
            </li>
          );
        })}
      </ol>

      {recent.length > 0 && (
        <details data-testid="ia-appels">
          <summary>Derniers appels</summary>
          <ul>
            {recent.map((c, i) => (
              <li key={`${c.at}-${i}`}>
                {new Date(c.at).toLocaleString('fr-CH', { dateStyle: 'short', timeStyle: 'short' })} · {c.outcome}{' '}
                <span className="muted small">
                  réservé {chf(c.reserved_chf)}
                  {c.measured_chf !== null && `, mesuré ${fine(c.measured_chf)}`}
                </span>
              </li>
            ))}
          </ul>
        </details>
      )}
    </div>
  );
}
