import { useEffect, useState } from 'react';
import { requestJson } from '../../shared/http';
import type { Prefill } from './IdeaCard';
import { OfferAnalysis } from './OfferAnalysis';
import { type CategoryProfile, type Profile } from './ProfileView';
import { SuggestionPanel } from './SuggestionPanel';

interface Ref {
  key: string;
  label: string;
}
interface State {
  profile: Profile;
  by_category: CategoryProfile[];
  subcategory_min: number;
  thresholds: { liked_min: number; disliked_max: number };
  axes: Ref[];
  families: Ref[];
  categories: { slug: string; name: string }[];
}
const base = '/gestion/api/conseils';

/**
 * Mon sommelier › Conseils d'achat (lot 4, socle local ; mandat du 27.12) : deux parcours, analyser une offre
 * ou demander une suggestion. Calcul local d'abord ; IA et lecture d'un lien sur demande seulement (décision 0071).
 * La liste d'envies a sa propre entrée.
 */
export function AdvicePage() {
  // « Découvrir selon mes goûts » ouvre les suggestions sur le type regardé ; rien n'est demandé tout seul.
  const [opened] = useState(() => {
    const q = new URLSearchParams(window.location.search);
    return { suggestion: q.get('suggestion') === '1', type: q.get('type') ?? '' };
  });
  const [path, setPath] = useState<'analyse' | 'suggestion'>(opened.suggestion ? 'suggestion' : 'analyse');
  // Les suggestions restent montées une fois demandées : revenir d'une analyse ne coûte pas un nouvel appel.
  const [asked, setAsked] = useState(opened.suggestion);
  const [prefill, setPrefill] = useState<Prefill | null>(null);
  const [state, setState] = useState<State | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    requestJson<State>('GET', `${base}/profil`)
      .then(setState)
      .catch(() => setError('Profil indisponible.'));
  }, []);

  if (!state) return <section className="plus">{error ? <p role="alert">{error}</p> : <p>Chargement…</p>}</section>;

  return (
    <section className="plus advice" aria-labelledby="conseils-titre">
      <h1 id="conseils-titre" className="card-title">Conseils <span>d’achat</span></h1>
      <p className="muted">
        Pour éclairer une décision, pas pour pousser à l’achat. L’analyse part de vos évaluations ; ce qui est lu, estimé ou inconnu est toujours dit, et aucun prix
        n’est inventé.
      </p>
      <div className="advice-paths" role="group" aria-label="Parcours">
        <button className="btn btn-pill" type="button" aria-pressed={path === 'analyse'} onClick={() => path !== 'analyse' && (setPrefill(null), setPath('analyse'))}>
          Analyser une offre
        </button>
        <button className="btn btn-pill" type="button" aria-pressed={path === 'suggestion'} onClick={() => (setAsked(true), setPath('suggestion'))}>
          Demander une suggestion
        </button>
      </div>

      {asked && (
        <div hidden={path !== 'suggestion'}>
          <SuggestionPanel
            categories={state.categories}
            type={state.categories.some((c) => c.slug === opened.type) ? opened.type : ''}
            onAnalyse={(p) => {
              setPrefill(p);
              setPath('analyse');
              window.scrollTo(0, 0);
            }}
          />
        </div>
      )}
      {path === 'analyse' && <OfferAnalysis axes={state.axes} families={state.families} categories={state.categories} prefill={prefill} />}
    </section>
  );
}
