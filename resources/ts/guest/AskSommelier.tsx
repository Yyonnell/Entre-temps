import { useState } from 'react';
import { HttpError, requestJson } from '../shared/http';

interface Answer {
  source: string;
  understood: string;
  recommendations: { id: string; name: string; category: string | null; reasons: string[] }[];
  note: string;
}

/**
 * Lot 9D (décision 0051) : envie en langage naturel, suggestions limitées à la carte de ce soir.
 * Rien n'est conservé dans l'application ; le serveur retire adresses, numéros et liens avant tout traitement.
 */
export function AskSommelier({ onOpen }: { onOpen: (id: string, ids: string[]) => void }) {
  const [text, setText] = useState('');
  const [answer, setAnswer] = useState<Answer | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const ask = async () => {
    setBusy(true);
    setError(null);
    try {
      setAnswer(await requestJson<Answer>('POST', '/api/card/conseil/sommelier', { text }));
    } catch (e) {
      setAnswer(null);
      setError(e instanceof HttpError && typeof e.body.message === 'string' ? e.body.message : 'Je n’arrive pas à répondre pour l’instant.');
    } finally {
      setBusy(false);
    }
  };
  const ids = answer?.recommendations.map((r) => r.id) ?? [];
  return (
    <section className="advisor-ask" aria-labelledby="demander-sommelier" data-testid="demander-sommelier">
      <h2 id="demander-sommelier" className="advisor-nearby-title">
        Demander au sommelier
      </h2>
      <form
        onSubmit={(e) => {
          e.preventDefault();
          void ask();
        }}
      >
        <label className="field">
          <span>Décris ce qui te ferait plaisir</span>
          <textarea value={text} maxLength={300} rows={2} placeholder="Par exemple : un rhum doux pour finir la soirée" onChange={(e) => setText(e.target.value)} />
        </label>
        <p className="muted small">N’indique ni nom, ni adresse, ni numéro. Ta demande peut être lue par une IA (Google Gemini), sans ton identité ; elle n’est pas gardée ici.</p>
        <button className="btn" type="submit" disabled={busy || text.trim().length < 3}>
          Demander
        </button>
      </form>
      {error && (
        <p className="notice" role="status">
          {error}
        </p>
      )}
      {answer && (
        <div role="status">
          <p className="muted small">{answer.source}</p>
          {answer.recommendations.length > 0 && (
            <ul className="plain-list">
              {answer.recommendations.map((r) => (
                <li key={r.id}>
                  <button className="btn-link" type="button" onClick={() => onOpen(r.id, ids)}>
                    {r.name}
                  </button>
                  {r.category ? <span className="muted"> · {r.category}</span> : null}
                  {r.reasons.length > 0 && <span className="muted small"> — {r.reasons.join(' ; ')}</span>}
                </li>
              ))}
            </ul>
          )}
          <p className="muted small">{answer.note}</p>
        </div>
      )}
    </section>
  );
}
