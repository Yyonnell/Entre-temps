import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { HttpError, requestJson } from '../../shared/http';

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
}
type Event = Summary & { items: Item[] };
interface ListState {
  events: Summary[];
  available: { id: string; name: string; category: string | null }[];
  levels: string[];
  max_bottles: number;
}

const base = '/gestion/api/degustations';
export const MODE_LABELS: Record<Mode, string> = { classique: 'Classique', aveugle: 'À l’aveugle', progressive: 'Révélation progressive' };
const STATUS_LABELS: Record<Status, string> = { brouillon: 'Brouillon', en_cours: 'En cours', terminee: 'Terminée' };
const LEVEL_LABELS: Record<string, string> = { initiation: 'Initiation', amateur: 'Amateur', connaisseur: 'Connaisseur', expert: 'Expert' };
const date = (d: string | null) => (d ? new Date(d).toLocaleDateString('fr-CH') : 'sans date');
const explain = (e: unknown) => (e instanceof HttpError ? e.message : 'Action impossible.');

/**
 * Dégustations organisées (lot 6e-1, CDC v0.17 §6) : création, sélection ordonnée, modes classique,
 * à l'aveugle et à révélation progressive, historique. Côté gestion seulement.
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
      <h2>Dégustations organisées</h2>
      <p className="muted">
        Un programme de découverte, sans quantité. En mode à l’aveugle ou à révélation progressive, chaque référence reste masquée jusqu’à ce que vous la
        dévoiliez. Vos évaluations restent distinctes de celles des invités.
      </p>
      {error && <p role="alert">{error}</p>}
      {open ? (
        // Le formulaire repart des valeurs enregistrées dès qu'elles changent (clé), sans effet de synchronisation.
        <EventEditor
          key={[open.id, open.title, open.held_on, open.theme, open.level, open.mode, open.status, open.notes].join('|')}
          event={open} list={list} busy={busy} run={run} onClose={() => setOpen(null)} />
      ) : (
        <>
          <CreateForm busy={busy} levels={list.levels} onCreate={(body) => run(() => requestJson('POST', base, body))} />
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

function CreateForm({ busy, levels, onCreate }: { busy: boolean; levels: string[]; onCreate: (body: Record<string, unknown>) => Promise<void> }) {
  const [title, setTitle] = useState('');
  const [heldOn, setHeldOn] = useState('');
  const [mode, setMode] = useState<Mode>('classique');
  const [level, setLevel] = useState('');
  const submit = (e: FormEvent) => {
    e.preventDefault();
    void onCreate({ title, held_on: heldOn || null, mode, level: level || null }).then(() => setTitle(''));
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
  const [form, setForm] = useState({ title: event.title, held_on: event.held_on ?? '', theme: event.theme ?? '', level: event.level ?? '', mode: event.mode, status: event.status, notes: event.notes ?? '' });
  const [filter, setFilter] = useState('');
  const [pick, setPick] = useState('');
  const [confirmDelete, setConfirmDelete] = useState(false);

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
          {form.status === 'terminee' && !frozen && <small>Terminer dévoile toutes les références et fige la sélection.</small>}
        </label>
        <label className="field">
          <span>Notes privées</span>
          <textarea value={form.notes} onChange={(e) => setForm({ ...form, notes: e.target.value })} maxLength={5000} rows={3} />
        </label>
        <button className="btn" type="submit" disabled={busy}>
          Enregistrer
        </button>
      </form>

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
              {masked && (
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
