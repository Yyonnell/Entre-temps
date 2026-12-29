import { useRef, useState } from 'react';
import { httpMessage, requestJson } from '../../shared/http';
import { LiveAiNote, useLiveAi } from '../ia/live';

interface Step {
  position: number;
  bottle: string;
  name: string;
  category: string | null;
  reason: string;
}
interface Proposal {
  source: string;
  steps: Step[];
  notes: string[];
  applicable: boolean;
}

/**
 * Parcours proposé (lot 9F) : suite ordonnée tirée des références autorisées, expliquée étape par étape.
 * Rien n'est écrit sans « Utiliser ce parcours », et jamais par-dessus une sélection existante.
 */
export function RouteProposal({ url, event, guests, categories, empty, onApplied }: { url: string; event: string; categories: { key: string; label: string; count: number }[]; /** Invités ayant Mon carnet, ajoutés à la dégustation. */ guests: number; empty: boolean; onApplied: (event: unknown) => void }) {
  const [count, setCount] = useState(5);
  const [category, setCategory] = useState('');
  const [profiles, setProfiles] = useState(false);
  /** Change avec chaque choix : une réponse demandée pour d'autres choix est ignorée. */
  const choice = useRef(0);
  const [proposal, setProposal] = useState<Proposal | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  /** Tout choix modifié retire la proposition affichée ; aucune demande ne part d'elle-même. */
  const changed = () => {
    choice.current++;
    setProposal(null);
    setMessage(null);
  };

  const { state, active: ai, refresh } = useLiveAi();

  const propose = async (live: boolean) => {
    setBusy(true);
    setMessage(null);
    try {
      const asked = choice.current;
      const withProfiles = profiles && guests > 0;
      const next = live
        ? await requestJson<Proposal>('POST', `/gestion/api/ia-directe/degustations/${event}`, { nombre: count, profils: withProfiles, categorie: category || null })
        : await requestJson<Proposal>('GET', `${url}/parcours?nombre=${count}${withProfiles ? '&profils=1' : ''}${category ? `&categorie=${encodeURIComponent(category)}` : ''}`);
      if (asked === choice.current) setProposal(next);
    } catch {
      setMessage('Proposition indisponible.');
    } finally {
      setBusy(false);
      if (live) refresh();
    }
  };
  const apply = async () => {
    if (!proposal) return;
    setBusy(true);
    setMessage(null);
    try {
      const r = await requestJson<{ event: unknown }>('POST', `${url}/parcours`, { bottles: proposal.steps.map((s) => s.bottle), categorie: category || null });
      setProposal(null);
      setMessage('Parcours appliqué : vous pouvez encore le réordonner ou le modifier.');
      onApplied(r.event);
    } catch (e) {
      setMessage(httpMessage(e, 'Action impossible.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="event-route" data-testid="parcours-propose">
      <p className="muted small">Tiré de vos références disponibles et validées, de la plus douce à la plus intense, le fumé en fin de parcours.</p>
      <label className="field">
        <span>Catégorie</span>
        <select
          value={category}
          onChange={(e) => {
            setCategory(e.target.value);
            changed();
          }}
        >
          <option value="">Tous les spiritueux</option>
          {categories.map((c) => (
            <option key={c.key} value={c.key}>
              {c.label} ({c.count})
            </option>
          ))}
        </select>
      </label>
      <label className="field">
        <span>Étapes du parcours</span>
        <select
          value={count}
          onChange={(e) => {
            setCount(Number(e.target.value));
            changed();
          }}
        >
          {[3, 4, 5, 6, 7, 8].map((n) => (
            <option key={n} value={n}>
              {n}
            </option>
          ))}
        </select>
      </label>
      {guests > 0 && (
        <label className="check">
          <input
            type="checkbox"
            checked={profiles}
            onChange={(e) => {
              setProfiles(e.target.checked);
              changed();
            }}
          />{' '}
          Tenir compte des profils partagés par mes invités
        </label>
      )}
      <button type="button" className="btn" disabled={busy} onClick={() => void propose(false)}>
        Proposer un parcours
      </button>
      {ai && (
        <button type="button" className="btn" disabled={busy} onClick={() => void propose(true)}>
          Composer avec l’IA
        </button>
      )}
      <LiveAiNote state={state} />
      {message && <p role="status">{message}</p>}
      {proposal && (
        <>
          <p className="muted small">{proposal.source}</p>
          {proposal.notes.map((n) => (
            <p key={n} className="muted small">
              {n}
            </p>
          ))}
          {proposal.steps.length > 0 && (
            <ol className="event-items">
              {proposal.steps.map((s) => (
                <li key={s.bottle} data-testid="parcours-etape">
                  <strong>{s.name}</strong>
                  {s.category && <span className="muted small"> · {s.category}</span>}
                  <span className="muted small"> — {s.reason}</span>
                </li>
              ))}
            </ol>
          )}
          {proposal.steps.length > 0 &&
            (empty ? (
              <button type="button" className="btn btn-primary" disabled={busy} onClick={() => void apply()}>
                Utiliser ce parcours
              </button>
            ) : (
              <p className="muted small">La sélection actuelle est conservée : retirez-la pour appliquer ce parcours, ou ajoutez les références une à une.</p>
            ))}
        </>
      )}
    </div>
  );
}
