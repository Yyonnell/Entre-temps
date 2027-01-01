import { useCallback, useEffect, useState } from 'react';
import { requestJson } from '../../shared/http';
import { chf } from '../../shared/money';
import { explain } from '../collection/api';
import { IaReview } from './IaReview';

interface Job {
  id: string;
  bottle: { id: string; name: string };
  kind: string;
  status: string;
  provider: string;
  estimated_cost_chf: number;
  actual_cost_chf: number | null;
  error: string | null;
  pending: number;
  visual: boolean;
  /** Attend un envoi, une réponse ou une décision. */
  todo: boolean;
}

interface State {
  engine: { enabled: boolean; label: string; billable: boolean; unavailable: string | null; estimate_chf: number };
  /** En attente ici, et nombre qu'un envoi prendrait maintenant. */
  waiting: number;
  next: number;
  todo_total: number;
  page: number;
  pages: number;
  jobs: Job[];
}

const base = '/gestion/api/ia';
const OPEN = ['en_attente', 'envoye', 'en_cours'];
const STATUS: Record<string, string> = { en_attente: 'À envoyer', envoye: 'Envoyée', en_cours: 'En cours', termine: 'Terminée', echec: 'Échec', annule: 'Annulée' };
const KIND: Record<string, string> = { identification: 'lecture de l’étiquette', audit: 'correction mécanique', completer: 'compléter', verifier: 'vérifier', ameliorer: 'améliorer' };

export interface Launch {
  sent: number;
  failed: number;
  left: number;
  message: string | null;
}
/** Phrase d'un envoi explicite, avec le motif du serveur quand tout n'est pas parti. */
export const launchText = (r: Launch) => `${r.sent} demande(s) envoyée(s), ${r.left} en attente${r.failed ? `, ${r.failed} en échec` : ''}.${r.message ? ` ${r.message}` : ''}`;

/**
 * Demandes et propositions là où elles sont nées (décision 0077) : une fiche, ou toutes dans le contrôle qualité. Envoi,
 * suivi, revue et annulation restent des gestes explicites. Rien à traiter pour une fiche : rien n'est affiché.
 */
export function IaJobs({ bottle, turn = 0, canRequest = false, onChanged, onRetry }: { bottle?: string; turn?: number; canRequest?: boolean; onChanged?: () => void; /** Nouvelle demande après un échec : repasse par l'estimation. */ onRetry?: (bottle: string, kind: string) => void }) {
  const [state, setState] = useState<State | null>(null);
  const [open, setOpen] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [info, setInfo] = useState<string | null>(null);
  const [page, setPage] = useState(1);
  const url = `${base}/demandes?page=${page}${bottle ? `&bottle=${bottle}` : ''}`;

  const load = useCallback(async () => setState(await requestJson<State>('GET', url)), [url]);
  useEffect(() => {
    let alive = true;
    requestJson<State>('GET', url)
      .then((s) => alive && setState(s))
      .catch((e: unknown) => alive && setError(explain(e)));
    return () => {
      alive = false;
    };
  }, [url, turn]);

  const run = async (action: () => Promise<string | void>) => {
    setBusy(true);
    setError(null);
    setInfo(null);
    try {
      setInfo((await action()) ?? null);
    } catch (e) {
      setError(explain(e));
    } finally {
      await load().catch(() => undefined);
      setBusy(false);
    }
  };

  if (!state) return error && !bottle ? <p role="alert">{error}</p> : null;
  const { engine, waiting, next } = state;
  // La demande en cours de revue garde sa place, même une fois sa dernière décision prise.
  const todo = state.jobs.filter((j) => j.todo || j.id === open);
  const done = state.jobs.filter((j) => !j.todo && j.id !== open);
  const request = canRequest && bottle && engine.enabled && !engine.unavailable && !todo.some((j) => j.kind === 'identification');
  if (bottle && state.jobs.length === 0 && !request) return null;

  const send = (scope: { bottle?: string; jobs?: string[] }) => requestJson<Launch>('POST', `${base}/envois`, scope).then(launchText);
  const row = (j: Job) => (
    <li key={j.id} data-testid="ia-demande">
      <p>
        {!bottle && (
          <>
            <a href={`/gestion/collection?fiche=${j.bottle.id}`}>{j.bottle.name}</a> ·{' '}
          </>
        )}
        {KIND[j.kind] ?? j.kind} · {STATUS[j.status] ?? j.status}
        {j.estimated_cost_chf > 0 && ` · au plus ${chf(j.estimated_cost_chf)}`}
        {j.pending > 0 && ` · ${j.pending} proposition(s) à revoir`}
        {j.visual && ' · visuel à valider'}
      </p>
      {j.error && <p className="ia-error">{j.error}</p>}
      <p className="ia-actions">
        {(j.pending > 0 || j.visual || open === j.id) && (
          <button className="btn" type="button" aria-expanded={open === j.id} onClick={() => setOpen(open === j.id ? null : j.id)}>
            {open === j.id ? 'Fermer la revue' : bottle ? 'Revoir' : 'Revoir les propositions'}
          </button>
        )}
        {!bottle && j.status === 'en_attente' && (
          <button
            className="btn"
            type="button"
            disabled={busy || !engine.enabled || Boolean(engine.unavailable) || next === 0}
            onClick={() => void run(() => requestJson<Launch>('POST', `${base}/envois`, { jobs: [j.id] }).then(launchText))}
          >
            Lancer cette analyse
          </button>
        )}
        {j.status === 'echec' && onRetry && (
          <button className="btn" type="button" disabled={busy} onClick={() => onRetry(j.bottle.id, j.kind)}>
            Réexaminer et relancer ›
          </button>
        )}
        {OPEN.includes(j.status) && (
          <button className="btn" type="button" disabled={busy} onClick={() => void run(async () => (await requestJson('POST', `${base}/demandes/${j.id}/annulation`), 'Demande annulée.'))}>
            Annuler
          </button>
        )}
      </p>
      {open === j.id && (
        <IaReview
          id={j.id}
          onChanged={() => {
            void load().catch(() => undefined);
            onChanged?.();
          }}
          onNext={bottle ? undefined : () => setOpen(todo.find((x) => x.id !== j.id && x.status === 'termine')?.id ?? null)}
        />
      )}
    </li>
  );

  const reviewable = (j: Job) => j.pending > 0 || j.visual || j.id === open;
  const toReview = todo.filter(reviewable);
  const idle = todo.filter((j) => !reviewable(j) && j.status === 'en_attente');
  const running = todo.filter((j) => !reviewable(j) && j.status !== 'en_attente');
  const group = (title: string, jobs: Job[]) =>
    jobs.length > 0 && (
      <section>
        <h2 className="stats-section ia-group">
          {title} <span className="muted small">{jobs.length}</span>
        </h2>
        <ul className="ia-jobs">{jobs.map(row)}</ul>
      </section>
    );
  const sendAll = (waiting > 0 && (
        <p>
          <button className="btn btn-primary" type="button" disabled={busy || next === 0 || !engine.enabled || Boolean(engine.unavailable)} onClick={() => void run(() => send(bottle ? { bottle } : {}))}>
            Envoyer {next} demande{next > 1 ? 's' : ''}
            {next < waiting && ` sur ${waiting} en attente`}
          </button>{' '}
          <span className="muted small">
            {!engine.enabled ? 'L’IA est coupée.' : (engine.unavailable ?? (next === 0 ? 'Limite du jour atteinte.' : `Moteur : ${engine.label}.`))} {(!engine.enabled || engine.unavailable) && <a href="/gestion/ia">IA et budget</a>}
          </span>
        </p>
      ));

  return (
    <div className="ia-jobs-panel" data-testid="ia-demandes">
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
      {!bottle && todo.length === 0 && <p className="muted">Rien à envoyer ni à revoir.</p>}
      {bottle && sendAll}
      {request && (
        <p>
          <button
            className="btn"
            type="button"
            disabled={busy}
            onClick={() =>
              void run(async () => {
                // Cette lecture seule : les autres demandes de la fiche attendent leur propre envoi.
                const { id } = await requestJson<{ id: string }>('POST', `${base}/demandes`, { bottle, kind: 'identification' });
                return send({ jobs: [id] });
              })
            }
          >
            Lire l’étiquette avec l’IA
          </button>{' '}
          <span className="muted small">{engine.billable ? `Un appel, ${chf(engine.estimate_chf)} réservés au plus.` : `Moteur : ${engine.label}.`} Rien n’est modifié sans vous.</span>
        </p>
      )}
      {bottle && todo.length > 0 && <ul className="ia-jobs">{todo.map(row)}</ul>}
      {!bottle && (
        <>
          {group('À valider', toReview)}
          {group('Analyses en cours', running)}
          {(idle.length > 0 || waiting > 0) && (
            <details className="offer-card advice-more" open data-testid="non-lancees">
              <summary>Analyses non lancées ({Math.max(waiting, idle.length)})</summary>
              {sendAll}
              <ul className="ia-jobs">{idle.map(row)}</ul>
            </details>
          )}
        </>
      )}
      {state.pages > 1 && (
        <nav className="row" aria-label="Demandes à traiter">
          <button className="btn" type="button" disabled={busy || state.page <= 1} onClick={() => setPage(state.page - 1)}>
            Plus récentes
          </button>{' '}
          <span className="muted small">
            Page {state.page} sur {state.pages} · {state.todo_total} à traiter
          </span>{' '}
          <button className="btn" type="button" disabled={busy || state.page >= state.pages} onClick={() => setPage(state.page + 1)}>
            Plus anciennes
          </button>
        </nav>
      )}
      {done.length > 0 && (
        <details className={bottle ? undefined : 'offer-card advice-more'}>
          <summary>{bottle ? 'Demandes closes récentes' : 'Historique des demandes'} ({done.length})</summary>
          <ul className="ia-jobs">{done.map(row)}</ul>
        </details>
      )}
    </div>
  );
}
