import type { SyntheticEvent } from 'react';

/** Retire l'indicateur de chargement (aussi en cas d'erreur, pour ne jamais tourner indéfiniment). */
export function photoLoaded(e: SyntheticEvent<HTMLImageElement>) {
  e.currentTarget.parentElement?.classList.remove('loading-photo');
}
