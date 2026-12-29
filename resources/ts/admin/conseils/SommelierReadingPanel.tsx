import { useState } from 'react';
import { requestJson } from '../../shared/http';
import { LiveAiNote, useLiveAi } from '../ia/live';

interface Reading {
  context: Record<string, unknown> & { scope: string; basis: number; enough: boolean };
  reading: { source: string; sentences: string[]; caveats: string[] };
}

/**
 * Lot 9C (décision 0050) : lecture « sommelier » d'un profil, à la demande. Rien n'est envoyé sans demande explicite au moteur réel.
 * Les données minimisées que recevrait le futur moteur sont consultables telles quelles.
 */
export function SommelierReadingPanel({ category, subcategory }: { category: string | null; subcategory: string | null }) {
  const [data, setData] = useState<Reading | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  // Le composant est monté par profil (clé = portée, voir TastesPage) : changer de filtre repart d'une lecture vide,
  // et une réponse arrivée après ce changement tombe sur l'ancienne instance, démontée (revue ChatGPT 1/2, PR 73).
  const scope = `${category ?? 'global'}/${subcategory ?? ''}`;
  const { state, active: ai, refresh } = useLiveAi();
  const load = async (live: boolean) => {
    setBusy(true);
    setError(null);
    try {
      const q = new URLSearchParams();
      if (category) q.set('categorie', category);
      if (subcategory) q.set('sous_categorie', subcategory);
      const r = live
        ? await requestJson<Reading>('POST', '/gestion/api/ia-directe/lecture', { categorie: category, sous_categorie: subcategory })
        : await requestJson<Reading>('GET', `/gestion/api/conseils/lecture${q.size ? `?${q}` : ''}`);
      setData(r);
    } catch {
      setError('Lecture indisponible.');
    } finally {
      setBusy(false);
      if (live) refresh();
    }
  };
  return (
    <div className="sommelier-reading" data-testid="lecture-sommelier" data-scope={scope}>
      <button className="btn" type="button" disabled={busy} onClick={() => void load(false)}>
        {data ? 'Relire' : 'Lecture du sommelier'}
      </button>{' '}
      {ai && (
        <button className="btn" type="button" disabled={busy} onClick={() => void load(true)}>
          Lecture par l’IA
        </button>
      )}
      <LiveAiNote state={state} />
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
            <summary>{ai ? 'Données transmises au moteur pour une lecture par l’IA' : 'Données qui seraient transmises au moteur'}</summary>
            <p className="muted small">Votre profil seul, sans nom, prix, invité ni texte de commentaire. {ai ? 'Rien n’est envoyé sans votre demande.' : 'Rien n’est envoyé tant que le moteur est simulé.'}</p>
            <pre className="ia-payload">{JSON.stringify(data.context, null, 2)}</pre>
          </details>
        </>
      )}
      {error && <p role="alert">{error}</p>}
    </div>
  );
}
