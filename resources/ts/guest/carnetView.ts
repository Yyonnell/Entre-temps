import { useCallback, useEffect, useRef, useState } from 'react';

/** Pages de Mon carnet (décision 0057). Le retour du navigateur ramène à l'accueil du carnet. */
export const CARNET_VIEWS = ['degustations', 'favoris', 'profil', 'organisees', 'reglages'] as const;
export type CarnetView = 'accueil' | (typeof CARNET_VIEWS)[number];

export function viewFromState(state: unknown): CarnetView {
  const v = (state as { carnet?: unknown } | null)?.carnet;
  return CARNET_VIEWS.find((x) => x === v) ?? 'accueil';
}

export interface CarnetNavigation {
  view: CarnetView;
  open: (view: CarnetView) => void;
}

export function useCarnetView(): CarnetNavigation {
  const [view, setView] = useState<CarnetView>('accueil');
  /** Accueil demandé pendant la fermeture d'une fiche : le retour en cours ne rouvre pas la page précédente. */
  const homeWanted = useRef(false);
  useEffect(() => {
    // Après un rechargement, la carte s'ouvre sur son accueil : l'ancienne étape est oubliée.
    if (viewFromState(history.state) !== 'accueil') history.replaceState(null, '');
    const onPop = () => {
      if (homeWanted.current) {
        homeWanted.current = false;
        if (viewFromState(history.state) !== 'accueil') history.replaceState(null, '');
      }
      setView(viewFromState(history.state));
    };
    window.addEventListener('popstate', onPop);
    return () => window.removeEventListener('popstate', onPop);
  }, []);
  const open = useCallback((next: CarnetView) => {
    const inside = viewFromState(history.state) !== 'accueil';
    if (next === 'accueil') {
      if (inside) history.back();
      else if ((history.state as { fiche?: unknown } | null)?.fiche) homeWanted.current = true;
    } else if (inside) history.replaceState({ carnet: next }, '');
    else history.pushState({ carnet: next }, '');
    setView(next);
  }, []);
  return { view, open };
}
