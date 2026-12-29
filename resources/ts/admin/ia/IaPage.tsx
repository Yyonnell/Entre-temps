import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { HttpError, requestJson } from '../../shared/http';
import { api, explain, type Meta, type Row } from '../collection/api';
import { IaReview } from './IaReview';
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
  usage: {
    month_spent_chf: number;
    month_estimated_chf: number;
    month_measured_chf: number;
    monthly_cap_chf: number;
    alert: boolean;
    reached: boolean;
    remaining_chf: number;
    jobs_today: number;
    daily_jobs: number;
    usages: { key: string; label: string; cap_chf: number | null; spent_chf: number }[];
  };
  live: LiveState;
  calls: { at: string; usage: string; outcome: string; reserved_chf: number; measured_chf: number | null }[];
  trial: { until: string | null; mine: boolean; hours: number };
  payload: { sent: string[]; photo: string; direct: string[]; never: string[] };
  tokens: { id: number; name: string; last_used_at: string | null; created_at: string }[];
  jobs: Job[];
}

const base = '/gestion/api/ia';
const chf = (n: number) => `${n.toLocaleString('fr-CH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}\u00a0CHF`;
/** Un appel mesuré coûte souvent une fraction de centime : ne jamais l'afficher comme nul. */
const fine = (n: number) => (n > 0 && n < 0.01 ? 'moins de 0.01\u00a0CHF' : chf(n));

/** Où agir selon l'obstacle (décision 0070). */
const FIX: Partial<Record<LiveState['status'], { href: string; label: string }>> = {
  coupee: { href: '#ia-reglages', label: 'Aller aux réglages' },
  simule: { href: '#ia-reglages', label: 'Choisir le moteur' },
  recette: { href: '#ia-recette', label: 'Ouvrir une recette' },
  budget: { href: '#ia-reglages', label: 'Voir les plafonds' },
  jour: { href: '#ia-reglages', label: 'Voir la limite du jour' },
};
const STATUS: Record<string, string> = {
  en_attente: 'En attente',
  envoye: 'Envoyée',
  en_cours: 'En cours',
  termine: 'Terminée',
  echec: 'Échec',
  annule: 'Annulée',
};
const providerLabel = (p: ProviderInfo) => `${p.label}${p.unavailable ? ' — indisponible' : ''}`;

/** Plus › IA (lot 2a) : interrupteur, moteur, plafonds de coût, jeton de la tâche, file des demandes et propositions. */
/** Libellé du type de demande (identification, audit, actions qualité du lot 6g). */
const KIND: Record<string, string> = { identification: 'identification', audit: 'audit', completer: 'compléter', verifier: 'vérifier', ameliorer: 'améliorer' };

export function IaPage() {
  const [state, setState] = useState<State | null>(null);
  const [form, setForm] = useState<Settings | null>(null);
  const [bottles, setBottles] = useState<Row[]>([]);
  const [bottle, setBottle] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [info, setInfo] = useState<string | null>(null);
  const [token, setToken] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [meta, setMeta] = useState<Meta | null>(null);
  const [category, setCategory] = useState('');
  const [files, setFiles] = useState<File[]>([]);
  const [open, setOpen] = useState<string | null>(null);
  const [agreed, setAgreed] = useState(false);

  const load = useCallback(async () => {
    const s = await requestJson<State>('GET', base);
    setState(s);
    setForm(s.settings);
  }, []);

  useEffect(() => {
    let cancelled = false;
    Promise.all([requestJson<State>('GET', base), api.list('available'), api.meta()])
      .then(([s, list, m]) => {
        if (cancelled) return;
        setState(s);
        setForm(s.settings);
        setBottles(list.bottles);
        setMeta(m);
        setCategory(m.categories.find((c) => c.parent === null)?.key ?? '');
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

  const sendPhotos = () =>
    void run(async () => {
      const body = new FormData();
      files.forEach((f) => body.append('photos[]', f));
      body.append('category', category);
      const response = await fetch(`${base}/photos`, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          Accept: 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
          'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '',
        },
        body,
      });
      const data = (await response.json().catch(() => ({}))) as { created?: unknown[]; errors?: string[] } & Record<string, unknown>;
      if (!response.ok && !(data.created && data.created.length)) throw new HttpError(response.status, null, data);
      setFiles([]);
      const sent = await requestJson<{ sent: number; left: number; message: string | null }>('POST', `${base}/envois`);
      const errors = data.errors?.length ? ` ${data.errors.join(' ')}` : '';
      return `${data.created?.length ?? 0} brouillon(s) créé(s), ${sent.sent} analyse(s) lancée(s), ${sent.left} en attente.${sent.message ? ` ${sent.message}` : ''}${errors}`;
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
      <h1 id="ia-titre">Saisie assistée (IA)</h1>
      <p className="muted">
        L’IA ne fait que <strong>proposer</strong> : rien n’est modifié ni publié sans votre validation. L’ajout manuel reste complet sans IA. Aucune
        identité d’invité, aucun prix d’achat ni aucun commentaire personnel n’est transmis.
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

      <div className="plus-block" data-testid="ia-etat" data-status={state.live.status}>
        <h2>{state.live.status === 'disponible' ? 'IA prête' : 'IA indisponible pour l’instant'}</h2>
        <p>
          {state.live.message} {FIX[state.live.status] && <a href={FIX[state.live.status]?.href}>{FIX[state.live.status]?.label}</a>}
        </p>
        {state.live.status !== 'disponible' && <p className="muted small">Les propositions locales, sans IA, restent utilisables partout.</p>}
      </div>

      <div className="plus-block">
        <h2>Coûts du mois</h2>
        <p>
          Réservé par prudence : <strong>{chf(state.usage.month_spent_chf)}</strong> · mesuré : <strong data-testid="ia-mesure">{fine(state.usage.month_measured_chf)}</strong>
        </p>
        <p className="muted small">
          Chaque appel réserve son coût maximal avant de partir, et c’est ce montant qui compte pour le plafond. Le coût mesuré est indicatif.
        </p>
        <p>
          Plafond {chf(state.usage.monthly_cap_chf)} · demandes envoyées aujourd’hui {state.usage.jobs_today} / {state.usage.daily_jobs}
        </p>
        <p data-testid="ia-reste">
          Reste ce mois-ci : <strong>{chf(state.usage.remaining_chf)}</strong>
        </p>
        {state.usage.reached ? (
          <p role="alert">Plafond mensuel atteint : plus aucun envoi facturable ce mois-ci.</p>
        ) : (
          state.usage.alert && <p role="alert">Seuil d’alerte atteint : aucun envoi facturable au-delà du plafond.</p>
        )}
        <ul data-testid="ia-usages">
          {state.usage.usages.map((u) => (
            <li key={u.key}>
              {u.label} : {chf(u.spent_chf)} · {u.cap_chf === null ? 'pas de plafond propre (plafond global)' : `plafond ${chf(u.cap_chf)}`}
            </li>
          ))}
        </ul>
        <p>
          Moteur actuel : {state.providers.find((p) => p.name === state.settings.provider)?.label ?? state.settings.provider}
          {state.provider.billable ? ' — facturable' : ' — non facturable'}.
        </p>
        {state.provider.unavailable && <p role="alert">{state.provider.unavailable}</p>}
        {state.calls.length > 0 && (
          <details data-testid="ia-appels">
            <summary>Derniers appels</summary>
            <ul>
              {state.calls.map((c, i) => (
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

      <div className="plus-block" id="ia-recette" data-testid="ia-recette">
        <h2>Recette du moteur réel</h2>
        {state.trial.until ? (
          <>
            <p>
              Ouverte jusqu’à <strong>{new Date(state.trial.until).toLocaleTimeString('fr-CH', { hour: '2-digit', minute: '2-digit' })}</strong>. {state.trial.mine ? 'Vos données utiles partent à chacune de vos demandes, jamais celles des invités.' : 'Ouverte par l’autre hôte : vos demandes restent locales.'}
            </p>
            <button
              type="button"
              className="btn"
              disabled={busy}
              onClick={() => void run(async () => (await requestJson('DELETE', `${base}/recette`), 'Recette refermée : plus aucun envoi au moteur réel.'))}
            >
              Refermer maintenant
            </button>
          </>
        ) : (
          <>
            <p className="muted">Fermée : le moteur « API Gemini » ne reçoit rien. Elle se referme seule après {state.trial.hours} heures.</p>
            <label className="check">
              <input type="checkbox" checked={agreed} onChange={(e) => setAgreed(e.target.checked)} /> J’accepte que mes données utiles (fiches, photos, envies, tendances de goût) soient envoyées à Google, sans aucune donnée d’invité
            </label>
            <button
              type="button"
              className="btn"
              disabled={busy || !agreed}
              onClick={() =>
                void run(async () => {
                  await requestJson('POST', `${base}/recette`, { accord: true });
                  setAgreed(false);
                  return 'Recette ouverte.';
                })
              }
            >
              Ouvrir une recette
            </button>
          </>
        )}
      </div>

      <form className="plus-block" id="ia-reglages" onSubmit={save}>
        <h2>Réglages</h2>
        <label className="check">
          <input type="checkbox" checked={form.enabled} onChange={(e) => setForm({ ...form, enabled: e.target.checked })} /> Activer la saisie assistée
        </label>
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
            Un moteur indisponible n’envoie rien ; un moteur facturable reste bloqué par les plafonds ci-dessous (0 CHF par défaut). Les moteurs réels sont verrouillés jusqu’à votre validation.
            Aucun basculement automatique d’un moteur à l’autre.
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
        {num('monthly_cap_chf', 'Plafond mensuel facturable (CHF)', '0.5', 'Arrêt avant tout envoi qui le dépasserait. 0 = aucune dépense possible.')}
        {num('job_cap_chf', 'Plafond par demande (CHF)', '0.05', 'L’API Gemini réserve 0.45 CHF par demande avant l’envoi, son coût maximal : 0.50 convient.')}
        <fieldset className="ia-usage-caps">
          <legend>Plafonds mensuels par usage (facultatifs)</legend>
          <small>Vide : seul le plafond global s’applique. Le plafond global reste toujours vérifié : un plafond par usage ne peut que restreindre davantage.</small>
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
        </fieldset>
        {num('alert_percent', 'Alerte à (% du plafond)')}
        {num('daily_jobs', 'Demandes envoyées au plus par jour')}
        {num('batch_size', 'Bouteilles par envoi groupé')}
        {num('max_attempts', 'Tentatives au plus par demande')}
        <button className="btn" type="submit" disabled={busy}>
          Enregistrer
        </button>
      </form>

      <div className="plus-block">
        <h2>Ajouter par photo</h2>
        <p className="muted">
          Une fiche-brouillon privée par photo (10 au plus), jamais publiée automatiquement, puis une analyse pour chacune. Vous validez ensuite chaque champ et le
          visuel.
        </p>
        <label className="field">
          <span>Photos des bouteilles</span>
          <input type="file" accept="image/jpeg,image/png,image/webp" capture="environment" multiple onChange={(e) => setFiles(Array.from(e.target.files ?? []).slice(0, 10))} />
        </label>
        <label className="field">
          <span>Catégorie provisoire</span>
          <select value={category} onChange={(e) => setCategory(e.target.value)}>
            {(meta?.categories ?? [])
              .filter((c) => c.parent === null)
              .map((c) => (
                <option key={c.key} value={c.key}>
                  {c.label}
                </option>
              ))}
          </select>
        </label>
        <button className="btn btn-primary" type="button" disabled={busy || files.length === 0 || !category || !state.settings.enabled} onClick={sendPhotos}>
          Créer {files.length || ''} brouillon(s) et analyser
        </button>
      </div>

      <div className="plus-block">
        <h2>Audit qualité</h2>
        <p>
          Contrôle gratuit et immédiat de toutes les fiches, sans IA : seules des corrections mécaniques sont proposées (espaces superflus, mention d’âge déduite de l’âge
          saisi). Chacune se valide dans sa revue ; rien n’est modifié sans vous.
        </p>
        <button
          className="btn"
          type="button"
          disabled={busy}
          onClick={() =>
            void run(async () => {
              const r = await requestJson<{ audited: number; with_proposals: number }>('POST', `${base}/audit`, {});
              return `${r.audited} fiche(s) contrôlée(s) : ${r.with_proposals} avec des corrections à revoir (liste des demandes).`;
            })
          }
        >
          Lancer l’audit
        </button>
      </div>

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
                  <strong>{j.bottle.name}</strong> · {KIND[j.kind] ?? j.kind} · {STATUS[j.status] ?? j.status} · {j.provider} · estimé {chf(j.estimated_cost_chf)}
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
                  <p>
                    {j.proposals.filter((p) => p.status === 'proposee').length} proposition(s) en attente sur {j.proposals.length}{' '}
                    <button className="btn" type="button" aria-expanded={open === j.id} onClick={() => setOpen(open === j.id ? null : j.id)}>
                      {open === j.id ? 'Fermer la revue' : 'Revoir'}
                    </button>
                  </p>
                )}
                {open === j.id && (
                  <IaReview
                    id={j.id}
                    onChanged={() => void load()}
                    onNext={() => {
                      const next = state.jobs.find((x) => x.id !== j.id && x.status === 'termine' && x.proposals.some((p) => p.status === 'proposee'));
                      setOpen(next?.id ?? null);
                    }}
                  />
                )}
              </li>
            ))}
          </ul>
        )}
        <p>
          <small>Accepter une proposition l’écrit dans la fiche avec sa source ; la fiche n’est jamais publiée automatiquement.</small>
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
