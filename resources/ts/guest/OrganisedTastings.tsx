import { useCallback, useEffect, useMemo, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { HttpError } from '../shared/http';
import { plural } from '../shared/tasting';
import { eventError, eventsApi, openEvent, visitKey, type EventDetail, type EventsAccess, type EventSummary } from './events';
import { Glasses } from './Glasses';
import { isGuestChanged, type Identity } from './notebook';
import { formatDate } from './notebookOps';
import { AccountAccess } from './SaveDrafts';

/** Écart entre deux lectures pendant la dégustation. */
const FOLLOW_MS = 6000;

/** Participation introuvable à l'ouverture : accès retiré par l'hôte, ou dégustation supprimée. */
const GONE = 'Cette dégustation n’est plus accessible.';

const STATUS: Record<EventSummary['status'], string> = { brouillon: 'Bientôt', en_cours: 'En cours', terminee: 'Terminée' };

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
 * Dégustation organisée (lot 6e-2, décision 0062), en fenêtre au-dessus de Mon carnet ou ouverte par le seul QR : rejoindre, apprécier
 * chaque verre, retrouver les résultats du groupe. À la fin, les verres servis rejoignent d'eux-mêmes le carnet
 * d'un invité identifié (décision 0067) ; sans compte, seulement sur demande.
 */
export function OrganisedTastings({ ownerRef, joinToken, onJoined, onOpen, onStale, onNotebookChange, onIdentity, saving, onSaving, choice, onComplete }: {
  /** Ses verres servis encore sans avis, dans Mon carnet ; absent quand la carte n'est pas ouverte. */
  onComplete?: () => void;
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
  /**
   * Hors du carnet (QR seul, carte fermée) : les participations de l'appareil se choisissent ici, avec ce bouton pour en
   * rejoindre une autre. Absent dans la fenêtre du carnet, qui n'ouvre qu'une dégustation désignée.
   */
  choice?: ReactNode;
}) {
  const [events, setEvents] = useState<EventSummary[]>([]);
  /** Ouverture en cours : rien d'autre qu'une attente n'est montré. */
  const [opening, setOpening] = useState(true);
  const [attempt, setAttempt] = useState(0);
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
    openEvent.set(event && visitKey(event), event?.status === 'terminee');
    setCurrentState((was) => (JSON.stringify(was) === JSON.stringify(event) ? was : event));
    // Dégustation finie : ses verres viennent d'entrer dans le carnet, relu une fois.
    if (event?.account && event.status === 'terminee' && noted.current !== event.id) {
      noted.current = event.id;
      change.current();
    }
  }, []);

  /** Numéro du dernier geste : une lecture partie avant lui n'écrase pas son résultat. */
  const turn = useRef(0);
  const run = useCallback(
    async (action: () => Promise<void>) => {
      turn.current += 1;
      setBusy(true);
      setMessage(null);
      try {
        await action();
      } catch (e) {
        if (!alive.current) return;
        setMessage(e instanceof Error && e.message === GONE ? GONE : eventError(e));
        if (e instanceof HttpError && e.status === 403) setCurrent(null);
        if (isGuestChanged(e)) onStale();
      } finally {
        turn.current += 1;
        setBusy(false);
      }
    },
    [onStale, setCurrent],
  );

  // Suivi de l'hôte : relu toutes les quelques secondes, page visible seulement, et dès le retour au premier plan.
  const followed = current?.id ?? null;
  const live = current !== null && current.status !== 'terminee';
  const source = current && accessTo(current);
  useEffect(() => {
    if (followed === null || source === null || busy) return;
    const read = () => {
      if (document.visibilityState !== 'visible') return;
      const at = turn.current;
      source
        .show(followed)
        .then(({ event }) => {
          if (alive.current && at === turn.current) setCurrent(event);
        })
        .catch((e: unknown) => {
          // Réseau absent : l'écran reste tel quel jusqu'à la prochaine lecture. Accès coupé : il se ferme.
          if (alive.current && at === turn.current && e instanceof HttpError && (e.status === 403 || isGuestChanged(e))) void run(() => Promise.reject(e));
        });
    };
    const timer = live ? window.setInterval(read, FOLLOW_MS) : undefined;
    document.addEventListener('visibilitychange', read);
    return () => {
      window.clearInterval(timer);
      document.removeEventListener('visibilitychange', read);
    };
  }, [followed, live, source, busy, run, setCurrent]);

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
  const retry = () => {
    joined.current = null;
    start.current = openEvent.get();
    setOpening(true);
    setAttempt((n) => n + 1);
  };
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
      // Rouvert sans compte : retour direct à la seule dégustation en cours déjà rejointe.
      const running = account === null && again === null && !joinToken && joined.current === null ? list.filter((e) => e.status === 'en_cours' && !e.invited) : [];
      const found = (toSave ? list.find((e) => e.id === again && !e.account) : (list.find((e) => visitKey(e) === again) ?? list.find((e) => visitKey(e) === `${again}:appareil`))) ?? (running.length === 1 ? running[0] : undefined);
      if (!found) {
        if (again !== null) {
          openEvent.set(null);
          throw new Error(GONE);
        }
        return;
      }
      if (toSave) await save(found);
      else setCurrent((await accessTo(found).show(found.id)).event);
    }).finally(() => alive.current && setOpening(false));
  }, [api, accessTo, account, joinToken, attempt, onJoined, onSaving, run, save, setCurrent]);

  // Carnet ouvert ailleurs, pas encore reconnu par la page : lecture seule le temps de le retrouver.
  const editable = current !== null && (!current.account || account !== null);
  const toKeep = !current?.auto_notebook && current?.glasses.some((g) => g.revealed && g.can_add && !g.in_notebook && !g.skipped);
  return (
    <div className="carnet-events" data-testid="degustations-organisees">
      {message && (
        <p className="carnet-error" role="alert">
          {message}
        </p>
      )}
      {current ? (
        <div data-testid="evenement">
          {choice && <p>
            <button
              type="button"
              className="link"
              onClick={() => {
                setIdentifying(false);
                setSaved(false);
                setCurrent(null);
              }}
            >
              ‹ Mes dégustations
            </button>
          </p>}
          <p className="card-title event-title">{current.status === 'terminee' ? <>Ton <span>bilan</span></> : <>La <span>dégustation</span></>}</p>
          <h2>{current.title}</h2>
          <p className="muted small">
            {current.held_on && `${formatDate(current.held_on)} · `}
            {current.mode !== 'classique' && 'À l’aveugle · '}
            {STATUS[current.status]} · {plural(current.participants, 'participant')}
            {current.status === 'brouillon' ? ' · en attente du début' : ''}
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
          <Glasses
            key={`${current.id}-${current.account}`}
            event={current}
            open={current.status === 'en_cours' && editable}
            busy={busy}
            onOpen={onOpen}
            onComplete={onComplete}
            onRate={(glass, opinion) => void run(async () => setCurrent((await accessTo(current).rate(current.id, glass, opinion)).event))}
            onAdd={
              account && current.account && !current.auto_notebook
                ? (glass) =>
                    void run(async () => {
                      setCurrent((await account.toNotebook(current.id, glass)).event);
                      onNotebookChange();
                    })
                : null
            }
          />
          <button type="button" className="link" disabled={busy} onClick={() => void run(async () => setCurrent((await accessTo(current).show(current.id)).event))}>
            Actualiser
          </button>
        </div>
      ) : opening ? (
        <p className="muted evening-wait" role="status">
          Ouverture de la dégustation…
        </p>
      ) : message && openEvent.get() !== null ? (
        <button type="button" className="btn btn-primary" onClick={retry}>
          Réessayer
        </button>
      ) : (
        choice &&
        (events.length > 0 ? (
          <ul className="carnet-now" aria-label="Mes dégustations">
            {events.map((e) => (
              <li key={visitKey(e)} className="amber-card">
                <span className="kicker">
                  {e.invited ? 'Invitation' : STATUS[e.status]}
                  {account && !e.account ? ' · sur cet appareil, sans compte' : ''}
                </span>
                <strong>{e.title}</strong>
                <button type="button" className={e.status === 'en_cours' ? 'btn btn-primary' : 'btn'} aria-label={`Ouvrir ${e.title}`} disabled={busy} onClick={() => void run(async () => setCurrent((await accessTo(e).show(e.id)).event))}>
                  {e.invited ? 'Ouvrir mon invitation' : e.status === 'terminee' ? 'Voir la dégustation' : 'Ouvrir la dégustation'}
                </button>
              </li>
            ))}
          </ul>
        ) : (
          <p className="muted">Aucune dégustation pour l’instant.</p>
        ))
      )}
      {!current && !opening && choice}
    </div>
  );
}
