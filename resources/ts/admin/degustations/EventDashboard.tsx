import { useState } from 'react';
import { HttpError, requestJson } from '../../shared/http';
import { BOTTLES, GUESTS, INFOS, Thumb } from './EventWizard';
import { base, eventDate, LEVEL_LABELS, MODE_LABELS, STATUS_LABELS, updateEvent, type EventItem, type HostedEvent, type Run } from './types';

/** Tableau de bord d'une dégustation (décision 0068) : actions selon son état, QR, participants, progression et résultats. */
export function EventDashboard({ event, busy, run, onEdit, onDuplicated, onDeleted }: {
  event: HostedEvent;
  busy: boolean;
  run: Run;
  onEdit: (step: number) => void;
  onDuplicated: (copy: HostedEvent, /** Références plus disponibles, non reprises. */ leftOut: number) => void;
  onDeleted: () => void;
}) {
  const url = `${base}/${event.id}`;
  const [confirming, setConfirming] = useState<'terminer' | 'supprimer' | null>(null);
  const frozen = event.status === 'terminee';
  const masked = event.mode !== 'classique';
  const setStatus = (status: HostedEvent['status']) => void run(() => updateEvent(event, { status })).then(() => setConfirming(null));
  const duplicate = () => {
    let copy: { event: HostedEvent; left_out: number } | null = null;
    void run(async () => {
      copy = await requestJson<{ event: HostedEvent; left_out: number }>('POST', `${url}/duplication`);
      return {};
    }).then(() => copy && onDuplicated(copy.event, copy.left_out));
  };

  return (
    <div className="event-board" data-testid="degustation-editeur">
      <header>
        <h2>{event.title}</h2>
        <span className={`event-status ${event.status}`}>{STATUS_LABELS[event.status]}</span>
        <p className="muted">{[eventDate(event.held_on), event.theme, MODE_LABELS[event.mode], event.level && LEVEL_LABELS[event.level]].filter(Boolean).join(' · ')}</p>
      </header>

      <div className="board-actions">
        {event.status === 'brouillon' && (
          <button type="button" className="btn btn-primary" disabled={busy || event.items.length === 0} onClick={() => setStatus('en_cours')}>
            Démarrer la dégustation
          </button>
        )}
        {masked && !frozen && event.items.some((i) => !i.revealed) && (
          <button type="button" className={event.status === 'en_cours' ? 'btn btn-primary' : 'btn'} disabled={busy} onClick={() => void run(() => requestJson('POST', `${url}/revelation-suivante`))}>
            Dévoiler la suivante
          </button>
        )}
        {event.status === 'en_cours' && (
          <button type="button" className="btn" disabled={busy} onClick={() => setConfirming('terminer')}>
            Terminer
          </button>
        )}
        <button type="button" className="btn" disabled={busy} onClick={() => onEdit(INFOS)}>
          Modifier
        </button>
        <button type="button" className="btn" disabled={busy} onClick={duplicate}>
          Dupliquer
        </button>
      </div>
      {event.status === 'brouillon' && event.items.length === 0 && <p className="muted">Ajoutez une bouteille pour démarrer.</p>}
      {confirming === 'terminer' && (
        <p className="board-confirm" role="group" aria-label="Terminer la dégustation">
          Terminer dévoile toutes les bouteilles et fige la sélection, sans retour possible.{' '}
          <button type="button" className="btn btn-primary" disabled={busy} onClick={() => setStatus('terminee')}>
            Oui, terminer
          </button>{' '}
          <button type="button" className="link-button" onClick={() => setConfirming(null)}>
            Annuler
          </button>
        </p>
      )}

      <Participation event={event} busy={busy} run={run} onAdd={() => onEdit(GUESTS)} />

      <section aria-labelledby="parcours-titre">
        <div className="recap-head">
          <h3 id="parcours-titre">Bouteilles ({event.items.length})</h3>
          {!frozen && (
            <button type="button" className="link-button" onClick={() => onEdit(BOTTLES)}>
              Modifier les bouteilles
            </button>
          )}
        </div>
        <ol className="board-items">
          {event.items.map((i) => (
            <BoardItem key={i.item} item={i} event={event} masked={masked} busy={busy} run={run} />
          ))}
        </ol>
      </section>

      <div className="board-foot">
        {event.status === 'en_cours' && (
          <button type="button" className="link-button" disabled={busy} onClick={() => setStatus('brouillon')}>
            Remettre en brouillon
          </button>
        )}
        {confirming === 'supprimer' ? (
          <p role="group" aria-label="Supprimer la dégustation">
            Supprimer définitivement « {event.title} » et son parcours ?{' '}
            <button type="button" className="btn" disabled={busy} onClick={() => void run(() => requestJson('DELETE', url)).then((ok) => ok && onDeleted())}>
              Oui, supprimer
            </button>{' '}
            <button type="button" className="link-button" onClick={() => setConfirming(null)}>
              Annuler
            </button>
          </p>
        ) : (
          <button type="button" className="link-button" onClick={() => setConfirming('supprimer')}>
            Supprimer la dégustation
          </button>
        )}
      </div>
    </div>
  );
}

function BoardItem({ item: i, event, masked, busy, run }: { item: EventItem; event: HostedEvent; masked: boolean; busy: boolean; run: Run }) {
  const { results: r } = i;
  const facts = [i.category, i.finished && 'terminée', i.bottle === null && 'retirée de la collection', masked && (i.revealed ? 'dévoilée' : 'masquée pour les invités')];
  return (
    <li data-testid="degustation-reference" data-revealed={i.revealed ? 'oui' : 'non'}>
      <Thumb src={i.thumb} />
      <div>
        {i.position}. <strong>{i.name}</strong>
        <small className="muted">{facts.filter(Boolean).join(' · ')}</small>
        {event.participants > 0 && (
          <span className="board-progress">
            <progress max={event.participants} value={Math.min(i.answered, event.participants)} aria-label={`Évaluations de ${i.name}`} />
            <small className="muted">
              {i.answered} / {event.participants}
            </small>
          </span>
        )}
        {r.count + r.comments.length > 0 && (
          <small className="event-results" data-testid="degustation-resultats">
            {r.count} appréciation(s)
            {r.average !== null ? `, moyenne ${r.average.toFixed(1)} / 5` : ''}
            {r.favourites ? `, ${r.favourites} coup(s) de cœur` : ''}
            {r.comments.length ? ` — « ${r.comments.join(' » · « ')} »` : ''}
          </small>
        )}
        {masked && event.status !== 'terminee' && (
          <button
            type="button"
            className="link-button"
            disabled={busy}
            onClick={() => void run(() => requestJson('PUT', `${base}/${event.id}/bouteilles/${i.item}/revelation`, { revealed: !i.revealed }))}
          >
            {i.revealed ? `Masquer ${i.name}` : `Dévoiler ${i.name}`}
          </button>
        )}
      </div>
    </li>
  );
}

function Participation({ event, busy, run, onAdd }: { event: HostedEvent; busy: boolean; run: Run; onAdd: () => void }) {
  const url = `${base}/${event.id}`;
  const frozen = event.status === 'terminee';
  const [invite, setInvite] = useState<{ url: string; qr: string } | null>(null);
  const createLink = () =>
    void run(async () => {
      try {
        const r = await requestJson<{ url: string; qr: string; event: HostedEvent }>('POST', `${url}/lien`);
        setInvite(r);
        return { event: r.event };
      } catch (e) {
        // 423 : confirmation récente (mot de passe + code) exigée, comme pour les QR de la carte.
        if (!(e instanceof HttpError && e.status === 423)) throw e;
        window.location.assign(`/gestion/confirmer?retour=${encodeURIComponent(`/gestion/degustations/${event.id}`)}`);
        return {};
      }
    });
  const access = (open: boolean) => void run(() => requestJson('PUT', `${url}/acces`, { open })).then(() => setInvite(null));

  return (
    <section data-testid="degustation-participation" aria-labelledby="participation-titre">
      <div className="recap-head">
        <h3 id="participation-titre">{event.participants} participant(s)</h3>
        {!frozen && (
          <button type="button" className="link-button" onClick={onAdd}>
            Ajouter des invités
          </button>
        )}
      </div>
      {!frozen && event.access_open && (
        <div className="board-actions">
          <button type="button" className="btn" disabled={busy} onClick={createLink}>
            {event.link_active ? 'Nouveau QR' : 'Créer le QR'}
          </button>
          {event.link_active && (
            <button type="button" className="link-button" disabled={busy} onClick={() => void run(() => requestJson('DELETE', `${url}/lien`)).then(() => setInvite(null))}>
              Révoquer le QR
            </button>
          )}
        </div>
      )}
      {!frozen && event.link_active && !invite && <p className="muted small">Un QR est actif. Un nouveau QR le remplace.</p>}
      {invite && (
        <div className="event-qr">
          <img alt="QR de participation" src={`data:image/svg+xml;charset=utf-8,${encodeURIComponent(invite.qr)}`} width={220} height={220} />
          <p className="small">
            Affiché une seule fois · <code>{invite.url}</code>
          </p>
        </div>
      )}
      {event.people.length > 0 && (
        <ul className="event-people" aria-label="Participants">
          {event.people.map((p) => (
            <li key={`${p.account}-${p.id}`} data-testid="participant">
              <span>
                {p.name}
                <span className="muted small">
                  {p.account ? '' : ' · sans compte'}
                  {p.joined ? '' : ' · pas encore venu'}
                  {p.open ? '' : ' · accès coupé'}
                </span>
              </span>
              <button
                type="button"
                className="link-button"
                aria-label={`${p.open ? (p.joined ? 'Couper l’accès' : 'Retirer') : 'Rétablir l’accès'} : ${p.name}`}
                disabled={busy}
                onClick={() => void run(() => requestJson('PUT', `${url}/${p.account ? 'participants' : 'appareils'}/${p.id}`, { open: !p.open }))}
              >
                {p.open ? (p.joined ? 'Couper l’accès' : 'Retirer') : 'Rétablir l’accès'}
              </button>
            </li>
          ))}
        </ul>
      )}
      {event.access_open ? (
        (event.people.length > 0 || event.link_active) && (
          <button type="button" className="link-button" disabled={busy} onClick={() => access(false)}>
            Couper l’accès de tous
          </button>
        )
      ) : (
        <p role="status">
          Accès coupé pour tous les participants.{' '}
          <button type="button" className="link-button" disabled={busy} onClick={() => access(true)}>
            Rétablir l’accès
          </button>
        </p>
      )}
    </section>
  );
}
