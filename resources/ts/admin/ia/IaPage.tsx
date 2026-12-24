import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { requestJson } from '../../shared/http';
import { api, explain, type Row } from '../collection/api';

interface Settings {
  enabled: boolean;
  provider: 'simule' | 'tache_claude';
  monthly_cap_chf: number;
  job_cap_chf: number;
  alert_percent: number;
  daily_jobs: number;
  batch_size: number;
  max_attempts: number;
}

interface Proposal {
  field: string;
  value: string | number;
  source_label: string;
  source_url: string | null;
  confidence: number;
  is_estimate: boolean;
  status: string;
}

interface Job {
  id: string;
  bottle: { id: string; name: string };
  kind: string;
  status: string;
  provider: string;
  attempts: number;
  estimated_cost_chf: number;
  actual_cost_chf: number | null;
  error: string | null;
  created_at: string;
  proposals: Proposal[];
}

interface State {
  settings: Settings;
  provider: { name: string; billable: boolean; unavailable: string | null };
  usage: { month_spent_chf: number; month_estimated_chf: number; month_actual_chf: number; monthly_cap_chf: number; alert: boolean; jobs_today: number; daily_jobs: number };
  tokens: { id: number; name: string; last_used_at: string | null; created_at: string }[];
  jobs: Job[];
}

const base = '/gestion/api/ia';
const chf = (n: number) => `${n.toLocaleString('fr-CH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} CHF`;
const STATUS: Record<string, string> = {
  en_attente: 'En attente',
  envoye: 'Envoyée',
  en_cours: 'En cours',
  termine: 'Terminée',
  echec: 'Échec',
  annule: 'Annulée',
};
const FIELDS: Record<string, string> = {
  name: 'Nom', brand: 'Marque', expression: 'Expression', producer: 'Producteur', distillery: 'Distillerie', bottler: 'Embouteilleur',
  country: 'Pays', region: 'Région', age_statement: 'Mention d’âge', edition: 'Édition', batch: 'Lot', cask: 'Fût',
  character: 'Caractère', description: 'Description', nose: 'Nez', palate: 'Bouche', finish: 'Finale',
  abv: 'Degré (% vol.)', age_years: 'Âge (ans)', vintage: 'Millésime', bottled_year: 'Année d’embouteillage', volume_ml: 'Contenance (ml)',
};
const PROVIDERS: Record<Settings['provider'], string> = {
  simule: 'Moteur simulé (aucune IA, aucun coût)',
  tache_claude: 'Tâche Claude Code (abonnement, sans facture)',
};

/** Plus › IA (lot 2a) : interrupteur, moteur, plafonds de coût, jeton de la tâche, file des demandes et propositions. */
export function IaPage() {
  const [state, setState] = useState<State | null>(null);
  const [form, setForm] = useState<Settings | null>(null);
  const [bottles, setBottles] = useState<Row[]>([]);
  const [bottle, setBottle] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [info, setInfo] = useState<string | null>(null);
  const [token, setToken] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    const s = await requestJson<State>('GET', base);
    setState(s);
    setForm(s.settings);
  }, []);

  useEffect(() => {
    let cancelled = false;
    Promise.all([requestJson<State>('GET', base), api.list('available')])
      .then(([s, list]) => {
        if (cancelled) return;
        setState(s);
        setForm(s.settings);
        setBottles(list.bottles);
      })
      .catch((e: unknown) => !cancelled && setError(explain(e)));
    return () => {
      cancelled = true;
    };
  }, []);

  const run = async (action: () => Promise<string | null | void>) => {
    setBusy(true);
    setError(null);
    setInfo(null);
    try {
      const message = await action();
      if (message) setInfo(message);
      await load();
    } catch (e) {
      setError(explain(e));
    } finally {
      setBusy(false);
    }
  };

  const save = (e: FormEvent) => {
    e.preventDefault();
    if (form) void run(async () => (await requestJson('PUT', `${base}/reglages`, form), 'Réglages enregistrés.'));
  };

  if (!state || !form) return <section className="plus">{error ? <p role="alert">{error}</p> : <p>Chargement…</p>}</section>;

  const num = (key: keyof Settings, label: string, step = '1', help?: string) => (
    <label className="field">
      <span>{label}</span>
      <input
        type="number"
        min="0"
        step={step}
        value={String(form[key])}
        onChange={(e) => setForm({ ...form, [key]: Number(e.target.value) })}
      />
      {help && <small>{help}</small>}
    </label>
  );

  return (
    <section className="plus ia" aria-labelledby="ia-titre">
      <h1 id="ia-titre">Saisie assistée (IA)</h1>
      <p className="muted">
        L’IA ne fait que <strong>proposer</strong> : rien n’est modifié ni publié sans votre validation. L’ajout manuel reste complet sans IA. Aucune donnée
        d’invité, aucun prix d’achat ni aucune note personnelle n’est transmis.
      </p>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      {info && (
        <p className="success" role="status">
          {info}
        </p>
      )}

      <div className="plus-block">
        <h2>Coûts du mois</h2>
        <p>
          Engagé : <strong>{chf(state.usage.month_spent_chf)}</strong> (estimé {chf(state.usage.month_estimated_chf)}, réel saisi {chf(state.usage.month_actual_chf)}) ·
          plafond {chf(state.usage.monthly_cap_chf)} · demandes envoyées aujourd’hui {state.usage.jobs_today} / {state.usage.daily_jobs}
        </p>
        {state.usage.alert && <p role="alert">Seuil d’alerte atteint : aucun envoi facturable au-delà du plafond.</p>}
        <p>
          Moteur actuel : {PROVIDERS[state.settings.provider]}
          {state.provider.billable ? ' — facturable' : ' — non facturable'}.
        </p>
        {state.provider.unavailable && <p role="alert">{state.provider.unavailable}</p>}
      </div>

      <form className="plus-block" onSubmit={save}>
        <h2>Réglages</h2>
        <label className="check">
          <input type="checkbox" checked={form.enabled} onChange={(e) => setForm({ ...form, enabled: e.target.checked })} /> Activer la saisie assistée
        </label>
        <label className="field">
          <span>Moteur</span>
          <select value={form.provider} onChange={(e) => setForm({ ...form, provider: e.target.value as Settings['provider'] })}>
            {Object.entries(PROVIDERS).map(([k, v]) => (
              <option key={k} value={k}>
                {v}
              </option>
            ))}
          </select>
          <small>Aucun moteur payant n’est proposé : il en faudrait d’abord votre accord. Aucun basculement automatique d’un moteur à l’autre.</small>
        </label>
        {num('monthly_cap_chf', 'Plafond mensuel facturable (CHF)', '0.5', 'Arrêt avant tout envoi qui le dépasserait. 0 = aucune dépense possible.')}
        {num('job_cap_chf', 'Plafond par demande (CHF)', '0.05')}
        {num('alert_percent', 'Alerte à (% du plafond)')}
        {num('daily_jobs', 'Demandes envoyées au plus par jour')}
        {num('batch_size', 'Bouteilles par envoi groupé')}
        {num('max_attempts', 'Tentatives au plus par demande')}
        <button className="btn" type="submit" disabled={busy}>
          Enregistrer
        </button>
      </form>

      <div className="plus-block">
        <h2>Demandes</h2>
        <div className="ia-request">
          <label className="field">
            <span>Bouteille à analyser</span>
            <select value={bottle} onChange={(e) => setBottle(e.target.value)}>
              <option value="">Choisir…</option>
              {bottles.map((b) => (
                <option key={b.id} value={b.id}>
                  {b.name}
                </option>
              ))}
            </select>
          </label>
          <button
            className="btn"
            type="button"
            disabled={busy || !bottle || !state.settings.enabled}
            onClick={() => void run(async () => (await requestJson('POST', `${base}/demandes`, { bottle, kind: 'identification' }), 'Demande ajoutée à la file.'))}
          >
            Ajouter à la file
          </button>
          <button
            className="btn btn-primary"
            type="button"
            disabled={busy || !state.settings.enabled}
            onClick={() =>
              void run(async () => {
                const r = await requestJson<{ sent: number; failed: number; left: number; message: string | null }>('POST', `${base}/envois`);
                return `${r.sent} demande(s) envoyée(s), ${r.left} en attente${r.failed ? `, ${r.failed} en échec` : ''}.${r.message ? ` ${r.message}` : ''}`;
              })
            }
          >
            Lancer l’envoi
          </button>
        </div>
        {state.jobs.length === 0 ? (
          <p>Aucune demande.</p>
        ) : (
          <ul className="ia-jobs">
            {state.jobs.map((j) => (
              <li key={j.id}>
                <p>
                  <strong>{j.bottle.name}</strong> · {STATUS[j.status] ?? j.status} · {j.provider} · estimé {chf(j.estimated_cost_chf)}
                  {j.actual_cost_chf !== null && ` · réel ${chf(j.actual_cost_chf)}`}
                  {['en_attente', 'envoye', 'en_cours'].includes(j.status) && (
                    <>
                      {' '}
                      <button
                        className="btn"
                        type="button"
                        disabled={busy}
                        onClick={() => void run(async () => void (await requestJson('POST', `${base}/demandes/${j.id}/annulation`)))}
                      >
                        Annuler
                      </button>
                    </>
                  )}
                </p>
                {j.error && <p className="ia-error">{j.error}</p>}
                {j.proposals.length > 0 && (
                  <dl className="ia-proposals">
                    {j.proposals.map((p) => (
                      <div key={p.field}>
                        <dt>{FIELDS[p.field] ?? p.field}</dt>
                        <dd>
                          {String(p.value)}
                          <small>
                            {' '}
                            — {p.source_url ? <a href={p.source_url} rel="noreferrer noopener" target="_blank">{p.source_label}</a> : p.source_label} · confiance{' '}
                            {Math.round(p.confidence * 100)} %{p.is_estimate ? ' · estimation' : ''}
                          </small>
                        </dd>
                      </div>
                    ))}
                  </dl>
                )}
              </li>
            ))}
          </ul>
        )}
        <p>
          <small>La revue champ par champ et l’application des propositions à la fiche arrivent avec le sous-lot 2b.</small>
        </p>
      </div>

      <div className="plus-block">
        <h2>Jeton de la tâche</h2>
        <p>
          Le jeton permet à la tâche externe de lire les demandes envoyées et d’y déposer des propositions, rien d’autre. Il n’est affiché qu’une fois ; en créer un nouveau
          révoque l’ancien.
        </p>
        {state.tokens.map((t) => (
          <p key={t.id}>
            {t.name} · créé le {new Date(t.created_at).toLocaleDateString('fr-CH')} · dernier usage{' '}
            {t.last_used_at ? new Date(t.last_used_at).toLocaleString('fr-CH') : 'jamais'}{' '}
            <button className="btn" type="button" disabled={busy} onClick={() => void run(async () => (await requestJson('POST', `${base}/jetons/${t.id}/revocation`), 'Jeton révoqué.'))}>
              Révoquer
            </button>
          </p>
        ))}
        {token && (
          <p role="status" className="ia-token">
            Copiez ce jeton maintenant dans la configuration de la tâche ; il ne sera plus affiché : <code>{token}</code>
          </p>
        )}
        <button
          className="btn"
          type="button"
          disabled={busy}
          onClick={() =>
            void run(async () => {
              const r = await requestJson<{ token: string }>('POST', `${base}/jetons`, { name: 'Tâche Claude' });
              setToken(r.token);
            })
          }
        >
          Créer un jeton
        </button>
      </div>
    </section>
  );
}
