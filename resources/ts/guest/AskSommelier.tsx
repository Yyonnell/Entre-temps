import { useState } from 'react';
import { HttpError, requestJson } from '../shared/http';

interface Answer {
  source: string;
  recommendations: { id: string; name: string; category: string | null; reasons: string[] }[];
  /** Motif du repli, envoyé à un hôte seulement. */
  engine_note: string | null;
  note: string;
}

/**
 * « Demander au sommelier IA » (décisions 0051 et 0070) : même texte que « Ton envie », envoyé seulement sur ce geste et
 * si le moteur réel peut répondre. Une réponse ne vaut que pour l'envie qui l'a demandée : dès que le texte ou le type
 * change, elle disparaît ; pour une envie inchangée, aucune nouvelle demande ne part.
 */
export function AskSommelier({ text, category, onOpen }: { text: string; category: string | null; onOpen: (id: string, ids: string[]) => void }) {
  const wish = text.trim();
  const key = `${category ?? ''}|${wish}`;
  const [done, setDone] = useState<{ key: string; answer?: Answer; error?: string } | null>(null);
  const [busy, setBusy] = useState(false);
  const current = done?.key === key ? done : null;
  const ask = async () => {
    setBusy(true);
    let next: { key: string; answer?: Answer; error?: string };
    try {
      next = { key, answer: await requestJson<Answer>('POST', '/api/card/conseil/sommelier', { text: wish.slice(0, 1000), category }) };
    } catch (e) {
      next = { key, error: e instanceof HttpError && typeof e.body.message === 'string' ? e.body.message : 'Je n’arrive pas à répondre pour l’instant.' };
    } finally {
      setBusy(false);
    }
    // Rattachée à l'envie envoyée : si elle a changé entre-temps, la réponse ne s'affiche pas.
    setDone(next);
  };
  const answer = current?.answer;
  const ids = answer?.recommendations.map((r) => r.id) ?? [];
  return (
    <div className="advisor-ask" data-testid="demander-sommelier">
      <button className="btn" type="button" disabled={busy || wish.length < 3 || answer !== undefined} onClick={() => void ask()}>
        {busy ? 'Un instant…' : 'Demander au sommelier IA'}
      </button>
      {wish.length < 3 && <p className="muted small">Écris d’abord ton envie.</p>}
      {current?.error && (
        <p className="notice" role="status">
          {current.error}
        </p>
      )}
      {answer && (
        <div role="status">
          <p className="muted small">{answer.source}</p>
          {answer.engine_note && <p className="muted small">{answer.engine_note}</p>}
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
    </div>
  );
}
