import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { requestJson } from '../../shared/http';
import { CHARLES } from '../../shared/charles';
import { explain } from '../collection/api';
import { IaDashboard, RecentCalls, type Usage } from './IaDashboard';
import { IaHistory } from './IaHistory';
import { Icon } from '../../shared/Icon';
import type { LiveState } from './live';

interface Settings {
  enabled: boolean;
  provider: string;
  monthly_cap_chf: number;
  job_cap_chf: number;
  alert_percent: number;
  daily_jobs: number;
  batch_size: number;
  max_attempts: number;
  cap_enrichissement_chf: number | null;
  cap_sommelier_chf: number | null;
  cap_invites_chf: number | null;
}

type UsageCapKey = 'cap_enrichissement_chf' | 'cap_sommelier_chf' | 'cap_invites_chf';
const usageCapKey = (usage: string) => `cap_${usage}_chf` as UsageCapKey;

interface ProviderInfo {
  name: string;
  label: string;
  billable: boolean;
  unavailable: string | null;
}

interface State {
  settings: Settings;
  provider: { name: string; billable: boolean; unavailable: string | null };
  providers: ProviderInfo[];
  usage: Usage;
  live: LiveState;
  calls: { at: string; usage: string; outcome: string; reserved_chf: number; measured_chf: number | null }[];
  trial: { until: string | null; mine: boolean; hours: number; lasting: boolean };
  /** IA de la carte pour les invités (décision 0081). */
  guests: { allowed: boolean; on: boolean; active: boolean };
  payload: { sent: string[]; photo: string; direct: string[]; never: string[] };
  tokens: { id: number; name: string; last_used_at: string | null; created_at: string }[];
}

const TABS = [
  ['mois', 'Ce mois-ci'],
  ['historique', 'Historique'],
  ['reglages', 'Réglages'],
] as const;
type Tab = (typeof TABS)[number][0];

const base = '/gestion/api/ia';
const REAL = 'api_gemini';
const providerLabel = (p: ProviderInfo) => `${p.label}${p.unavailable ? ' — indisponible' : ''}`;

/** Libellé court de l'état effectif, à côté de l'interrupteur. */
const STATE: Record<LiveState['status'], string> = {
  disponible: `${CHARLES} est activé`,
  coupee: `${CHARLES} est désactivé`,
  simule: 'Moteur simulé',
  verrouille: 'Moteur indisponible',
  recette: `${CHARLES} est désactivé`,
  budget: 'Budget atteint',
  jour: 'Limite du jour atteinte',
};
/** Seuls ces obstacles se règlent dans les réglages techniques. */
const IN_SETTINGS: LiveState['status'][] = ['simule', 'budget', 'jour'];

/** IA et budget (décision 0077) : piloter et suivre. Les demandes se traitent dans la fiche, l'ajout et le contrôle qualité. */
export function IaPage() {
  const [state, setState] = useState<State | null>(null);
  const [form, setForm] = useState<Settings | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [info, setInfo] = useState<string | null>(null);
  const [token, setToken] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  // Accord demandé au moment d'ouvrir le moteur réel, jamais présumé.
  const [asking, setAsking] = useState(false);
  const [askingGuests, setAskingGuests] = useState(false);
  const [tab, setTab] = useState<Tab>(() => {
    const t = new URLSearchParams(window.location.search).get('onglet');
    return TABS.find(([k]) => k === t)?.[0] ?? 'mois';
  });
  const choose = (t: Tab) => {
    setTab(t);
    setError(null);
    setInfo(null);
    window.history.replaceState(window.history.state, '', t === 'mois' ? window.location.pathname : `?onglet=${t}`);
    window.scrollTo({ top: 0 });
  };

  const load = useCallback(async () => {
    const s = await requestJson<State>('GET', base);
    setState(s);
    setForm(s.settings);
  }, []);

  useEffect(() => {
    let cancelled = false;
    requestJson<State>('GET', base)
      .then((s) => {
        if (cancelled) return;
        setState(s);
        setForm(s.settings);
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

  const real = state?.settings.provider === REAL;
  /** Moteur réel : l'accord de cet hôte, distinct du réglage commun aux deux hôtes. Moteur simulé : le réglage commun. */
  const on = Boolean(real ? state?.trial.mine : state?.settings.enabled);
  const shared = Boolean(state?.settings.enabled);

  const turnOn = () =>
    void run(async () => {
      if (!state) return;
      // Moteur réel : seul votre accord change, sans toucher au réglage commun, protégé par une confirmation récente.
      if (real) await requestJson('POST', `${base}/recette`, { accord: true });
      else await requestJson('PUT', `${base}/reglages`, { ...state.settings, enabled: true });
      setAsking(false);
      return real && !shared ? 'Votre accord est enregistré. L’IA reste coupée pour les deux hôtes.' : 'IA allumée. Rien ne part sans votre demande.';
    });
  const share = () =>
    void run(async () => {
      if (!state) return;
      await requestJson('PUT', `${base}/reglages`, { ...state.settings, enabled: true });
      return 'IA rétablie pour les deux hôtes. Chacun garde son propre accord.';
    });
  const turnOff = () =>
    void run(async () => {
      if (!state) return;
      // Moteur réel : votre accord est retiré aussitôt, sans confirmation. Sinon, le réglage commun est coupé.
      if (real) await requestJson('DELETE', `${base}/recette`);
      else await requestJson('PUT', `${base}/reglages`, { ...state.settings, enabled: false });
      return 'IA éteinte pour vous : plus aucun envoi.';
    });
  const setGuests = (open: boolean) =>
    void run(async () => {
      await requestJson(open ? 'POST' : 'DELETE', `${base}/invites`, open ? { accord: true } : undefined);
      setAskingGuests(false);
      return open ? 'IA ouverte aux invités de la carte.' : 'IA fermée aux invités : ils gardent les suggestions sans IA.';
    });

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
      <h1 id="ia-titre" className="card-title"><span>{CHARLES}</span> · IA et budget</h1>
      <div className="stats-tabs ia-tabs" role="tablist" aria-label="Rubriques IA et budget">
        {TABS.map(([key, label]) => (
          <button key={key} type="button" role="tab" id={`ia-tab-${key}`} aria-selected={tab === key} aria-controls="ia-panneau" onClick={() => choose(key)}>
            {label}
          </button>
        ))}
      </div>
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

 <div role="tabpanel" id="ia-panneau" aria-labelledby={`ia-tab-${tab}`}>
      {tab === 'mois' && (
      <>
      <div className="plus-block ia-pilot ia-charles" data-testid="ia-etat" data-status={state.live.status}>
        <div className="ia-switch-row">
          <Icon name="bow" className="charles-bow" />
          <div>
            <h2>{real && !shared ? `${CHARLES} est coupé pour les deux hôtes` : STATE[state.live.status]}</h2>
            <p className="muted small">{real ? 'Pour vous · accord personnel' : 'Réglage commun aux deux hôtes'}</p>
            <p>
              {state.live.message}{' '}
              {IN_SETTINGS.includes(state.live.status) && (
                <button type="button" className="link" onClick={() => choose('reglages')}>
                  Voir les réglages
                </button>
              )}
            </p>
          </div>
          <button type="button" role="switch" aria-checked={on} aria-label="Utiliser l’IA" className="ia-switch" disabled={busy} onClick={() => (on ? turnOff() : real ? setAsking(!asking) : turnOn())}>
            <span aria-hidden="true">{on ? 'Oui' : 'Non'}</span>
          </button>
        </div>
        {real && !shared && (
          <div className="ia-consent" data-testid="ia-commun">
            <p>
              {on ? 'Votre accord est donné, mais le réglage commun est coupé : rien ne part.' : 'Le réglage commun est coupé : rien ne part, même avec votre accord.'} Le rétablir demande une confirmation récente.
            </p>
            <button type="button" className="btn" disabled={busy} onClick={share}>
              Rétablir pour les deux hôtes
            </button>
          </div>
        )}
        {on && real && shared && (
          <p className="muted small">
            {state.trial.lasting || !state.trial.until
              ? 'Ouverte jusqu’à ce que vous l’éteigniez.'
              : `Ouverte jusqu’à ${new Date(state.trial.until).toLocaleTimeString('fr-CH', { hour: '2-digit', minute: '2-digit' })}, puis refermée seule.`}
          </p>
        )}
        {!on && <p className="muted small">Les conseils sans IA restent disponibles.</p>}
        {asking && !on && (
          <div className="ia-consent" data-testid="ia-accord">
            <p>
              Vos données utiles (fiches, photos, envies, tendances de goût) partiront chez Google, seulement à vos demandes. Pour les invités, c’est un choix séparé. Cet accord vaut pour vous
              seul, {state.trial.lasting ? 'jusqu’à ce que vous l’éteigniez' : `pendant ${state.trial.hours} heures`}.
            </p>
            <div className="row">
              <button type="button" className="btn btn-primary" disabled={busy} onClick={turnOn}>
                J’accepte et j’allume
              </button>
              <button type="button" className="btn" onClick={() => setAsking(false)}>
                Annuler
              </button>
            </div>
          </div>
        )}
      </div>

      {real && state.guests.allowed && (
        <div className="plus-block ia-pilot" data-testid="ia-invites">
          <div className="ia-switch-row">
            <div>
              <h2>IA pour les invités</h2>
              <p>
                {state.guests.active
                  ? 'Vos invités peuvent demander conseil au sommelier IA depuis la carte. Les suggestions sans IA restent affichées d’abord.'
                  : state.guests.on
                    ? 'Choisie, mais en attente : elle ne répond aux invités que si l’IA d’un hôte est allumée.'
                    : 'Fermée : les invités gardent les suggestions de la carte, sans IA.'}
              </p>
            </div>
            <button
              type="button"
              role="switch"
              aria-checked={state.guests.on}
              aria-label="Ouvrir l’IA aux invités"
              className="ia-switch"
              disabled={busy || (!on && !state.guests.on)}
              onClick={() => (state.guests.on ? setGuests(false) : setAskingGuests(!askingGuests))}
            >
              <span aria-hidden="true">{state.guests.on ? 'Oui' : 'Non'}</span>
            </button>
          </div>
          {!on && !state.guests.on && <p className="muted small">Allumez d’abord l’IA pour vous.</p>}
          {askingGuests && on && !state.guests.on && (
            <div className="ia-consent" data-testid="ia-accord-invites">
              <p>
                À leur demande seulement, l’envie écrite par vos invités, leurs choix et les goûts de leur profil s’ils s’en servent partiront chez Google. Jamais leur nom, leur e-mail,
                leurs avis ni leurs dates. Un nom reconnu dans l’envie est retiré, sans garantie pour un texte libre. Leurs demandes comptent dans votre plafond mensuel
                {state.settings.cap_invites_chf === null ? '' : `, pour CHF ${state.settings.cap_invites_chf.toFixed(2)} au plus`}.
              </p>
              <div className="row">
                <button type="button" className="btn btn-primary" disabled={busy} onClick={() => setGuests(true)}>
                  J’accepte et j’ouvre aux invités
                </button>
                <button type="button" className="btn" onClick={() => setAskingGuests(false)}>
                  Annuler
                </button>
              </div>
            </div>
          )}
        </div>
      )}

      <IaDashboard usage={state.usage} />
      <button type="button" className="btn btn-primary ia-wide" onClick={() => choose('historique')}>
        Voir l’historique des mois ›
      </button>
      <RecentCalls calls={state.calls} />
      <p className="muted small">L’IA propose, vous décidez : rien n’est modifié ni publié sans votre validation.</p>
      </>
      )}
      {tab === 'historique' && <IaHistory usage={state.usage} />}
      {tab === 'reglages' && (
      <>

      <form onSubmit={save} id="ia-reglages" className="ia-settings">
        <div className="plus-block ia-engine">
          <p className="muted small">Moteur actuel</p>
          <div className="ia-engine-name">
            <h2>{state.providers.find((p) => p.name === state.settings.provider)?.label ?? state.settings.provider}</h2>
            <span>{state.provider.billable ? 'Facturable' : 'Non facturable'}</span>
          </div>
          {state.provider.unavailable && <p className="small">{state.provider.unavailable}</p>}
          <label className="check">
            <input type="checkbox" checked={form.enabled} onChange={(e) => setForm({ ...form, enabled: e.target.checked })} /> Activer pour les deux hôtes
          </label>
          <p className="muted small">Accords personnels distincts. Le changement prend effet à l’enregistrement.</p>
        </div>

        <h2 className="stats-section">Limites de dépenses</h2>
        <div className="plus-block ia-limits">
          {num('monthly_cap_chf', 'Plafond mensuel global (CHF)', '0.5')}
          {num('job_cap_chf', 'Par demande (CHF)', '0.05')}
          {num('alert_percent', 'Alerte (%)')}
          <p className="muted small">
            Arrêt avant tout dépassement du plafond ; 0 = aucune dépense possible. L’API Gemini réserve 0.15 CHF par demande avant l’envoi, puis garde le coût mesuré et une marge de moitié :
            0.20 par demande suffit.
          </p>
        </div>

        <h2 className="stats-section">Plafonds par usage</h2>
        <div className="plus-block">
          {state.usage.usages.map((u) => {
            const key = usageCapKey(u.key);
            return (
              <label key={u.key} className="field">
                <span>{u.label} (CHF)</span>
                <input
                  type="number"
                  min="0"
                  step="0.5"
                  placeholder="Plafond global"
                  value={form[key] === null ? '' : String(form[key])}
                  onChange={(e) => setForm({ ...form, [key]: e.target.value === '' ? null : Number(e.target.value) })}
                />
              </label>
            );
          })}
          <p className="muted small">Les limites par usage ne s’ajoutent pas au plafond global : elles ne peuvent que restreindre davantage.</p>
        </div>

        <h2 className="stats-section">Limites techniques</h2>
        <div className="plus-block ia-technical">
          {num('daily_jobs', 'Par jour')}
          {num('batch_size', 'Par lot')}
          {num('max_attempts', 'Tentatives')}
        </div>

        <details className="plus-block plus-fold" data-testid="ia-moteurs">
          <summary>
            <h2>Disponibilité et choix des moteurs</h2>
          </summary>
          <label className="field">
            <span>Moteur</span>
            <select value={form.provider} onChange={(e) => setForm({ ...form, provider: e.target.value })}>
              {state.providers.map((p) => (
                <option key={p.name} value={p.name}>
                  {providerLabel(p)}
                </option>
              ))}
            </select>
            <small>
              Un moteur indisponible n’envoie rien ; un moteur facturable reste bloqué par les plafonds ci-dessus. Les moteurs réels sont verrouillés jusqu’à votre validation. Aucun basculement
              automatique d’un moteur à l’autre.
            </small>
          </label>
          <ul className="ia-providers">
            {state.providers.map((p) => (
              <li key={p.name}>
                <strong>{p.label}</strong> : {p.billable ? 'facturable' : 'non facturable'}
                {p.unavailable ? ` — ${p.unavailable}` : ' — disponible'}
              </li>
            ))}
          </ul>
        </details>

        <button className="btn btn-primary ia-wide" type="submit" disabled={busy}>
          Enregistrer les réglages
        </button>
      </form>

      <details className="plus-block plus-fold" data-testid="ia-donnees">
        <summary>
          <h2>Ce qui est envoyé au moteur</h2>
        </summary>
        <p className="muted">Pour chaque demande, et seulement lorsque vous l’envoyez :</p>
        <ul>
          {state.payload.sent.map((f) => (
            <li key={f}>{f}</li>
          ))}
        </ul>
        <p className="muted">{state.payload.photo}</p>
        <h3>Avec le moteur « API Gemini » seulement</h3>
        <ul>
          {state.payload.direct.map((f) => (
            <li key={f}>{f}</li>
          ))}
        </ul>
        <h3>Jamais envoyé</h3>
        <ul>
          {state.payload.never.map((f) => (
            <li key={f}>{f}</li>
          ))}
        </ul>
      </details>

      <details className="plus-block plus-fold" data-testid="ia-jeton" open={token !== null || undefined}>
        <summary>
          <h2>Jeton de la tâche</h2>
        </summary>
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
      </details>
      </>
      )}
      </div>
    </section>
  );
}
