import { useState } from 'react';
import { requestJson } from '../../shared/http';

interface Opinion {
  source: string;
  summary: string | null;
  for: string[];
  against: string[];
  unknown: string[];
  message: string | null;
}

/** Avis du moteur réel sur une envie (décision 0065) : demandé par un geste, affiché puis oublié. */
export function OfferOpinion({ ideaId, name, available, onAsked }: { ideaId: string; name: string; /** Moteur utilisable : sans lui, seul un avis déjà reçu reste affiché. */ available: boolean; onAsked: () => void }) {
  const [opinion, setOpinion] = useState<Opinion | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(false);
  const ask = async () => {
    setBusy(true);
    setError(false);
    try {
      setOpinion(await requestJson<Opinion>('POST', `/gestion/api/ia-directe/envies/${ideaId}`));
    } catch {
      setError(true);
    } finally {
      setBusy(false);
      onAsked();
    }
  };
  const list = (title: string, items: string[]) =>
    items.length > 0 && (
      <>
        <p>
          <strong>{title}</strong>
        </p>
        <ul>
          {items.map((t) => (
            <li key={t}>{t}</li>
          ))}
        </ul>
      </>
    );
  if (!available && !opinion && !error) return null;
  return (
    <div data-testid="avis-ia">
      {available && (
        <button type="button" className="btn" aria-label={`Avis de l’IA sur ${name}`} disabled={busy} onClick={() => void ask()}>
          Avis de l’IA
        </button>
      )}
      <div role="status">
        {error && <p>Avis indisponible.</p>}
        {opinion?.message && <p className="muted">{opinion.message}</p>}
        {opinion && !opinion.message && (
          <>
            <p className="muted small">{opinion.source}</p>
            {opinion.summary && <p>{opinion.summary}</p>}
            {list('Pour', opinion.for)}
            {list('Contre', opinion.against)}
            {list('À vérifier', opinion.unknown)}
          </>
        )}
      </div>
    </div>
  );
}
