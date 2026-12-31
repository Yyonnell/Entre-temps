import { useEffect, useState } from 'react';
import { httpMessage, requestJson } from '../../shared/http';
import { LiveAiNote, useLiveAi } from '../ia/live';

interface Reading {
  context: Record<string, unknown> & { scope: string; basis: number; enough: boolean };
  reading: { source: string; sentences: string[]; caveats: string[] };
}

/**
 * « Analyse de mes goûts » (décisions 0050 et 0087) : synthèse locale affichée d'office, sans appel ni coût. « Approfondir avec
 * l'IA » y ajoute une interprétation, sur ce geste seulement ; les données minimisées transmises sont consultables telles quelles.
 */
export function SommelierReadingPanel({ category, subcategory }: { category: string | null; subcategory: string | null }) {
  const [data, setData] = useState<Reading | null>(null);
  const [deeper, setDeeper] = useState<Reading['reading'] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  // Le composant est monté par profil (clé = portée, voir TastesPage) : changer de filtre repart d'une lecture vide,
  // et une réponse arrivée après ce changement tombe sur l'ancienne instance, démontée (revue ChatGPT 1/2, PR 73).
  const scope = `${category ?? 'global'}/${subcategory ?? ''}`;
  const { state, active: ai, refresh } = useLiveAi();
  useEffect(() => {
    let alive = true;
    const q = new URLSearchParams();
    if (category) q.set('categorie', category);
    if (subcategory) q.set('sous_categorie', subcategory);
    requestJson<Reading>('GET', `/gestion/api/conseils/lecture${q.size ? `?${q}` : ''}`)
      .then((r) => alive && setData(r))
      .catch(() => alive && setError('Analyse indisponible.'));
    return () => {
      alive = false;
    };
  }, [category, subcategory]);
  const deepen = async () => {
    setBusy(true);
    setError(null);
    try {
      setDeeper((await requestJson<Reading>('POST', '/gestion/api/ia-directe/lecture', { categorie: category, sous_categorie: subcategory })).reading);
    } catch (e) {
      setError(httpMessage(e, 'L’IA n’a pas pu approfondir l’analyse.'));
    } finally {
      setBusy(false);
      refresh();
    }
  };
  return (
    <div className="sommelier-reading" data-testid="lecture-sommelier" data-scope={scope}>
      <h4>Analyse de mes goûts</h4>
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
          {ai && data.context.enough && (
            <button className="btn" type="button" disabled={busy || deeper !== null} onClick={() => void deepen()}>
              {busy ? 'Un instant…' : 'Approfondir avec l’IA'}
            </button>
          )}
          <LiveAiNote state={state} />
          {deeper && (
            <div role="status" data-testid="analyse-ia">
              <p className="muted small">{deeper.source}</p>
              {deeper.sentences.map((x) => (
                <p key={x}>{x}</p>
              ))}
              {deeper.caveats
                .filter((c) => !data.reading.caveats.includes(c))
                .map((c) => (
                  <p key={c} className="muted small">
                    {c}
                  </p>
                ))}
            </div>
          )}
          <details>
            <summary>{ai ? 'Données transmises au moteur si vous approfondissez' : 'Données qui seraient transmises au moteur'}</summary>
            <p className="muted small">Votre profil seul, sans nom, prix, invité ni texte de commentaire. {ai ? 'Rien n’est envoyé sans votre demande.' : 'Rien n’est envoyé tant que le moteur est simulé.'}</p>
            <pre className="ia-payload">{JSON.stringify(data.context, null, 2)}</pre>
          </details>
        </>
      )}
      {error && <p role="alert">{error}</p>}
    </div>
  );
}
