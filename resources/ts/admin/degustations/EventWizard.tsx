import { useEffect, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { requestJson } from '../../shared/http';
import { RouteProposal } from './RouteProposal';
import { Sortable } from './Sortable';
import { base, eventDate, fold, infosOf, LEVEL_LABELS, MODE_LABELS, updateEvent, type EventsState, type HostedEvent, type Infos, type Run } from './types';

export const STEPS = ['La dégustation', 'Les invités', 'Les bouteilles', 'Récapitulatif'];
const SHORT = ['Infos', 'Invités', 'Bouteilles', 'Récapitulatif'];
export const [INFOS, GUESTS, BOTTLES, RECAP] = [0, 1, 2, 3];

/**
 * Préparation d'une dégustation en quatre étapes (décision 0068). Chaque étape quittée est enregistrée : le brouillon
 * se retrouve dans la liste. Seul le titre est nécessaire ; invités et bouteilles peuvent venir plus tard.
 */
export function EventWizard({ event, list, initial, busy, error, run, onDone }: {
  /** Null tant que la première étape n'est pas enregistrée. */
  event: HostedEvent | null;
  list: EventsState;
  initial: number;
  busy: boolean;
  error: string | null;
  run: Run;
  onDone: () => void;
}) {
  const [step, setStep] = useState(initial);
  const [infos, setInfos] = useState<Infos>(() => infosOf(event));
  const invited = event?.people.filter((p) => p.guest !== null) ?? [];
  const [chosen, setChosen] = useState<string[]>(() => invited.map((p) => p.guest!));
  const heading = useRef<HTMLHeadingElement>(null);
  const first = useRef(true);
  useEffect(() => {
    if (first.current) first.current = false;
    else heading.current?.focus();
    window.scrollTo({ top: 0 });
  }, [step]);

  const saveInfos = async (): Promise<boolean> => {
    if (event && JSON.stringify(infos) === JSON.stringify(infosOf(event))) return true;
    return run(() => (event ? updateEvent(event, infos) : requestJson('POST', base, infos)));
  };
  const saveGuests = async (): Promise<boolean> => {
    if (!event) return false;
    const url = `${base}/${event.id}/participants`;
    const added = chosen.filter((id) => !invited.some((p) => p.guest === id));
    // Une personne déjà venue ne se retire pas d'ici : son accès se coupe depuis le tableau de bord.
    const removed = invited.filter((p) => !p.joined && !chosen.includes(p.guest!));
    if (added.length > 0 && !(await run(() => requestJson('POST', url, { guests: added })))) return false;
    for (const p of removed) if (!(await run(() => requestJson('PUT', `${url}/${p.id}`, { open: false })))) return false;
    return true;
  };
  const go = async (to: number) => {
    if (busy || to === step) return;
    if (step === INFOS && !(await saveInfos())) return;
    // Le niveau du groupe se choisit avec les invités, même sans personne de présélectionné.
    if (step === GUESTS && !((await saveInfos()) && (await saveGuests()))) return;
    if (to > RECAP) onDone();
    else setStep(to);
  };
  const next = (e: FormEvent) => {
    e.preventDefault();
    void go(step + 1);
  };

  return (
    <form className="wizard" onSubmit={next} data-testid="preparation">
      <ol className="wizard-steps" aria-label="Étapes">
        {STEPS.map((label, i) => (
          <li key={label} aria-current={i === step ? 'step' : undefined} className={i < step ? 'done' : undefined}>
            <button type="button" disabled={busy || (event === null && i > INFOS)} onClick={() => void go(i)}>
              <span aria-hidden="true" className="wizard-dot">{i < step ? '✓' : i + 1}</span> <span className="wizard-label">{SHORT[i]}</span>
            </button>
          </li>
        ))}
      </ol>
      <h2 ref={heading} tabIndex={-1}>
        {STEPS[step]}
      </h2>
      {step === INFOS && <InfosStep infos={infos} frozen={event?.status === 'terminee'} onChange={(p) => setInfos((i) => ({ ...i, ...p }))} />}
      {step === GUESTS && (
        <label className="field">
          <span>Niveau des participants</span>
          <select value={infos.level ?? ''} onChange={(e) => setInfos((i) => ({ ...i, level: e.target.value || null }))}>
            <option value="">Non précisé</option>
            {list.levels.map((l) => (
              <option key={l} value={l}>
                {LEVEL_LABELS[l] ?? l}
              </option>
            ))}
          </select>
        </label>
      )}
      {step === GUESTS && <GuestsStep list={list} chosen={chosen} frozen={event?.status === 'terminee'} fixed={invited.filter((p) => p.joined).map((p) => p.guest!)} onChange={setChosen} />}
      {step === BOTTLES && event && <BottlesStep event={event} list={list} busy={busy} run={run} />}
      {step === RECAP && event && <Recap event={event} busy={busy} onEdit={(i) => void go(i)} />}
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      <div className="wizard-bar">
        {step > INFOS && (
          <button type="button" className="btn" disabled={busy} onClick={() => void go(step - 1)}>
            ‹ Retour
          </button>
        )}
        {step === GUESTS && (
          <button type="button" className="btn" disabled={busy} onClick={() => void go(RECAP)}>
            Récapitulatif
          </button>
        )}
        <button type="submit" className="btn btn-primary" disabled={busy || infos.title.trim() === ''}>
          {step === RECAP ? 'Enregistrer' : step === BOTTLES ? 'Récapitulatif ›' : 'Suivant ›'}
        </button>
      </div>
    </form>
  );
}

function InfosStep({ infos, frozen, onChange }: { infos: Infos; frozen: boolean; onChange: (p: Partial<Infos>) => void }) {
  const blind = infos.mode !== 'classique';
  return (
    <>
      <label className="field">
        <span>Nom</span>
        <input value={infos.title} onChange={(e) => onChange({ title: e.target.value })} required maxLength={120} />
      </label>
      <div className="wizard-pair">
        <label className="field">
          <span>Date (facultative)</span>
          <input type="date" value={infos.held_on ?? ''} onChange={(e) => onChange({ held_on: e.target.value || null })} />
        </label>
        <label className="field">
          <span>Thème (facultatif)</span>
          <input value={infos.theme ?? ''} onChange={(e) => onChange({ theme: e.target.value || null })} maxLength={300} />
        </label>
      </div>
      <fieldset className="wizard-modes" disabled={frozen}>
        <legend>Déroulement</legend>
        {[false, true].map((b) => (
          <label key={String(b)} className={blind === b ? 'on' : undefined}>
            <input type="radio" name="mode" checked={blind === b} onChange={() => onChange({ mode: b ? 'aveugle' : 'classique' })} />
            <span>
              {b ? 'À l’aveugle' : 'Classique'}
              <small>{b ? 'Bouteilles masquées jusqu’à votre révélation' : 'Bouteilles visibles d’emblée'}</small>
            </span>
          </label>
        ))}
      </fieldset>
      <details className="wizard-more">
        <summary>Paramètres avancés</summary>
        {blind && (
          <label className="check">
            <input type="checkbox" disabled={frozen} checked={infos.mode === 'progressive'} onChange={(e) => onChange({ mode: e.target.checked ? 'progressive' : 'aveugle' })} />
            <span>Révéler dans l’ordre du parcours</span>
          </label>
        )}
        <label className="field">
          <span>Notes privées</span>
          <textarea value={infos.notes ?? ''} onChange={(e) => onChange({ notes: e.target.value || null })} rows={3} maxLength={5000} />
        </label>
      </details>
    </>
  );
}

function GuestsStep({ list, chosen, frozen, fixed, onChange }: { list: EventsState; chosen: string[]; frozen: boolean; /** Déjà venus : ils restent. */ fixed: string[]; onChange: (ids: string[]) => void }) {
  const [query, setQuery] = useState('');
  const shown = list.guests.filter((g) => fold(g.name).includes(fold(query.trim())));
  if (list.guests.length === 0) return <p className="muted">Aucun invité n’a encore de carnet. Le QR de la dégustation suffira pour participer.</p>;
  return (
    <>
      <p className="muted">
        Facultatif : le QR suffit pour participer. {chosen.length > 0 && <strong>{chosen.length > 1 ? `${chosen.length} invités choisis` : '1 invité choisi'}</strong>}
      </p>
      <label className="field">
        <span>Rechercher un invité</span>
        <input type="search" value={query} onChange={(e) => setQuery(e.target.value)} autoComplete="off" onKeyDown={(e) => e.key === 'Enter' && e.preventDefault()} />
      </label>
      <ul className="pick-list" data-testid="choix-invites">
        {shown.map((g) => (
          <li key={g.id}>
            <label className={chosen.includes(g.id) ? 'on' : undefined}>
              <input
                type="checkbox"
                checked={chosen.includes(g.id)}
                disabled={frozen || fixed.includes(g.id)}
                onChange={(e) => onChange(e.target.checked ? [...chosen, g.id] : chosen.filter((x) => x !== g.id))}
              />
              <span>
                {g.name}
                {g.profile && <small> · profil partagé</small>}
              </span>
            </label>
          </li>
        ))}
      </ul>
      {shown.length === 0 && <p className="muted">Aucun invité ne correspond.</p>}
    </>
  );
}

export function Thumb({ src }: { src: string | null }) {
  return src ? <img className="event-thumb" src={src} alt="" loading="lazy" draggable={false} /> : <span className="event-thumb" aria-hidden="true" />;
}

function BottlesStep({ event, list, busy, run }: { event: HostedEvent; list: EventsState; busy: boolean; run: Run }) {
  const url = `${base}/${event.id}`;
  const [query, setQuery] = useState('');
  const frozen = event.status === 'terminee';
  const taken = new Set(event.items.map((i) => i.bottle));
  const full = event.items.length >= list.max_bottles;
  const q = fold(query.trim());
  const choices = list.available.filter((b) => !taken.has(b.id) && fold(`${b.name} ${b.category ?? ''}`).includes(q));
  if (frozen) return <p className="muted">Dégustation terminée : sa sélection est conservée telle quelle.</p>;
  return (
    <>
      <details className="wizard-more wizard-assist">
        <summary>Composition assistée</summary>
        <p className="muted small">Préparer un parcours selon le type de spiritueux et les profils disponibles.</p>
        <RouteProposal
          url={url}
          event={event.id}
          guests={event.people.filter((p) => p.account && p.open).length}
          categories={list.categories}
          empty={event.items.length === 0}
          onApplied={(ev) => void run(async () => ({ event: ev as HostedEvent }))}
        />
      </details>
      {event.items.length > 0 && (
        <>
          <p className="muted">
            {event.items.length} sur {list.max_bottles}. Glissez les bouteilles pour définir leur ordre de présentation.
          </p>
          <Sortable items={event.items} disabled={busy} onOrder={(order) => void run(() => requestJson('PUT', `${url}/ordre`, { order }))}>
            {(i, index) => (
              <>
                <span className="event-rank">{index + 1}<span className="sr-only">.</span></span>
                <Thumb src={i.thumb} />
                <span className="event-name-cell">
                  <strong>{i.name}</strong>
                  {i.category && <small className="muted">{i.category}</small>}
                </span>
                <button type="button" className="sort-remove" aria-label={`Retirer ${i.name}`} disabled={busy} onClick={() => void run(() => requestJson('DELETE', `${url}/bouteilles/${i.item}`))}>
                  ×
                </button>
              </>
            )}
          </Sortable>
        </>
      )}
      <label className="field">
        <span>Ajouter une bouteille</span>
        <input type="search" value={query} onChange={(e) => setQuery(e.target.value)} placeholder="Nom ou catégorie" autoComplete="off" onKeyDown={(e) => e.key === 'Enter' && e.preventDefault()} />
      </label>
      {full ? (
        <p className="muted">Parcours complet.</p>
      ) : (
        <ul className="pick-list pick-bottles" data-testid="choix-bouteilles">
          {choices.map((b) => (
            <li key={b.id}>
              <button type="button" disabled={busy} aria-label={`Ajouter ${b.name}`} onClick={() => void run(() => requestJson('POST', `${url}/bouteilles`, { bottle: b.id })).then((ok) => ok && setQuery(''))}>
                <Thumb src={b.thumb} />
                <span className="event-name-cell">
                  <span>{b.name}</span>
                  {b.category && <small className="muted">{b.category}</small>}
                </span>
                <span aria-hidden="true" className="pick-plus">
                  +
                </span>
              </button>
            </li>
          ))}
        </ul>
      )}
      {!full && choices.length === 0 && <p className="muted">Aucune bouteille disponible ne correspond.</p>}
    </>
  );
}

function Recap({ event, busy, onEdit }: { event: HostedEvent; busy: boolean; onEdit: (step: number) => void }) {
  const guests = event.people.filter((p) => p.guest !== null);
  const block = (step: number, content: ReactNode) => (
    <section className="recap-block">
      <div className="recap-head">
        <h3>{STEPS[step]}</h3>
        <button type="button" className="link-button" aria-label={`Modifier : ${STEPS[step]}`} disabled={busy} onClick={() => onEdit(step)}>
          Modifier
        </button>
      </div>
      {content}
    </section>
  );
  return (
    <div data-testid="recapitulatif">
      {block(
        INFOS,
        <p>
          <strong>{event.title}</strong>
          <br />
          <span className="muted">{[eventDate(event.held_on), event.theme, MODE_LABELS[event.mode]].filter(Boolean).join(' · ')}</span>
        </p>,
      )}
      {block(
        GUESTS,
        <>
          <p className={guests.length === 0 ? 'muted' : undefined}>{guests.length === 0 ? 'Aucun invité choisi : participation par le QR.' : guests.map((p) => p.name).join(', ')}</p>
          {event.level && <p className="muted">Niveau : {LEVEL_LABELS[event.level]}</p>}
        </>,
      )}
      {block(
        BOTTLES,
        event.items.length === 0 ? (
          <p className="muted">Aucune bouteille pour l’instant.</p>
        ) : (
          <ol className="recap-bottles">
            {event.items.map((i) => (
              <li key={i.item}>
                <Thumb src={i.thumb} />
                <span>
                  {i.position}. {i.name}
                </span>
              </li>
            ))}
          </ol>
        ),
      )}
    </div>
  );
}
