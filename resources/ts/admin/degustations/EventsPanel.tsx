import { useCallback, useEffect, useState } from 'react';
import { requestJson } from '../../shared/http';
import { navigate, usePath } from '../router';
import { EventDashboard } from './EventDashboard';
import { EventWizard, INFOS } from './EventWizard';
import { ActionMenu } from '../collection/ActionMenu';
import { count } from '../ListTools';
import { todayInZurich } from '../../shared/today';
import { arrange, stageOf, type Stage } from './events';
import { base, eventDate, explain, MODE_LABELS, type EventsState, type HostedEvent, type Run } from './types';

const HOME = '/gestion/degustations';
const GROUPS: [Stage, string][] = [
  ['en_cours', 'En cours'],
  ['a_venir', 'À venir'],
  ['brouillon', 'Brouillons'],
  ['terminee', 'Terminées'],
];
const Title = ({ first, last }: { first: string; last: string }) => (
  <h1 id="degustations-titre" className="card-title">
    {first} <span>{last}</span>
  </h1>
);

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
  if (!list || (id !== '' && !isNew && !event))
    return (
      <>
        <Title first="Dégustations" last="organisées" />
        {alert || <p>Chargement…</p>}
      </>
    );
  if (wizard) {
    return (
      <>
        <Title first="Préparer la" last="dégustation" />
        <EventWizard event={event} list={list} initial={preparing?.step ?? INFOS} busy={busy} error={error} run={run} onDone={() => setPreparing(null)} />
      </>
    );
  }
  if (event) {
    return (
      <>
        <Title first={event.status === 'en_cours' ? 'Piloter la' : event.status === 'terminee' ? 'Bilan de la' : 'Votre'} last="dégustation" />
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
      <Title first="Dégustations" last="organisées" />
      {alert}
      <button type="button" className="btn btn-primary fiche-wide" onClick={() => go(`${HOME}/nouvelle`)}>
        + Nouvelle dégustation
      </button>
      {list.events.length === 0 ? (
        <p className="muted">Aucune dégustation pour l’instant.</p>
      ) : (
        <>
          <label className="field">
            <span className="sr-only">Rechercher une dégustation</span>
            <input type="search" placeholder="Rechercher une dégustation" value={query} onChange={(e) => setQuery(e.target.value)} autoComplete="off" />
          </label>
          <label className="field">
            <span className="sr-only">État</span>
            <select value={stage} onChange={(e) => setStage(e.target.value as Stage | 'toutes')}>
              <option value="toutes">Tous les états</option>
              {GROUPS.map(([key, label]) => (
                <option key={key} value={key}>
                  {label} ({total(key)})
                </option>
              ))}
            </select>
          </label>
          {shown.length === 0 && <p className="muted">Aucune dégustation ne correspond.</p>}
          {GROUPS.map(([key, label]) => {
            const group = shown.filter((e) => e.stage === key);
            if (group.length === 0) return null;
            return (
              <section key={key} className="event-group" aria-labelledby={`groupe-${key}`}>
                <h2 id={`groupe-${key}`}>
                  {label} <span className="muted small">{group.length}</span>
                </h2>
                <ul className="card-list">
                  {group.map((e) => (
                    <li key={e.id} className={`list-card event-card ${key}`} data-testid="degustation-carte">
                      <button type="button" className="event-open" onClick={() => go(`${HOME}/${e.id}`)}>
                        {e.title}
                      </button>
                      <p className="muted small">
                        {e.held_on ? eventDate(e.held_on) : 'Date à définir'} · {e.mode === 'classique' ? MODE_LABELS.classique : MODE_LABELS.aveugle}
                        <br />
                        {count(e.bottles ?? 0, 'bouteille')}
                        {(e.participants ?? 0) > 0 && ` · ${count(e.participants!, 'participant')}`}
                      </p>
                      <div className="list-card-actions">
                        <button type="button" className={key === 'en_cours' ? 'btn btn-primary' : 'btn'} onClick={() => (e.status === 'brouillon' ? prepare(e.id) : go(`${HOME}/${e.id}`))}>
                          {e.status === 'brouillon' ? 'Continuer la préparation' : e.status === 'en_cours' ? 'Gérer la dégustation' : 'Voir le bilan'}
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
              </section>
            );
          })}
        </>
      )}
    </div>
  );
}
