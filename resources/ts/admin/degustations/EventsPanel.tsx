import { useCallback, useEffect, useState } from 'react';
import { requestJson } from '../../shared/http';
import { navigate, usePath } from '../router';
import { EventDashboard } from './EventDashboard';
import { EventWizard, INFOS } from './EventWizard';
import { base, eventDate, explain, MODE_LABELS, STATUS_LABELS, type EventsState, type HostedEvent, type Run } from './types';

const HOME = '/gestion/degustations';

/**
 * Dégustations invitées (décision 0068) : la liste, la préparation en quatre étapes et le tableau de bord de chaque
 * soirée, chacun à son adresse pour que le retour du navigateur et la confirmation d'identité y ramènent.
 */
export function EventsPanel() {
  const id = usePath().slice(HOME.length).replace(/^\/|\/$/g, '');
  const isNew = id === 'nouvelle';
  const [list, setList] = useState<EventsState | null>(null);
  const [open, setOpen] = useState<HostedEvent | null>(null);
  /** Étape de préparation ouverte, pour cette dégustation seulement. */
  const [preparing, setPreparing] = useState<{ id: string; step: number } | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const load = useCallback(() => {
    requestJson<EventsState>('GET', base)
      .then(setList)
      .catch(() => setError('Dégustations indisponibles.'));
  }, []);
  useEffect(load, [load]);
  useEffect(() => {
    if (id === '' || isNew) return;
    let current = true;
    requestJson<{ event: HostedEvent }>('GET', `${base}/${id}`)
      .then((r) => current && setOpen(r.event))
      .catch(() => current && setError('Dégustation indisponible.'));
    return () => {
      current = false;
    };
  }, [id, isNew]);

  const run: Run = async (action) => {
    setBusy(true);
    setError(null);
    try {
      const { event } = await action();
      if (event) {
        setOpen(event);
        if (isNew) {
          // Brouillon créé : la préparation continue à son adresse, sans repasser par « nouvelle » au retour.
          setPreparing({ id: event.id, step: INFOS });
          history.replaceState(null, '', `${HOME}/${event.id}`);
          window.dispatchEvent(new Event('gestion:navigate'));
        }
      }
      load();
      return true;
    } catch (e) {
      setError(explain(e));
      return false;
    } finally {
      setBusy(false);
    }
  };
  const go = (path: string) => {
    setError(null);
    navigate(path);
  };

  const event = open?.id === id ? open : null;
  const wizard = isNew || (event !== null && preparing?.id === event.id);

  // Soirée en cours : participants et progression relus toutes les quelques secondes, page visible et sans geste en vol.
  const live = event?.status === 'en_cours' && !wizard && !busy ? event.id : null;
  useEffect(() => {
    if (live === null) return;
    let current = true;
    const read = () => {
      if (document.visibilityState !== 'visible') return;
      requestJson<{ event: HostedEvent }>('GET', `${base}/${live}`)
        .then((r) => current && setOpen(r.event))
        .catch(() => undefined);
    };
    const timer = window.setInterval(read, 6000);
    document.addEventListener('visibilitychange', read);
    return () => {
      current = false;
      window.clearInterval(timer);
      document.removeEventListener('visibilitychange', read);
    };
  }, [live]);
  const alert = error && (
    <p className="error" role="alert">
      {error}
    </p>
  );
  if (!list || (id !== '' && !isNew && !event)) return alert || <p>Chargement…</p>;
  if (wizard) {
    return <EventWizard event={event} list={list} initial={preparing?.step ?? INFOS} busy={busy} error={error} run={run} onDone={() => setPreparing(null)} />;
  }
  if (event) {
    return (
      <>
        {alert}
        <EventDashboard
          key={event.id}
          event={event}
          busy={busy}
          run={run}
          onEdit={(step) => setPreparing({ id: event.id, step })}
          onDuplicated={(copy, leftOut) => {
            setOpen(copy);
            setPreparing({ id: copy.id, step: INFOS });
            load();
            go(`${HOME}/${copy.id}`);
            if (leftOut > 0) setError(`${leftOut} bouteille(s) plus disponible(s), non reprise(s).`);
          }}
          onDeleted={() => go(HOME)}
        />
      </>
    );
  }

  return (
    <div className="events" data-testid="degustations-organisees">
      {alert}
      <button type="button" className="btn btn-primary" onClick={() => go(`${HOME}/nouvelle`)}>
        Nouvelle dégustation
      </button>
      {list.events.length === 0 ? (
        <p className="muted">Aucune dégustation pour l’instant.</p>
      ) : (
        <ul className="plain-list events-list">
          {list.events.map((e) => (
            <li key={e.id}>
              <button type="button" onClick={() => go(`${HOME}/${e.id}`)}>
                <strong>{e.title}</strong>
                <span className={`event-status ${e.status}`}>{STATUS_LABELS[e.status]}</span>
                <small className="muted">
                  {eventDate(e.held_on)} · {MODE_LABELS[e.mode]} · {e.bottles ?? 0} bouteille(s)
                </small>
              </button>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
