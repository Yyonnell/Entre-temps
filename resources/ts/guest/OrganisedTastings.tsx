import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import { eventsApi, glassLabel, type EventDetail, type EventSummary, type Glass } from './events';
import { isGuestChanged, notebookError, RATING_LABELS } from './notebook';
import { unfinished } from './unfinished';

const STATUS: Record<EventSummary['status'], string> = { brouillon: 'Bientôt', en_cours: 'En cours', terminee: 'Terminée' };

/** Un verre : appréciation facultative pendant la dégustation, ajout au carnet une fois dévoilé. */
function GlassRow({ draftKey, glass, open, busy, onRate, onAdd, onOpen }: {
  /** Repère de la saisie en cours, retrouvée en revenant sur la dégustation. */
  draftKey: string;
  glass: Glass;
  open: boolean;
  busy: boolean;
  onRate: (rating: number | null, comment: string) => void;
  onAdd: () => void;
  onOpen: (id: string) => void;
}) {
  const [initial] = useState(() => unfinished.get<{ rating: number | null; comment: string }>(draftKey) ?? { rating: glass.rating, comment: glass.comment ?? '' });
  const [rating, setRating] = useState<number | null>(initial.rating);
  const [comment, setComment] = useState(initial.comment);
  useEffect(
    () => unfinished.track(draftKey, { rating, comment }, { rating: glass.rating, comment: glass.comment ?? '' }),
    [draftKey, rating, comment, glass.rating, glass.comment],
  );
  return (
    <li className="event-glass" data-testid="verre">
      <p>
        {glass.revealed && glass.bottle ? (
          <button type="button" className="link" onClick={() => onOpen(glass.bottle!)}>
            {glassLabel(glass)}
          </button>
        ) : (
          <strong>{glassLabel(glass)}</strong>
        )}
        {!glass.revealed && <span className="muted"> · à découvrir</span>}
      </p>
      {open ? (
        <div className="event-rate">
          <label className="field">
            <span>Ton appréciation</span>
            <select value={rating ?? ''} onChange={(e) => setRating(e.target.value === '' ? null : Number(e.target.value))}>
              <option value="">Sans note</option>
              {Object.entries(RATING_LABELS).map(([v, label]) => (
                <option key={v} value={v}>
                  {label}
                </option>
              ))}
            </select>
          </label>
          <label className="field">
            <span>Commentaire</span>
            <input type="text" maxLength={1000} value={comment} onChange={(e) => setComment(e.target.value)} />
          </label>
          <button type="button" className="btn" disabled={busy} onClick={() => onRate(rating, comment)}>
            Enregistrer
          </button>
        </div>
      ) : (
        glass.rating !== null && <p className="muted small">Ton appréciation : {RATING_LABELS[glass.rating]}</p>
      )}
      {glass.results && (
        <p className="muted small" data-testid="resultats">
          Groupe : {glass.results.count} appréciation(s)
          {glass.results.average !== null ? `, moyenne ${glass.results.average.toFixed(1)} / 5` : ''}
          {glass.results.favourites ? `, ${glass.results.favourites} coup(s) de cœur` : ''}
        </p>
      )}
      {glass.revealed && glass.can_add && (
        glass.in_notebook ? (
          <p className="muted small">Dans ton carnet.</p>
        ) : (
          <button type="button" className="link" disabled={busy} onClick={onAdd}>
            Ajouter à mon carnet
          </button>
        )
      )}
    </li>
  );
}

/**
 * « Dégustations organisées » dans Mon carnet (lot 6e-2) : rejoindre par le lien dédié, apprécier
 * chaque verre, retrouver les résultats du groupe. Rien n'entre dans le carnet sans action explicite.
 */
export function OrganisedTastings({ ownerRef, joinToken, onJoined, onOpen, onStale, onNotebookChange, join }: {
  ownerRef: string;
  joinToken: string | null;
  onJoined: () => void;
  onOpen: (id: string) => void;
  onStale: () => void;
  onNotebookChange: () => void;
  /** Bouton « Rejoindre une dégustation ». */
  join: ReactNode;
}) {
  const [events, setEvents] = useState<EventSummary[] | null>(null);
  const [current, setCurrent] = useState<EventDetail | null>(null);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<string | null>(null);
  const joined = useRef<string | null>(null);
  // Réponses d'un précédent invité ignorées : le composant est aussi recréé à chaque changement d'identité.
  const alive = useRef(true);
  useEffect(() => {
    alive.current = true;
    return () => {
      alive.current = false;
    };
  }, []);
  const keep = <T,>(set: (v: T) => void) => (v: T) => {
    if (alive.current) set(v);
  };

  const run = useCallback(
    async (action: () => Promise<void>) => {
      setBusy(true);
      setMessage(null);
      try {
        await action();
      } catch (e) {
        setMessage(notebookError(e));
        if (isGuestChanged(e)) onStale();
      } finally {
        setBusy(false);
      }
    },
    [onStale],
  );

  useEffect(() => {
    void run(async () => {
      if (joinToken && joined.current !== joinToken) {
        joined.current = joinToken;
        try {
          keep(setCurrent)((await eventsApi.join(ownerRef, joinToken)).event);
        } finally {
          onJoined();
        }
      }
      keep(setEvents)((await eventsApi.list(ownerRef)).events);
    });
  }, [ownerRef, joinToken, onJoined, run]);

  if (events === null && !message) return null;
  return (
    <div className="carnet-events" data-testid="degustations-organisees">
      {message && (
        <p className="carnet-error" role="alert">
          {message}
        </p>
      )}
      {current ? (
        <div data-testid="evenement">
          <p>
            <button type="button" className="link" onClick={() => setCurrent(null)}>
              ← Toutes les dégustations
            </button>
          </p>
          <h2>{current.title}</h2>
          <p className="muted small">
            {STATUS[current.status]} · {current.participants} participant(s)
            {current.status === 'brouillon' ? ' · les appréciations s’ouvriront au début de la dégustation' : ''}
          </p>
          <ol className="event-glasses">
            {current.glasses.map((g) => (
              <GlassRow
                key={`${g.position}-${g.revealed}`}
                draftKey={`verre:${current.id}:${g.position}`}
                glass={g}
                open={current.status === 'en_cours'}
                busy={busy}
                onOpen={onOpen}
                onRate={(rating, comment) => void run(async () => setCurrent((await eventsApi.rate(ownerRef, current.id, g.position, rating, comment)).event))}
                onAdd={() =>
                  void run(async () => {
                    setCurrent((await eventsApi.toNotebook(ownerRef, current.id, g.position)).event);
                    onNotebookChange();
                  })
                }
              />
            ))}
          </ol>
          <button type="button" className="link" disabled={busy} onClick={() => void run(async () => setCurrent((await eventsApi.show(ownerRef, current.id)).event))}>
            Actualiser
          </button>
        </div>
      ) : events && events.length > 0 ? (
        <ul className="event-list">
          {events.map((e) => (
            <li key={e.id}>
              <button type="button" className="link" onClick={() => void run(async () => setCurrent((await eventsApi.show(ownerRef, e.id)).event))}>
                {e.title}
              </button>
              <span className="muted"> · {STATUS[e.status]}</span>
            </li>
          ))}
        </ul>
      ) : (
        <p className="muted">Aucune dégustation pour l’instant.</p>
      )}
      {!current && join}
    </div>
  );
}
