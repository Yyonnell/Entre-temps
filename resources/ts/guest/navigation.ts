/** Navigation entre fiches : périmètre et ordre de la liste d'origine, sans boucle. */
export interface Position {
  index: number;
  total: number;
  prev: string | null;
  next: string | null;
}

export function position(ids: string[], current: string): Position | null {
  const index = ids.indexOf(current);
  if (index === -1) return null;
  return {
    index,
    total: ids.length,
    prev: index > 0 ? ids[index - 1] : null,
    next: index < ids.length - 1 ? ids[index + 1] : null,
  };
}

export interface Swipe {
  dx: number;
  dy: number;
  ms: number;
  /** Zoom du navigateur (pincement) : jamais de changement de fiche pendant un zoom. */
  scale: number;
}

/** Balayage horizontal net : distance suffisante, nettement plus horizontal que vertical, assez rapide. */
export function swipeDirection(s: Swipe): 'prev' | 'next' | null {
  if (s.scale > 1.01 || s.ms > 800) return null;
  if (Math.abs(s.dx) < 60 || Math.abs(s.dx) < Math.abs(s.dy) * 1.5) return null;
  return s.dx < 0 ? 'next' : 'prev';
}

/** Identifiant de fiche dans l'URL (« ?fiche=… »), validé. */
export function ficheFromUrl(search: string): string | null {
  const id = new URLSearchParams(search).get('fiche');
  return id && /^[0-9a-f-]{36}$/i.test(id) ? id : null;
}
