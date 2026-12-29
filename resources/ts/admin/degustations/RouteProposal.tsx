import { useState } from 'react';
import { HttpError, requestJson } from '../../shared/http';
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
export function RouteProposal({ url, event, guests, empty, onApplied }: { url: string; event: string; /** Invités ayant Mon carnet, ajoutés à la dégustation. */ guests: number; empty: boolean; onApplied: (event: unknown) => void }) {
  const [count, setCount] = useState(5);
  const [profiles, setProfiles] = useState(false);
  const [proposal, setProposal] = useState<Proposal | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const { state, active: ai, refresh } = useLiveAi();

  const propose = async (live: boolean) => {
    setBusy(true);
    setMessage(null);
    try {
      const withProfiles = profiles && guests > 0;
      setProposal(
        live
          ? await requestJson<Proposal>('POST', `/gestion/api/ia-directe/degustations/${event}`, { nombre: count, profils: withProfiles })
          : await requestJson<Proposal>('GET', `${url}/parcours?nombre=${count}${withProfiles ? '&profils=1' : ''}`),
      );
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
      const r = await requestJson<{ event: unknown }>('POST', `${url}/parcours`, { bottles: proposal.steps.map((s) => s.bottle) });
      setProposal(null);
      setMessage('Parcours appliqué : vous pouvez encore le réordonner ou le modifier.');
      onApplied(r.event);
    } catch (e) {
      setMessage(e instanceof HttpError ? e.message : 'Action impossible.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="event-route" data-testid="parcours-propose">
      <p className="muted small">Tiré de vos références disponibles et validées, de la plus douce à la plus intense, le fumé en fin de parcours.</p>
      <label className="field">
        <span>Étapes du parcours</span>
        <select value={count} onChange={(e) => setCount(Number(e.target.value))}>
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
              setProposal(null);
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
