import { useEffect, useLayoutEffect, useState } from 'react';

const FICHE = '/gestion/collection?fiche=';

/**
 * Page d'où une fiche a été ouverte (décision 0091). Elle reste en place, masquée, le temps de la fiche : au retour, ses
 * filtres, sa recherche, un résultat déjà obtenu et la position sont intacts. En mémoire seulement.
 */
export interface Origin {
  path: string;
  scrollY: number;
}
let origin: Origin | null = null;
export const originOf = (path: string): Origin | null => (origin && path === '/gestion/collection' && origin.path !== path ? origin : null);

/**
 * Vrai quand la page courante vient d'un menu, d'une tuile ou d'un lien : elle s'ouvre en haut, sans position mémorisée. Faux
 * après un retour du navigateur ou un rechargement, qui retrouvent leur place.
 */
let opened = false;
let popped = false;
const reloaded = (performance.getEntriesByType?.('navigation')[0] as PerformanceNavigationTiming | undefined)?.type;
export const keepsPlace = (): boolean => !opened && (popped || reloaded === 'reload' || reloaded === 'back_forward');
/** Navigation de l'administration sans rechargement (History API). */
export function navigate(path: string): void {
  // Rubrique déjà ouverte : retour à son début.
  if (location.pathname === path) return window.scrollTo(0, 0);
  origin = path.startsWith(FICHE) && location.pathname !== '/gestion/collection' ? { path: location.pathname, scrollY: window.scrollY } : null;
  opened = true;
  history.pushState(null, '', path);
  window.dispatchEvent(new Event('gestion:navigate'));
}

/** Ferme une fiche ouverte depuis une autre page : vrai si l'on y retourne. */
export function backToOrigin(): boolean {
  if (!originOf(location.pathname)) return false;
  history.back();
  return true;
}

/** Clic simple sur un lien de fiche : même page, sans rechargement. Les clics « nouvel onglet » restent au navigateur. */
export function openFicheLink(e: { defaultPrevented: boolean; button: number; metaKey: boolean; ctrlKey: boolean; shiftKey: boolean; altKey: boolean; target: EventTarget; preventDefault: () => void }): void {
  if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
  const href = (e.target as Element).closest('a')?.getAttribute('href');
  if (!href?.startsWith(FICHE) || location.pathname === '/gestion/collection') return;
  e.preventDefault();
  navigate(href);
}

export function usePath(): string {
  const [path, setPath] = useState(location.pathname);
  useEffect(() => {
    const update = () => setPath(location.pathname);
    const back = () => {
      opened = false;
      popped = true;
      update();
    };
    window.addEventListener('popstate', back);
    window.addEventListener('gestion:navigate', update);
    return () => {
      window.removeEventListener('popstate', back);
      window.removeEventListener('gestion:navigate', update);
    };
  }, []);
  // Avant l'affichage : la nouvelle page n'hérite jamais du défilement de la précédente.
  useLayoutEffect(() => {
    if (opened) window.scrollTo(0, 0);
  }, [path]);
  // De retour sur la page d'origine : ses données sont relues, puis sa position est rétablie.
  useEffect(() => {
    if (!origin || path === '/gestion/collection') return;
    const { path: from, scrollY } = origin;
    origin = null;
    if (path !== from) return;
    window.scrollTo({ top: scrollY });
    window.dispatchEvent(new Event('gestion:retour'));
  }, [path]);
  return path;
}

/** Relit les données d'une liste quand on y revient depuis une fiche. */
export function useOnReturn(reload: () => void): void {
  useEffect(() => {
    window.addEventListener('gestion:retour', reload);
    return () => window.removeEventListener('gestion:retour', reload);
  }, [reload]);
}
