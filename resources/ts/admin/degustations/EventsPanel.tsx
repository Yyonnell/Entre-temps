import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { HttpError, requestJson } from '../../shared/http';
import { RouteProposal } from './RouteProposal';

type Mode = 'classique' | 'aveugle' | 'progressive';
type Status = 'brouillon' | 'en_cours' | 'terminee';

interface Summary {
  id: string;
  title: string;
  held_on: string | null;
  theme: string | null;
  level: string | null;
  mode: Mode;
  status: Status;
  notes: string | null;
  exclude_from_suggestions: boolean;
  bottles?: number;
}
interface Item {
  item: number;
  position: number;
  name: string;
  bottle: string | null;
  category: string | null;
  finished: boolean | null;
  revealed: boolean;
  /** Appréciations des invités (lot 6e-2), sans nom ; distinctes des évaluations de Lionel. */
  results: { count: number; average: number | null; favourites: number; comments: string[] };
}
interface Person {
  id: number;
  name: string;
  account: boolean;
  guest: string | null;
  joined: boolean;
  open: boolean;
}
interface GuestChoice {
  id: string;
  name: string;
  /** Profil gustatif actif et partagé avec les hôtes. */
  profile: boolean;
}
type Event = Summary & { items: Item[]; participants: number; link_active: boolean; access_open: boolean; people: Person[] };
interface ListState {
  events: Summary[];
  available: { id: string; name: string; category: string | null }[];
  levels: string[];
  max_bottles: number;
  guests: GuestChoice[];
}

const base = '/gestion/api/degustations';
export const MODE_LABELS: Record<Mode, string> = { classique: 'Classique', aveugle: 'À l’aveugle', progressive: 'Révélation progressive' };
const STATUS_LABELS: Record<Status, string> = { brouillon: 'Brouillon', en_cours: 'En cours', terminee: 'Terminée' };
const LEVEL_LABELS: Record<string, string> = { initiation: 'Initiation', amateur: 'Amateur', connaisseur: 'Connaisseur', expert: 'Expert' };
const date = (d: string | null) => (d ? new Date(d).toLocaleDateString('fr-CH') : 'sans date');
const explain = (e: unknown) => {
  const errors = e instanceof HttpError ? (e.body.errors as Record<string, string[]> | undefined) : undefined;
  return Object.values(errors ?? {})[0]?.[0] ?? 'Action impossible.';
};

/**
 * Dégustations invitées, auparavant « organisées » (lot 6e-1, CDC v0.17 §6) : création, sélection ordonnée, modes classique,
 * à l'aveugle et à révélation progressive, historique. Lot 6e-2 : lien de participation et résultats des invités.
 */
export function EventsPanel() {
  const [list, setList] = useState<ListState | null>(null);
  const [open, setOpen] = useState<Event | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const load = useCallback(() => {
    requestJson<ListState>('GET', base)
      .then(setList)
      .catch(() => setError('Dégustations indisponibles.'));
  }, []);
  useEffect(load, [load]);

  const run = async (action: () => Promise<{ event?: Event }>) => {
    setBusy(true);
    setError(null);
    try {
      const r = await action();
      if (r.event) setOpen(r.event);
      load();
    } catch (e) {
      setError(explain(e));
    } finally {
      setBusy(false);
    }
  };

  if (!list) return <div className="plus-block">{error ? <p role="alert">{error}</p> : <p>Chargement…</p>}</div>;

  return (
    <div className="plus-block events" data-testid="degustations-organisees">
      <p className="muted">
        Un programme de découverte, sans quantité. En mode à l’aveugle ou à révélation progressive, chaque référence reste masquée jusqu’à ce que vous la
        dévoiliez. Vos évaluations restent distinctes de celles des invités.
      </p>
      {error && <p role="alert">{error}</p>}
      {open ? (
        // Le formulaire repart des valeurs enregistrées dès qu'elles changent (clé), sans effet de synchronisation.
        <EventEditor
          key={[open.id, open.title, open.held_on, open.theme, open.level, open.mode, open.status, open.notes, open.exclude_from_suggestions].join('|')}
          event={open} list={list} busy={busy} run={run} onClose={() => setOpen(null)} />
      ) : (
        <>
          <CreateForm busy={busy} levels={list.levels} guests={list.guests} onCreate={(body) => run(() => requestJson('POST', base, body))} />
          <h3>Historique</h3>
          {list.events.length === 0 ? (
            <p className="muted">Aucune dégustation pour l’instant.</p>
          ) : (
            <ul className="plain-list events-list">
              {list.events.map((e) => (
                <li key={e.id}>
                  <button type="button" className="link-button" onClick={() => void run(() => requestJson('GET', `${base}/${e.id}`))}>
                    {e.title}
                  </button>{' '}
                  <span className="muted small">
                    {date(e.held_on)} · {MODE_LABELS[e.mode]} · {STATUS_LABELS[e.status]} · {e.bottles ?? 0} réf.
                  </span>
                </li>
              ))}
            </ul>
          )}
        </>
      )}
    </div>
  );
}

/** Invités ayant Mon carnet, à cocher : toujours facultatif. */
function GuestPicker({ guests, chosen, onChange, legend }: { guests: GuestChoice[]; chosen: string[]; onChange: (ids: string[]) => void; legend: string }) {
  if (guests.length === 0) return null;
  return (
    <fieldset className="event-guests" data-testid="choix-invites">
      <legend>{legend}</legend>
      <ul>
        {guests.map((g) => (
          <li key={g.id}>
            <label className="check">
              <input type="checkbox" checked={chosen.includes(g.id)} onChange={(e) => onChange(e.target.checked ? [...chosen, g.id] : chosen.filter((x) => x !== g.id))} />
              <span>
                {g.name}
                {g.profile && <span className="muted small"> · profil partagé</span>}
              </span>
            </label>
          </li>
        ))}
      </ul>
    </fieldset>
  );
}

function CreateForm({ busy, levels, guests, onCreate }: { busy: boolean; levels: string[]; guests: GuestChoice[]; onCreate: (body: Record<string, unknown>) => Promise<void> }) {
  const [title, setTitle] = useState('');
  const [heldOn, setHeldOn] = useState('');
  const [mode, setMode] = useState<Mode>('classique');
  const [level, setLevel] = useState('');
  const [chosen, setChosen] = useState<string[]>([]);
  const submit = (e: FormEvent) => {
    e.preventDefault();
    void onCreate({ title, held_on: heldOn || null, mode, level: level || null, guests: chosen }).then(() => setTitle(''));
  };
  return (
    <form onSubmit={submit} className="events-create">
      <h3>Nouvelle dégustation</h3>
      <label className="field">
        <span>Titre</span>
        <input value={title} onChange={(e) => setTitle(e.target.value)} required maxLength={120} />
      </label>
      <label className="field">
        <span>Date (facultative)</span>
        <input type="date" value={heldOn} onChange={(e) => setHeldOn(e.target.value)} />
      </label>
      <label className="field">
        <span>Mode</span>
        <select value={mode} onChange={(e) => setMode(e.target.value as Mode)}>
          {(Object.keys(MODE_LABELS) as Mode[]).map((m) => (
            <option key={m} value={m}>
              {MODE_LABELS[m]}
            </option>
          ))}
        </select>
      </label>
      <label className="field">
        <span>Niveau des participants (facultatif)</span>
        <select value={level} onChange={(e) => setLevel(e.target.value)}>
          <option value="">Non précisé</option>
          {levels.map((l) => (
            <option key={l} value={l}>
              {LEVEL_LABELS[l] ?? l}
            </option>
          ))}
        </select>
      </label>
      <GuestPicker guests={guests} chosen={chosen} onChange={setChosen} legend="Invités (facultatif)" />
      <button className="btn btn-primary" type="submit" disabled={busy || title.trim() === ''}>
        Créer
      </button>
    </form>
  );
}

function EventEditor({
  event,
  list,
  busy,
  run,
  onClose,
}: {
  event: Event;
  list: ListState;
  busy: boolean;
  run: (a: () => Promise<{ event?: Event }>) => Promise<void>;
  onClose: () => void;
}) {
  const url = `${base}/${event.id}`;
  const [form, setForm] = useState({
    title: event.title,
    held_on: event.held_on ?? '',
    theme: event.theme ?? '',
    level: event.level ?? '',
    mode: event.mode,
    status: event.status,
    notes: event.notes ?? '',
    exclude_from_suggestions: event.exclude_from_suggestions,
  });
  const [invite, setInvite] = useState<{ url: string; qr: string } | null>(null);
  const [linkError, setLinkError] = useState<string | null>(null);
  const createLink = async () => {
    setLinkError(null);
    try {
      const r = await requestJson<{ url: string; qr: string }>('POST', `${url}/lien`);
      setInvite(r);
    } catch (e) {
      // 423 : confirmation récente (mot de passe + code) exigée, comme pour les QR de la carte.
      if (e instanceof HttpError && e.status === 423) {
        window.location.assign(`/gestion/confirmer?retour=${encodeURIComponent('/gestion/degustations')}`);
        return;
      }
      setLinkError(explain(e));
    }
  };
  const [filter, setFilter] = useState('');
  const [pick, setPick] = useState('');
  const [confirmDelete, setConfirmDelete] = useState(false);
  const [chosen, setChosen] = useState<string[]>([]);
  const already = new Set(event.people.map((p) => p.guest));
  const others = list.guests.filter((g) => !already.has(g.id));

  const frozen = event.status === 'terminee';
  const masked = event.mode !== 'classique';
  const inEvent = new Set(event.items.map((i) => i.bottle));
  const candidates = list.available.filter((b) => !inEvent.has(b.id) && b.name.toLowerCase().includes(filter.toLowerCase()));
  const full = event.items.length >= list.max_bottles;
  const move = (index: number, delta: number) => {
    const order = event.items.map((i) => i.item);
    const [moved] = order.splice(index, 1);
    order.splice(index + delta, 0, moved);
    void run(() => requestJson('PUT', `${url}/ordre`, { order }));
  };
  const save = (e: FormEvent) => {
    e.preventDefault();
    void run(() =>
      requestJson('PUT', url, { ...form, held_on: form.held_on || null, theme: form.theme || null, level: form.level || null, notes: form.notes || null }),
    );
  };

  return (
    <div className="event-editor" data-testid="degustation-editeur">
      <button type="button" className="link-button" onClick={onClose}>
        ← Toutes les dégustations
      </button>
      <h3>{event.title}</h3>
      <form onSubmit={save}>
        <label className="field">
          <span>Titre</span>
          <input value={form.title} onChange={(e) => setForm({ ...form, title: e.target.value })} required maxLength={120} />
        </label>
        <label className="field">
          <span>Date</span>
          <input type="date" value={form.held_on} onChange={(e) => setForm({ ...form, held_on: e.target.value })} />
        </label>
        <label className="field">
          <span>Thème (facultatif)</span>
          <input value={form.theme} onChange={(e) => setForm({ ...form, theme: e.target.value })} maxLength={300} />
        </label>
        <label className="field">
          <span>Mode</span>
          <select value={form.mode} onChange={(e) => setForm({ ...form, mode: e.target.value as Mode })}>
            {(Object.keys(MODE_LABELS) as Mode[]).map((m) => (
              <option key={m} value={m}>
                {MODE_LABELS[m]}
              </option>
            ))}
          </select>
        </label>
        <label className="field">
          <span>Niveau des participants</span>
          <select value={form.level} onChange={(e) => setForm({ ...form, level: e.target.value })}>
            <option value="">Non précisé</option>
            {list.levels.map((l) => (
              <option key={l} value={l}>
                {LEVEL_LABELS[l] ?? l}
              </option>
            ))}
          </select>
        </label>
        <label className="field">
          <span>État</span>
          <select value={form.status} onChange={(e) => setForm({ ...form, status: e.target.value as Status })}>
            {(Object.keys(STATUS_LABELS) as Status[]).map((s) => (
              <option key={s} value={s}>
                {STATUS_LABELS[s]}
              </option>
            ))}
          </select>
          {form.status === 'terminee' && !frozen && <small>Terminer dévoile toutes les références et fige la sélection. Une dégustation terminée ne se rouvre pas.</small>}
        </label>
        <label className="check">
          <input
            type="checkbox"
            checked={form.exclude_from_suggestions}
            onChange={(e) => setForm({ ...form, exclude_from_suggestions: e.target.checked })}
          />{' '}
          Pendant la dégustation, ne pas proposer ces bouteilles aux invités dans « Me conseiller »
        </label>
        <label className="field">
          <span>Notes privées</span>
          <textarea value={form.notes} onChange={(e) => setForm({ ...form, notes: e.target.value })} maxLength={5000} rows={3} />
        </label>
        <button className="btn" type="submit" disabled={busy}>
          Enregistrer
        </button>
      </form>

      <div className="event-invite" data-testid="degustation-participation">
        <h4>Participation des invités</h4>
        <p className="muted small">
          {event.participants} participant(s). Un scan du QR suffit, sans compte ni accès à la carte. Le QR n’est montré qu’une fois ; en créer un nouveau
          révoque l’ancien.
        </p>
        {!frozen && event.access_open && (
          <p>
            <button type="button" className="btn" disabled={busy} onClick={() => void createLink()}>
              {event.link_active ? 'Nouveau lien et QR' : 'Créer le lien et le QR'}
            </button>{' '}
            {event.link_active && (
              <button type="button" className="link-button" disabled={busy} onClick={() => void run(() => requestJson('DELETE', `${url}/lien`)).then(() => setInvite(null))}>
                Révoquer le lien
              </button>
            )}
          </p>
        )}
        {linkError && <p role="alert">{linkError}</p>}
        {invite && (
          <div className="event-qr">
            <p className="small">
              <code>{invite.url}</code>
            </p>
            <img alt="QR de participation" src={`data:image/svg+xml;charset=utf-8,${encodeURIComponent(invite.qr)}`} width={220} height={220} />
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
        {!frozen && others.length > 0 && (
          <details>
            <summary>Ajouter des invités</summary>
            <GuestPicker guests={others} chosen={chosen} onChange={setChosen} legend="Invités ayant Mon carnet" />
            <button
              type="button"
              className="btn"
              disabled={busy || chosen.length === 0}
              onClick={() => void run(() => requestJson('POST', `${url}/participants`, { guests: chosen })).then(() => setChosen([]))}
            >
              Ajouter
            </button>
          </details>
        )}
        {event.access_open ? (
          (event.people.length > 0 || event.link_active) && (
            <button type="button" className="link-button" disabled={busy} onClick={() => void run(() => requestJson('PUT', `${url}/acces`, { open: false })).then(() => setInvite(null))}>
              Couper l’accès de tous
            </button>
          )
        ) : (
          <p role="status">
            Accès coupé pour tous les participants.{' '}
            <button type="button" className="link-button" disabled={busy} onClick={() => void run(() => requestJson('PUT', `${url}/acces`, { open: true }))}>
              Rétablir l’accès
            </button>
          </p>
        )}
      </div>

      <h4>Parcours ({event.items.length} / {list.max_bottles})</h4>
      {event.items.length === 0 && <p className="muted">Aucune référence : ajoutez-en ci-dessous.</p>}
      <ol className="event-items">
        {event.items.map((i, index) => (
          <li key={i.item} data-testid="degustation-reference" data-revealed={i.revealed ? 'oui' : 'non'}>
            <strong>{i.name}</strong>
            <span className="muted small">
              {i.category ? ` · ${i.category}` : ''}
              {i.finished ? ' · terminée' : ''}
              {i.bottle === null ? ' · retirée de la collection' : ''}
              {masked && (i.revealed ? ' · dévoilée' : ' · masquée pour les invités')}
            </span>
            {i.results.count + i.results.comments.length > 0 && (
              <span className="muted small event-results" data-testid="degustation-resultats">
                {' '}
                · invités : {i.results.count} appréciation(s)
                {i.results.average !== null ? `, moyenne ${i.results.average.toFixed(1)} / 5` : ''}
                {i.results.favourites ? `, ${i.results.favourites} coup(s) de cœur` : ''}
                {i.results.comments.length ? ` — « ${i.results.comments.join(' » · « ')} »` : ''}
              </span>
            )}
            <span className="event-actions">
              {!frozen && (
                <>
                  <button type="button" className="link-button" aria-label={`Monter ${i.name}`} disabled={busy || index === 0} onClick={() => move(index, -1)}>
                    ▲
                  </button>
                  <button
                    type="button"
                    className="link-button"
                    aria-label={`Descendre ${i.name}`}
                    disabled={busy || index === event.items.length - 1}
                    onClick={() => move(index, 1)}
                  >
                    ▼
                  </button>
                </>
              )}
              {masked && !frozen && (
                <button
                  type="button"
                  className="link-button"
                  disabled={busy}
                  onClick={() => void run(() => requestJson('PUT', `${url}/bouteilles/${i.item}/revelation`, { revealed: !i.revealed }))}
                >
                  {i.revealed ? `Masquer ${i.name}` : `Dévoiler ${i.name}`}
                </button>
              )}
              {!frozen && (
                <button
                  type="button"
                  className="link-button"
                  aria-label={`Retirer ${i.name}`}
                  disabled={busy}
                  onClick={() => void run(() => requestJson('DELETE', `${url}/bouteilles/${i.item}`))}
                >
                  Retirer
                </button>
              )}
            </span>
          </li>
        ))}
      </ol>
      {masked && event.items.some((i) => !i.revealed) && (
        <button type="button" className="btn btn-primary" disabled={busy} onClick={() => void run(() => requestJson('POST', `${url}/revelation-suivante`))}>
          Dévoiler la suivante
        </button>
      )}

      {!frozen && <RouteProposal url={url} event={event.id} guests={event.people.filter((p) => p.account && p.open).length} empty={event.items.length === 0} onApplied={(ev) => void run(async () => ({ event: ev as Event }))} />}

      {!frozen && (
        <div className="event-add">
          <h4>Ajouter une référence disponible</h4>
          <label className="field">
            <span>Rechercher</span>
            <input value={filter} onChange={(e) => setFilter(e.target.value)} />
          </label>
          <label className="field">
            <span>Référence</span>
            <select value={pick} onChange={(e) => setPick(e.target.value)} disabled={full}>
              <option value="">{full ? 'Parcours complet' : 'Choisir…'}</option>
              {candidates.map((b) => (
                <option key={b.id} value={b.id}>
                  {b.name}
                  {b.category ? ` (${b.category})` : ''}
                </option>
              ))}
            </select>
          </label>
          <button
            type="button"
            className="btn"
            disabled={busy || pick === '' || full}
            onClick={() => void run(() => requestJson('POST', `${url}/bouteilles`, { bottle: pick })).then(() => setPick(''))}
          >
            Ajouter au parcours
          </button>
        </div>
      )}

      <div className="event-delete">
        {confirmDelete ? (
          <p>
            Supprimer définitivement « {event.title} » et son parcours ?{' '}
            <button
              type="button"
              className="btn"
              disabled={busy}
              onClick={() =>
                void run(() => requestJson('DELETE', url)).then(() => {
                  setConfirmDelete(false);
                  onClose();
                })
              }
            >
              Oui, supprimer
            </button>{' '}
            <button type="button" className="link-button" onClick={() => setConfirmDelete(false)}>
              Annuler
            </button>
          </p>
        ) : (
          <button type="button" className="link-button" onClick={() => setConfirmDelete(true)}>
            Supprimer la dégustation
          </button>
        )}
      </div>
    </div>
  );
}
