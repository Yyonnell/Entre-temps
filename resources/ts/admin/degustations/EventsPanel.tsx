import { useCallback, useEffect, useState } from 'react';
import { requestJson } from '../../shared/http';
import { navigate, usePath } from '../router';
import { EventDashboard } from './EventDashboard';
import { EventWizard, INFOS } from './EventWizard';
import { ActionMenu } from '../collection/ActionMenu';
import { Choices, count } from '../ListTools';
import { todayInZurich } from '../../shared/today';
import { arrange, STAGE_LABELS, stageOf, type Stage } from './events';
import { base, eventDate, explain, MODE_LABELS, type EventsState, type HostedEvent, type Run } from './types';

const HOME = '/gestion/degustations';

/**
 * Dégustations organisées (décisions 0068 et 0090) : la liste, la préparation en quatre étapes et le tableau de bord de chaque
 * soirée, chacun à son adresse pour que le retour du navigateur et la confirmation d'identité y ramènent.
 */
export function EventsPanel() {
  const id = usePath().slice(HOME.length).replace(/^\/|\/$/g, '');
  const isNew = id === 'nouvelle';
  const [list, setList] = useState<EventsState | null>(null);
  const [open, setOpen] = useState<HostedEvent | null>(null);
  /** Étape de préparation ouverte, pour cette dégustation seulement. */
  const [preparing, setPreparing] = useState<{ id: string; step: number } | null>(null);
  const [stage, setStage] = useState<Stage | 'toutes'>('toutes');
  const [query, setQuery] = useState('');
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

  const prepare = (target: string, step = INFOS) => {
    setPreparing({ id: target, step });
    go(`${HOME}/${target}`);
  };
  const duplicated = (copy: HostedEvent, leftOut: number) => {
    setOpen(copy);
    load();
    prepare(copy.id);
    if (leftOut > 0) setError(`${count(leftOut, 'bouteille')} plus disponible${leftOut > 1 ? 's' : ''}, non reprise${leftOut > 1 ? 's' : ''}.`);
  };
  /** Copie : réglages et bouteilles seulement, jamais participants, avis, QR ni accès (vérifié par le serveur). */
  const duplicate = (target: string) => {
    let copy: { event: HostedEvent; left_out: number } | null = null;
    void run(async () => {
      copy = await requestJson<{ event: HostedEvent; left_out: number }>('POST', `${base}/${target}/duplication`);
      return {};
    }).then(() => copy && duplicated(copy.event, copy.left_out));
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
          onDuplicate={() => duplicate(event.id)}
          onDeleted={() => go(HOME)}
        />
      </>
    );
  }

  const today = todayInZurich();
  const shown = arrange(list.events, today, stage, query);
  const total = (s: Stage) => list.events.filter((e) => stageOf(e, today) === s).length;
  return (
    <div className="events" data-testid="degustations-organisees">
      {alert}
      <button type="button" className="btn btn-primary" onClick={() => go(`${HOME}/nouvelle`)}>
        + Nouvelle dégustation
      </button>
      {list.events.length === 0 ? (
        <p className="muted">Aucune dégustation pour l’instant.</p>
      ) : (
        <>
          <label className="field">
            <span>Rechercher une dégustation</span>
            <input type="search" value={query} onChange={(e) => setQuery(e.target.value)} autoComplete="off" />
          </label>
          <Choices
            label="État"
            value={stage}
            options={[
              { key: 'toutes', label: 'Toutes', count: list.events.length },
              { key: 'brouillon', label: 'Brouillons', count: total('brouillon') },
              { key: 'a_venir', label: 'À venir', count: total('a_venir') },
              { key: 'en_cours', label: 'En cours', count: total('en_cours') },
              { key: 'terminee', label: 'Terminées', count: total('terminee') },
            ]}
            onChange={setStage}
          />
          {shown.length === 0 && <p className="muted">Aucune dégustation ne correspond.</p>}
          <ul className="card-list">
            {shown.map((e) => (
              <li key={e.id} className="list-card" data-testid="degustation-carte">
                <div className="list-card-head">
                  <p className="grow">
                    <button type="button" className="link-button" onClick={() => go(`${HOME}/${e.id}`)}>
                      {e.title}
                    </button>
                    <span className="muted small">
                      {eventDate(e.held_on)} · {e.mode === 'classique' ? MODE_LABELS.classique : MODE_LABELS.aveugle}
                    </span>
                    <span className="muted small">
                      {count(e.bottles ?? 0, 'bouteille')}
                      {(e.participants ?? 0) > 0 && ` · ${count(e.participants!, 'participant')}`}
                    </span>
                  </p>
                  <span className={`event-status ${e.stage}`}>{STAGE_LABELS[e.stage]}</span>
                </div>
                <div className="list-card-actions">
                  <button type="button" className="btn" onClick={() => (e.status === 'brouillon' ? prepare(e.id) : go(`${HOME}/${e.id}`))}>
                    {e.status === 'brouillon' ? 'Continuer la préparation' : e.status === 'en_cours' ? 'Gérer' : 'Voir le bilan'}
                  </button>
                  <ActionMenu
                    label={`Autres actions : ${e.title}`}
                    actions={[
                      { label: 'Ouvrir', onClick: () => go(`${HOME}/${e.id}`) },
                      { label: 'Dupliquer', disabled: busy, onClick: () => duplicate(e.id) },
                    ]}
                  />
                </div>
              </li>
            ))}
          </ul>
        </>
      )}
    </div>
  );
}
