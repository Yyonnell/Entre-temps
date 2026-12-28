import { useCallback, useEffect, useMemo, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { AromaScales, perceptionText } from '../shared/AromaScales';
import { HttpError } from '../shared/http';
import { eventError, eventsApi, glassLabel, openEvent, type EventDetail, type EventsAccess, type EventSummary, type Glass, type GlassOpinion } from './events';
import { isGuestChanged, RATING_LABELS, type Identity } from './notebook';
import { AccountAccess } from './SaveDrafts';
import type { RefItem } from './types';
import { unfinished } from './unfinished';

const STATUS: Record<EventSummary['status'], string> = { brouillon: 'Bientôt', en_cours: 'En cours', terminee: 'Terminée' };

/** Un verre : appréciation facultative pendant la dégustation, ajout au carnet une fois dévoilé. */
function GlassRow({ draftKey, glass, axes, open, busy, onRate, onAdd, onOpen }: {
  /** Repère de la saisie en cours, retrouvée en revenant sur la dégustation. */
  draftKey: string;
  glass: Glass;
  axes: RefItem[];
  open: boolean;
  busy: boolean;
  onRate: (opinion: GlassOpinion) => void;
  /** Absent sans compte : l'enregistrement est proposé une fois, à la fin. */
  onAdd: (() => void) | null;
  onOpen: (id: string) => void;
}) {
  const saved = useMemo<GlassOpinion>(() => ({ rating: glass.rating, comment: glass.comment ?? '', perceptions: glass.perceptions }), [glass]);
  const [opinion, setOpinion] = useState<GlassOpinion>(() => unfinished.get<GlassOpinion>(draftKey) ?? saved);
  const { rating, comment, perceptions } = opinion;
  const patch = (p: Partial<GlassOpinion>) => setOpinion((o) => ({ ...o, ...p }));
  useEffect(() => unfinished.track(draftKey, opinion, saved), [draftKey, opinion, saved]);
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
      {glass.skipped ? (
        <p className="muted small">
          Pas goûté.{' '}
          {open && (
            <button type="button" className="link" disabled={busy} onClick={() => onRate(opinion)}>
              Finalement goûté
            </button>
          )}
        </p>
      ) : open ? (
        <div className="event-rate">
          <label className="field">
            <span>Ton appréciation</span>
            <select value={rating ?? ''} onChange={(e) => patch({ rating: e.target.value === '' ? null : Number(e.target.value) })}>
              <option value="">Sans note</option>
              {Object.entries(RATING_LABELS).map(([v, label]) => (
                <option key={v} value={v}>
                  {label}
                </option>
              ))}
            </select>
          </label>
          <AromaScales axes={axes} value={perceptions} onChange={(p) => patch({ perceptions: p })} />
          <label className="field">
            <span>Commentaire</span>
            <input type="text" maxLength={1000} value={comment} onChange={(e) => patch({ comment: e.target.value })} />
          </label>
          <div className="event-actions">
            <button type="button" className="btn" disabled={busy} onClick={() => onRate(opinion)}>
              Enregistrer
            </button>
            {glass.rating === null && glass.comment === null && !glass.in_notebook && (
              <button
                type="button"
                className="link"
                disabled={busy}
                onClick={() => {
                  const empty = { rating: null, comment: '', perceptions: {} };
                  setOpinion(empty);
                  onRate({ ...empty, tasted: false });
                }}
              >
                Pas goûté
              </button>
            )}
          </div>
        </div>
      ) : (
        <>
          {glass.rating !== null && <p className="muted small">Ton appréciation : {RATING_LABELS[glass.rating]}</p>}
          {perceptionText(glass.perceptions, axes) && <p className="muted small">Perçu : {perceptionText(glass.perceptions, axes)}</p>}
        </>
      )}
      {glass.results && (
        <p className="muted small" data-testid="resultats">
          Groupe : {glass.results.count} appréciation(s)
          {glass.results.average !== null ? `, moyenne ${glass.results.average.toFixed(1)} / 5` : ''}
          {glass.results.favourites ? `, ${glass.results.favourites} coup(s) de cœur` : ''}
        </p>
      )}
      {onAdd && glass.revealed && glass.can_add && (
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

/** Prénom facultatif d'un participant sans compte, pour que l'hôte le reconnaisse. */
function NameForm({ event }: { event: EventDetail }) {
  const [name, setName] = useState(event.name ?? '');
  const [message, setMessage] = useState<{ text: string; error: boolean } | null>(null);
  const submit = (e: FormEvent) => {
    e.preventDefault();
    eventsApi.device
      .rename(event.id, name.trim())
      .then(() => setMessage({ text: 'Prénom enregistré.', error: false }))
      .catch((err: unknown) => setMessage({ text: eventError(err), error: true }));
  };
  return (
    <form className="event-name" onSubmit={submit}>
      <label className="field">
        <span>Ton prénom pour ton hôte (facultatif)</span>
        <input autoComplete="given-name" maxLength={60} value={name} onChange={(e) => setName(e.target.value)} />
      </label>
      <button type="submit" className="btn">
        Valider
      </button>
      {message && <p role={message.error ? 'alert' : 'status'}>{message.text}</p>}
    </form>
  );
}

/**
 * Dégustations organisées (lot 6e-2, décision 0062), dans Mon carnet ou ouvertes par le seul QR : rejoindre, apprécier
 * chaque verre, retrouver les résultats du groupe. À la fin, les verres servis rejoignent d'eux-mêmes le carnet
 * d'un invité identifié (décision 0067) ; sans compte, seulement sur demande.
 */
export function OrganisedTastings({ ownerRef, joinToken, onJoined, onOpen, onStale, onNotebookChange, onIdentity, saving, onSaving, join }: {
  /** Invité identifié ; null : participations de ce seul appareil. */
  ownerRef: string | null;
  joinToken: string | null;
  onJoined: () => void;
  onOpen: (id: string) => void;
  onStale: () => void;
  onNotebookChange: () => void;
  onIdentity: (i: Identity) => void;
  /** Dégustation de cet appareil à enregistrer : l'invité vient de le demander en s'identifiant depuis elle. */
  saving: string | null;
  onSaving: (id: string | null) => void;
  /** Bouton « Rejoindre une dégustation ». */
  join: ReactNode;
}) {
  const [events, setEvents] = useState<EventSummary[] | null>(null);
  const [current, setCurrentState] = useState<EventDetail | null>(null);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<string | null>(null);
  const [saved, setSaved] = useState(false);
  /** Inscription ou connexion demandée pour enregistrer la dégustation affichée. */
  const [identifying, setIdentifying] = useState(false);
  const joined = useRef<string | null>(null);
  const account = useMemo(() => (ownerRef === null ? null : eventsApi.account(ownerRef)), [ownerRef]);
  const api: EventsAccess = account ?? eventsApi.device;
  /** Une participation sans compte se lit et se modifie par l'appareil, même carnet ouvert. */
  const accessTo = useCallback((e: EventSummary): EventsAccess => (e.account ? api : eventsApi.device), [api]);
  // Réponses d'un précédent invité ignorées : le composant est aussi recréé à chaque changement d'identité.
  const alive = useRef(true);
  useEffect(() => {
    alive.current = true;
    return () => {
      alive.current = false;
    };
  }, []);
  const change = useRef(onNotebookChange);
  useEffect(() => {
    change.current = onNotebookChange;
  });
  const noted = useRef<string | null>(null);
  const setCurrent = useCallback((event: EventDetail | null) => {
    if (!alive.current) return;
    openEvent.set(event && event.status !== 'terminee' ? event.id : null);
    setCurrentState(event);
    // Dégustation finie : ses verres viennent d'entrer dans le carnet, relu une fois.
    if (event?.account && event.status === 'terminee' && noted.current !== event.id) {
      noted.current = event.id;
      change.current();
    }
  }, []);

  const run = useCallback(
    async (action: () => Promise<void>) => {
      setBusy(true);
      setMessage(null);
      try {
        await action();
      } catch (e) {
        if (!alive.current) return;
        setMessage(eventError(e));
        if (e instanceof HttpError && e.status === 403) setCurrent(null);
        if (isGuestChanged(e)) onStale();
      } finally {
        setBusy(false);
      }
    },
    [onStale, setCurrent],
  );

  const save = useCallback(
    async (e: EventSummary) => {
      if (!account) return;
      setCurrent((await (e.account ? account.allToNotebook(e.id) : account.deviceToNotebook(e.id))).event);
      if (alive.current) setSaved(true);
      change.current();
    },
    [account, setCurrent],
  );

  // Reprise au premier affichage : QR lu, dégustation à enregistrer après identification, ou dernière ouverte.
  const start = useRef<string | null>(saving ?? openEvent.get());
  const pending = useRef(saving);
  useEffect(() => {
    if (joined.current !== null) {
      // Jeton consommé par la page parente : la liste vient d'être lue, un éventuel refus reste affiché.
      if (joinToken === null) joined.current = null;
      if (joinToken === null || joinToken === joined.current) return;
    }
    void run(async () => {
      let refused: unknown = null;
      if (joinToken) {
        joined.current = joinToken;
        try {
          setCurrent((await api.join(joinToken)).event);
          start.current = null;
        } catch (e) {
          refused = e;
        }
        onJoined();
      }
      const list = (await api.list()).events;
      if (!alive.current) return;
      setEvents(list);
      if (refused) throw refused;
      const again = start.current;
      start.current = null;
      const toSave = account && pending.current !== null;
      if (toSave) {
        pending.current = null;
        onSaving(null);
      }
      // Même événement avec et sans compte : à enregistrer, celle de l'appareil ; sinon celle du compte, listée d'abord.
      const found = list.find((e) => e.id === again && (!toSave || !e.account));
      if (!found) return;
      if (toSave) await save(found);
      else setCurrent((await accessTo(found).show(found.id)).event);
    });
  }, [api, accessTo, account, joinToken, onJoined, onSaving, run, save, setCurrent]);

  if (events === null && !message) return null;
  // Carnet ouvert ailleurs, pas encore reconnu par la page : lecture seule le temps de le retrouver.
  const editable = current !== null && (!current.account || account !== null);
  const toKeep = current?.glasses.some((g) => g.revealed && g.can_add && !g.in_notebook && !g.skipped);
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
            <button
              type="button"
              className="link"
              onClick={() => {
                setIdentifying(false);
                setSaved(false);
                setCurrent(null);
              }}
            >
              ← Toutes les dégustations
            </button>
          </p>
          <h2>{current.title}</h2>
          <p className="muted small">
            {STATUS[current.status]} · {current.participants} participant(s)
            {current.status === 'brouillon' ? ' · les appréciations s’ouvriront au début de la dégustation' : ''}
          </p>
          {account && !current.account && (
            <p className="muted small" data-testid="sans-compte">
              Participation de cet appareil, sans compte : elle n’est pas reliée à ton carnet.
            </p>
          )}
          {current.status === 'terminee' && toKeep && !saved && (
            <div className="event-save" data-testid="enregistrer-degustation">
              {account || !identifying ? (
                <>
                  <button type="button" className="btn btn-primary" disabled={busy} onClick={() => (account ? void run(() => save(current)) : setIdentifying(true))}>
                    Enregistrer cette dégustation dans Mon carnet
                  </button>
                  {!current.account && <p className="muted small">Copie privée de tes verres dégustés ici. Ton hôte n’en est pas informé.</p>}
                </>
              ) : (
                <>
                  <h3>Enregistrer dans Mon carnet</h3>
                  <AccountAccess
                    initial="register"
                    idPrefix="degustation"
                    linkMinutes={15}
                    onIdentity={(i) => {
                      onSaving(current.id);
                      onIdentity(i);
                    }}
                  />
                </>
              )}
            </div>
          )}
          {saved && (
            <p className="notice" role="status">
              Cette dégustation est dans ton carnet.
            </p>
          )}
          {!current.account && current.status !== 'terminee' && <NameForm key={current.id} event={current} />}
          <ol className="event-glasses">
            {current.glasses.map((g) => (
              <GlassRow
                key={`${g.position}-${g.revealed}`}
                draftKey={`verre:${current.account ? 'compte' : 'appareil'}:${current.id}:${g.position}`}
                glass={g}
                axes={current.axes}
                open={current.status === 'en_cours' && editable}
                busy={busy}
                onOpen={onOpen}
                onRate={(opinion) => void run(async () => setCurrent((await accessTo(current).rate(current.id, g.position, opinion)).event))}
                onAdd={
                  account && current.account
                    ? () =>
                        void run(async () => {
                          setCurrent((await account.toNotebook(current.id, g.position)).event);
                          onNotebookChange();
                        })
                    : null
                }
              />
            ))}
          </ol>
          <button type="button" className="link" disabled={busy} onClick={() => void run(async () => setCurrent((await accessTo(current).show(current.id)).event))}>
            Actualiser
          </button>
        </div>
      ) : events && events.length > 0 ? (
        <ul className="event-list">
          {events.map((e) => (
            <li key={`${e.id}-${e.account}`}>
              <button type="button" className="link" onClick={() => void run(async () => setCurrent((await accessTo(e).show(e.id)).event))}>
                {e.title}
              </button>
              <span className="muted">
                {' '}
                · {STATUS[e.status]}
                {e.invited ? ' · invitation' : ''}
                {account && !e.account ? ' · sur cet appareil, sans compte' : ''}
              </span>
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
