import { useEffect, useState } from 'react';
import { affinity } from '../../guest/affinity';
import type { PublicBottle } from '../../guest/types';
import { CHARLES } from '../../shared/charles';
import { Icon } from '../../shared/Icon';
import { httpMessage, requestJson } from '../../shared/http';
import { type Insight, InsightView } from '../../shared/TasteAnalysis';
import { api } from '../collection/api';
import { type HostTastes, targetsFor } from '../collection/tastes';
import { LiveAiNote, useLiveAi } from '../ia/live';
import { navigate } from '../router';
import { BottlePicture } from './IdeaCard';
import type { Profile } from './ProfileView';

interface Reading {
  context: { basis: number; enough: boolean };
  reading: { source: string; sentences: string[]; caveats: string[] };
}
const MATCHES = 6;

/**
 * Suite de « L'analyse de Charles » (décision 0096) : l'analyse gardée, le geste qui la demande, les suggestions, et la lecture
 * calculée ici, repliée. Monté par profil (clé = portée) : changer de type repart de zéro, et une réponse tardive tombe sur
 * l'ancienne instance. Rien ne part vers l'IA sans « Approfondir » ; la réponse est gardée pour ce seul type.
 */
export function CharlesPanel({ profile, tastes, onInsight }: { profile: Profile; tastes: HostTastes; onInsight: (insight: Insight | null) => void }) {
  const { category, subcategory } = profile.scope;
  const [data, setData] = useState<Reading | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const { state, active: ai, refresh } = useLiveAi();
  useEffect(() => {
    let alive = true;
    const q = new URLSearchParams();
    if (category) q.set('categorie', category);
    if (subcategory) q.set('sous_categorie', subcategory);
    requestJson<Reading>('GET', `/gestion/api/conseils/lecture${q.size ? `?${q}` : ''}`)
      .then((r) => alive && setData(r))
      .catch(() => alive && setError('Lecture détaillée indisponible.'));
    return () => {
      alive = false;
    };
  }, [category, subcategory]);
  const deepen = async () => {
    setBusy(true);
    setError(null);
    try {
      const r = await requestJson<{ insight: Insight | null; message: string | null }>('POST', '/gestion/api/ia-directe/lecture', { categorie: category, sous_categorie: subcategory });
      onInsight(r.insight);
      setError(r.message);
    } catch (e) {
      setError(httpMessage(e, `${CHARLES} n’a pas pu approfondir. Réessayez dans un instant.`));
    } finally {
      setBusy(false);
      refresh();
    }
  };
  const insight = profile.insight ?? null;
  const suggestions = `/gestion/sommelier/conseils?suggestion=1${category ? `&type=${encodeURIComponent(category)}` : ''}`;
  return (
    <div className="sommelier-reading" data-testid="lecture-sommelier" data-scope={`${category ?? 'global'}/${subcategory ?? ''}`}>
      {insight && <InsightView insight={insight} />}
      <div className="taste-buttons">
        {ai && data?.context.enough && insight?.state !== 'a_jour' && (
          <button className="btn deepen" type="button" disabled={busy} onClick={() => void deepen()}>
            <Icon name="bow" className="charles-bow" />
            {busy ? 'Un instant…' : insight ? `Actualiser avec ${CHARLES}` : `Approfondir avec ${CHARLES}`}
          </button>
        )}
        <a className="btn btn-primary" href={suggestions} onClick={(e) => (e.preventDefault(), navigate(suggestions))}>
          Découvrir selon mes goûts
        </a>
      </div>
      {ai && data?.context.enough && insight?.state !== 'a_jour' && (
        <p className="muted small">Un appel d’IA, à votre demande. Seules vos tendances partent : ni nom, ni bouteille, ni prix, ni commentaire. L’analyse est gardée dans ce profil.</p>
      )}
      {data && !data.context.enough && <p className="muted small">Trop peu d’avis nets ici pour une analyse approfondie.</p>}
      <LiveAiNote state={state} />
      {error && <p role="alert">{error}</p>}
      <Matches category={category} tastes={tastes} />
      {data?.context.enough && (
        <details className="profile-details" data-testid="lecture-detail">
          <summary>Lecture détaillée de vos évaluations</summary>
          <p className="muted small">Calculée ici, sans IA.</p>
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
        </details>
      )}
    </div>
  );
}

/** Ce qui correspond déjà dans la collection : calcul local, lu seulement si l'on déplie. */
function Matches({ category, tastes }: { category: string | null; tastes: HostTastes }) {
  const [list, setList] = useState<PublicBottle[] | 'loading' | 'error' | null>(null);
  const target = targetsFor(tastes, category);
  const load = async () => {
    if (list !== null && list !== 'error') return;
    setList('loading');
    try {
      const card = await api.card();
      setList(
        card.bottles
          .filter((b) => card.own[b.id]?.status === 'available' && (category === null || b.categoryKey === category) && affinity(b, target.axes, card.axes).verdict === 'close')
          .slice(0, MATCHES),
      );
    } catch {
      setList('error');
    }
  };
  return (
    <details className="profile-details" data-testid="gouts-collection" onToggle={(e) => e.currentTarget.open && void load()}>
      <summary>Dans ma collection, ce qui correspond</summary>
      {list === 'loading' && <p className="muted">Un instant…</p>}
      {list === 'error' && <p role="alert">Collection indisponible. Repliez puis rouvrez pour réessayer.</p>}
      {Array.isArray(list) && (
        <>
          <p className="muted small">{target.basis} Calcul de l’application, sans IA.</p>
          {list.length === 0 ? (
            <p className="muted">Aucune bouteille disponible ne s’en approche assez, ou vos avis sont encore trop peu nombreux pour le dire.</p>
          ) : (
            <ul className="near-cards">
              {list.map((b) => (
                <li key={b.id}>
                  <a href={`/gestion/collection?fiche=${b.id}`}>
                    <BottlePicture own={b.photo.thumb} />
                    <span>
                      {b.name}
                      <span className="muted small">{b.category}</span>
                    </span>
                  </a>
                </li>
              ))}
            </ul>
          )}
        </>
      )}
    </details>
  );
}
