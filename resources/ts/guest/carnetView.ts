import { useCallback, useEffect, useRef, useState } from 'react';

/** Pages de Mon carnet (décision 0057). Le retour du navigateur ramène à l'accueil du carnet. */
export const CARNET_VIEWS = ['degustations', 'profil', 'reglages'] as const;
export type CarnetView = 'accueil' | (typeof CARNET_VIEWS)[number];

export function viewFromState(state: unknown): CarnetView {
  const v = (state as { carnet?: unknown } | null)?.carnet;
  return CARNET_VIEWS.find((x) => x === v) ?? 'accueil';
}

/** Dégustation organisée ouverte par-dessus la page du carnet. */
const eveningFromState = (state: unknown): boolean => (state as { soiree?: unknown } | null)?.soiree === true;

export interface CarnetNavigation {
  view: CarnetView;
  open: (view: CarnetView) => void;
  /** Fenêtre d'une dégustation organisée : la page en dessous reste en place, avec son contexte. */
  evening: boolean;
  openEvening: () => void;
  closeEvening: () => void;
}

export function useCarnetView(): CarnetNavigation {
  const [view, setView] = useState<CarnetView>('accueil');
  const [evening, setEvening] = useState(false);
  /** Accueil demandé pendant une fermeture : le retour en cours ne rouvre pas la page précédente. */
  const homeWanted = useRef(false);
  useEffect(() => {
    // Après un rechargement, la carte s'ouvre sur son accueil : l'ancienne étape est oubliée.
    if (viewFromState(history.state) !== 'accueil' || eveningFromState(history.state)) history.replaceState(null, '');
    const onPop = () => {
      if (homeWanted.current) {
        homeWanted.current = false;
        if (viewFromState(history.state) !== 'accueil') history.replaceState(null, '');
      }
      setView(viewFromState(history.state));
      setEvening(eveningFromState(history.state));
    };
    window.addEventListener('popstate', onPop);
    return () => window.removeEventListener('popstate', onPop);
  }, []);
  const open = useCallback((next: CarnetView) => {
    const over = eveningFromState(history.state);
    const inside = over || viewFromState(history.state) !== 'accueil';
    if (next === 'accueil') {
      if (over && viewFromState(history.state) !== 'accueil') homeWanted.current = true;
      if (inside) history.back();
      else if ((history.state as { fiche?: unknown } | null)?.fiche) homeWanted.current = true;
    } else if (inside) history.replaceState({ carnet: next }, '');
    else history.pushState({ carnet: next }, '');
    setView(next);
    setEvening(false);
  }, []);
  const openEvening = useCallback(() => {
    if (!eveningFromState(history.state)) history.pushState({ carnet: viewFromState(history.state), soiree: true }, '');
    setEvening(true);
  }, []);
  const closeEvening = useCallback(() => {
    if (eveningFromState(history.state)) history.back();
    setEvening(false);
  }, []);
  return { view, open, evening, openEvening, closeEvening };
}
