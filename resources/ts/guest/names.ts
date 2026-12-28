import type { CSSProperties } from 'react';

/** Largeur approchée d'un caractère, en em, pour la police des titres (Georgia et équivalents). */
function width(c: string): number {
  if (/[MWŒÆ@%]/.test(c)) return 0.95;
  if (/[mwœæ]/.test(c)) return 0.85;
  if (/[iljtfI.,'’:;|!]/.test(c)) return 0.38;
  if (/\p{Lu}/u.test(c)) return 0.74;
  return 0.58;
}

/**
 * Titres des bouteilles (mandat du 28.12) : retour à la ligne aux espaces (et traits d'union) seulement. La
 * feuille de style réduit le corps juste ce qu'il faut pour que le mot le plus long tienne dans la colonne ;
 * un mot exceptionnellement long est coupé en dernier recours, sans débordement (.fit-name dans base.css).
 */
export function longestWord(name: string): CSSProperties {
  const em = Math.max(1, ...name.split(/[\s-]+/).map((w) => [...w].reduce((sum, c) => sum + width(c), 0)));
  return { '--longest': em.toFixed(2) } as CSSProperties;
}
