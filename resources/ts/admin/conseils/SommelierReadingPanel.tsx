import { useState } from 'react';
import { requestJson } from '../../shared/http';

interface Reading {
  context: Record<string, unknown> & { scope: string; basis: number; enough: boolean };
  reading: { source: string; sentences: string[]; caveats: string[] };
}

/**
 * Lot 9C (décision 0050) : lecture « sommelier » d'un profil, à la demande. Le moteur est simulé : rien n'est envoyé.
 * Les données minimisées que recevrait le futur moteur sont consultables telles quelles.
 */
export function SommelierReadingPanel({ category, subcategory }: { category: string | null; subcategory: string | null }) {
  const [data, setData] = useState<Reading | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const load = async () => {
    setBusy(true);
    setError(null);
    try {
      const q = new URLSearchParams();
      if (category) q.set('categorie', category);
      if (subcategory) q.set('sous_categorie', subcategory);
      setData(await requestJson<Reading>('GET', `/gestion/api/conseils/lecture${q.size ? `?${q}` : ''}`));
    } catch {
      setError('Lecture indisponible.');
    } finally {
      setBusy(false);
    }
  };
  return (
    <div className="sommelier-reading" data-testid="lecture-sommelier">
      <button className="btn" type="button" disabled={busy} onClick={() => void load()}>
        {data ? 'Relire' : 'Lecture du sommelier'}
      </button>
      {data && (
        <>
          <p className="muted small">{data.reading.source}</p>
          {data.reading.sentences.length > 0 && (
            <ul className="plain-list">
              {data.reading.sentences.map((s) => (
                <li key={s}>{s}</li>
              ))}
            </ul>
          )}
          {data.reading.caveats.map((c) => (
            <p key={c} className="muted small">
              {c}
            </p>
          ))}
          <details>
            <summary>Données qui seraient transmises au moteur</summary>
            <p className="muted small">Votre profil seul, sans nom, prix, invité ni texte de commentaire. Rien n’est envoyé tant que le moteur est simulé.</p>
            <pre className="ia-payload">{JSON.stringify(data.context, null, 2)}</pre>
          </details>
        </>
      )}
      {error && <p role="alert">{error}</p>}
    </div>
  );
}
