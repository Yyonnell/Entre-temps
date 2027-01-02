import { useEffect, useRef, useState, type ReactNode } from 'react';
import { requestJson } from '../../shared/http';
import { count } from '../ListTools';
import { TastingRecap } from '../../shared/TastingRecap';
import { TastingSheet } from '../../shared/TastingSheet';
import { BOTTLES, GUESTS, INFOS, Thumb } from './EventWizard';
import { base, eventDate, LEVEL_LABELS, MODE_LABELS, STATUS_LABELS, updateEvent, type EventItem, type HostedEvent, type Run } from './types';

/** Tableau de bord d'une dégustation (décision 0068) : actions selon son état, QR, participants, progression et résultats. */
export function EventDashboard({ event, busy, run, onEdit, onDuplicate, onDeleted }: {
  event: HostedEvent;
  busy: boolean;
  run: Run;
  onEdit: (step: number) => void;
  onDuplicate: () => void;
  onDeleted: () => void;
}) {
  const url = `${base}/${event.id}`;
  const [confirming, setConfirming] = useState<'terminer' | 'dernier-verre' | 'supprimer' | null>(null);
  const frozen = event.status === 'terminee';
  const masked = event.mode !== 'classique';
  const last = event.items.length > 0 && event.items[event.items.length - 1].item === event.current;
  const setStatus = (status: HostedEvent['status']) => void run(() => updateEvent(event, { status })).then(() => setConfirming(null));

  const results = event.items.some((i) => frozen || i.results.count + i.results.unrated + i.results.skipped > 0) && (
        <section aria-labelledby="bilan-titre" data-testid="bilan">
          <div className="recap-head">
            <h3 id="bilan-titre">{frozen ? 'Bilan' : 'Résultats'}</h3>
            <label className="check">
              <input
                type="checkbox"
                checked={event.results_shown}
                disabled={busy}
                onChange={(e) => {
                  const shown = e.target.checked;
                  void run(() => requestJson('PUT', `${url}/resultats`, { shown }));
                }}
              />
              <span>Montrer aux invités</span>
            </label>
          </div>
          <TastingRecap rows={event.items.map((i) => ({ position: i.position, name: i.name, thumb: i.thumb, results: i.results }))} axes={event.axes} />
        </section>
      );

  const finish = <FinishConfirm event={event} busy={busy} onConfirm={() => setStatus('terminee')} onCancel={() => setConfirming(null)} />;
  const actions = (
    <>
      <div className="board-actions">
        {event.status === 'brouillon' && (
          <button type="button" className="btn btn-primary" disabled={busy || event.items.length === 0} onClick={() => setStatus('en_cours')}>
            Démarrer la dégustation
          </button>
        )}
        {/* Au dernier verre, le pilotage la propose déjà. */}
        {event.status === 'en_cours' && !last && (
          <button type="button" className="btn" disabled={busy} onClick={() => setConfirming('terminer')}>
            Terminer la dégustation
          </button>
        )}
        <button type="button" className="btn" disabled={busy} onClick={() => onEdit(INFOS)}>
          Modifier
        </button>
        <button type="button" className="btn" disabled={busy} onClick={onDuplicate}>
          Dupliquer
        </button>
      </div>
      {event.status === 'brouillon' && event.items.length === 0 && <p className="muted">Ajoutez une bouteille pour démarrer.</p>}
      {confirming === 'terminer' && finish}
    </>
  );

  return (
    <div className="event-board" data-testid="degustation-editeur">
      <header>
        <h2>{event.title}</h2>
        <span className={`event-status ${event.status}`}>{STATUS_LABELS[event.status]}</span>
        <p className="muted">{[event.participants > 0 && count(event.participants, 'participant'), eventDate(event.held_on), event.theme, MODE_LABELS[event.mode], event.level && LEVEL_LABELS[event.level]].filter(Boolean).join(' · ')}</p>
      </header>

      {event.status !== 'en_cours' && actions}
      {event.status === 'en_cours' && event.items.length > 0 && (
        <LiveStep event={event} masked={masked} busy={busy} run={run} onFinish={() => setConfirming('dernier-verre')}>
          {confirming === 'dernier-verre' && finish}
        </LiveStep>
      )}
      {frozen && results}
      <section aria-labelledby="parcours-titre">
        <div className="recap-head">
          <h3 id="parcours-titre">Le parcours · {event.items.length}</h3>
          {!frozen && (
            <button type="button" className="link-button" onClick={() => onEdit(BOTTLES)}>
              Modifier<span className="sr-only"> les bouteilles</span>
            </button>
          )}
        </div>
        <ol className="board-items">
          {event.items.map((i) => (
            <BoardItem key={i.item} item={i} event={event} masked={masked} busy={busy} run={run} />
          ))}
        </ol>
        {event.mode === 'progressive' && !frozen && event.items.some((i) => !i.revealed) && (
          <button type="button" className="btn" disabled={busy} onClick={() => void run(() => requestJson('POST', `${url}/revelation-suivante`))}>
            Dévoiler la suivante
          </button>
        )}
      </section>

      <Participation event={event} busy={busy} run={run} onAdd={() => onEdit(GUESTS)} />

      {!frozen && results}

      {event.status === 'en_cours' && actions}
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

/** Clôture, toujours confirmée : elle dit ce qui devient définitif et signale les avis manquants, sans les exiger. */
function FinishConfirm({ event, busy, onConfirm, onCancel }: { event: HostedEvent; busy: boolean; onConfirm: () => void; onCancel: () => void }) {
  const box = useRef<HTMLDivElement>(null);
  useEffect(() => {
    box.current?.focus({ preventScroll: true });
    box.current?.scrollIntoView({ block: 'nearest' });
  }, []);
  const incomplete = event.items.filter((i) => i.answered < event.participants).length;
  return (
    <div className="board-confirm" role="group" aria-label="Terminer la dégustation" tabIndex={-1} ref={box}>
      <p>Terminer dévoile toutes les bouteilles et fige la sélection, sans retour possible.</p>
      {incomplete > 0 && (
        <p className="warning-text">
          Des avis manquent encore pour {count(incomplete, 'verre')} sur {event.items.length}.
        </p>
      )}
      <button type="button" className="btn btn-primary" disabled={busy} aria-busy={busy} onClick={onConfirm}>
        {busy ? 'Un instant…' : 'Oui, terminer'}
      </button>{' '}
      <button type="button" className="link-button" disabled={busy} onClick={onCancel}>
        Annuler
      </button>
    </div>
  );
}

/** Pilotage (décision 0069) : l'étape choisie ici s'ouvre chez les invités ; dévoiler reste un geste à part. */
function LiveStep({ event, masked, busy, run, onFinish, children }: { event: HostedEvent; masked: boolean; busy: boolean; run: Run; /** Au dernier verre : ouvre la confirmation de clôture. */ onFinish: () => void; children: ReactNode }) {
  const url = `${base}/${event.id}`;
  const index = event.items.findIndex((i) => i.item === event.current);
  const item = event.items[index];
  const go = (to: number) => void run(() => requestJson('PUT', `${url}/etape`, { item: event.items[to].item }));
  return (
    <section className="live-step" data-testid="etape-en-cours" aria-label="Étape en cours">
      <p className="live-head">
        <strong>{item ? `Verre ${item.position} sur ${event.items.length}` : `${count(event.items.length, 'verre')}, aucun présenté`}</strong>
        {item && (
          <span className="muted">
            {item.answered} / {event.participants} avis
          </span>
        )}
      </p>
      <progress className="live-progress" max={event.items.length} value={index + 1} aria-label={`Verre ${index + 1} sur ${event.items.length}`} />
      {item && (
        <>
          {event.sheet ? <TastingSheet sheet={event.sheet} compact>{masked && <strong className="live-mask">{item.revealed ? 'Dévoilée' : 'Masquée pour les invités'}</strong>}</TastingSheet> : <h3>{item.name}</h3>}
          {masked && !event.sheet && <p className="live-mask">{item.revealed ? 'Dévoilée' : 'Masquée pour les invités'}</p>}
          {masked && !item.revealed && (
            <button type="button" className="btn btn-primary" disabled={busy} onClick={() => void run(() => requestJson('PUT', `${url}/bouteilles/${item.item}/revelation`, { revealed: true }))}>
              Dévoiler cette bouteille
            </button>
          )}
        </>
      )}
      <div className="live-nav">
        <button type="button" className="btn" disabled={busy || index <= 0} onClick={() => go(index - 1)}>
          ‹ Précédent
        </button>
        <button
          type="button"
          className={masked && item && !item.revealed ? 'btn' : 'btn btn-primary'}
          disabled={busy}
          onClick={() => (index >= event.items.length - 1 ? onFinish() : go(index + 1))}
        >
          {index >= event.items.length - 1 ? 'Terminer la dégustation' : item ? 'Verre suivant ›' : 'Premier verre ›'}
        </button>
      </div>
      {children}
    </section>
  );
}

function BoardItem({ item: i, event, masked, busy, run }: { item: EventItem; event: HostedEvent; masked: boolean; busy: boolean; run: Run }) {
  const { results: r } = i;
  const facts = [i.category, i.finished && 'terminée', i.bottle === null && 'retirée de la collection', masked && (i.revealed ? 'dévoilée' : 'masquée pour les invités')];
  const now = event.current === i.item;
  return (
    <li className={now ? 'now' : undefined} aria-current={now ? 'step' : undefined} data-testid="degustation-reference" data-revealed={i.revealed ? 'oui' : 'non'}>
      <span className="event-rank">{i.position}<span className="sr-only">.</span></span>
      <Thumb src={i.thumb} />
      <div>
        <strong>{i.name}</strong>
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
            {count(r.count, 'note')}
            {r.average !== null ? `, moyenne ${r.average.toLocaleString('fr-CH', { minimumFractionDigits: 1 })} / 5` : ''}
            {r.favourites ? `, ${count(r.favourites, 'coup')} de cœur` : ''}
            {r.comments.length ? ` — « ${r.comments.join(' » · « ')} »` : ''}
          </small>
        )}
        {event.status === 'en_cours' && !now && (
          <button type="button" className="link-button" aria-label={`Présenter ${i.name}`} disabled={busy} onClick={() => void run(() => requestJson('PUT', `${base}/${event.id}/etape`, { item: i.item }))}>
            Présenter
          </button>
        )}{' '}
        {masked && event.status !== 'terminee' && (
          <button
            type="button"
            className="link-button"
            disabled={busy}
            onClick={() => void run(() => requestJson('PUT', `${base}/${event.id}/bouteilles/${i.item}/revelation`, { revealed: !i.revealed }))}
          >
            {i.revealed ? 'Masquer' : 'Dévoiler'}
            <span className="sr-only"> {i.name}</span>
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
      const r = await requestJson<{ url: string; qr: string; event: HostedEvent }>('POST', `${url}/lien`);
      setInvite(r);
      return { event: r.event };
    });
  const access = (open: boolean) => void run(() => requestJson('PUT', `${url}/acces`, { open })).then(() => setInvite(null));

  return (
    <section data-testid="degustation-participation" aria-labelledby="participation-titre">
      <div className="recap-head">
        <h3 id="participation-titre">Participants et accès · {event.participants}</h3>
        {!frozen && (
          <button type="button" className="link-button" onClick={onAdd}>
            Ajouter<span className="sr-only"> des invités</span>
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
