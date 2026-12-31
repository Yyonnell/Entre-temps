/**
 * Rapprochements locaux montrés dans une fiche : accord avec un profil gustatif et bouteilles voisines. Calcul sur l'appareil, à
 * partir des seules valeurs connues des fiches : aucun appel réseau, aucune IA. Une valeur inconnue ne rapproche ni n'éloigne.
 */
import type { PublicBottle, RefItem } from './types';

/** Axes connus des deux côtés nécessaires pour se prononcer. */
const MIN_AXES = 3;
/** Mêmes seuils que « Me conseiller » : proximité moyenne (0 à 1) à partir de laquelle une bouteille est proche des goûts. */
const CLOSE_MIN = 0.75;
const FAR_MAX = 0.5;
/** Écart, sur l'échelle 0 à 5 de la fiche, jusqu'auquel un axe concorde, puis à partir duquel il s'écarte nettement. */
const SAME = 1;
const APART = 1.75;

export type Verdict = 'close' | 'mixed' | 'far' | 'unknown';

export interface Affinity {
  verdict: Verdict;
  close: string[];
  apart: string[];
}

const near = (a: number, b: number) => Math.max(0, 1 - Math.abs(a - b) / 3);
const mean = (list: number[]) => list.reduce((s, v) => s + v, 0) / list.length;

/** Accord d'une bouteille avec des intensités visées (0 à 5) par axe. */
export function affinity(bottle: PublicBottle, targets: Partial<Record<string, number>>, axes: RefItem[]): Affinity {
  const known = axes.flatMap((a) => {
    const value = bottle.axes[a.key]?.value;
    const target = targets[a.key];
    return value === undefined || value === null || target === undefined ? [] : [{ label: a.label, gap: value - target, fit: near(value, target) }];
  });
  if (known.length < MIN_AXES) return { verdict: 'unknown', close: [], apart: [] };
  const score = mean(known.map((k) => k.fit));
  return {
    verdict: score >= CLOSE_MIN ? 'close' : score <= FAR_MAX ? 'far' : 'mixed',
    close: known.filter((k) => Math.abs(k.gap) <= SAME).map((k) => k.label),
    apart: known.filter((k) => Math.abs(k.gap) >= APART).map((k) => `${k.label} ${k.gap > 0 ? 'plus' : 'moins'} marqué`),
  };
}

export interface Neighbour {
  bottle: PublicBottle;
  why: string[];
}

const SIMILAR_MIN = 0.7;
export const SIMILAR_MAX = 3;

/** Bouteilles voisines, d'abord par le profil et les familles aromatiques ; le type départage. Rien de comparable : aucune. */
export function similar(bottle: PublicBottle, pool: PublicBottle[], families: RefItem[], excluded: string[] = []): Neighbour[] {
  return pool
    .filter((b) => b.id !== bottle.id && !excluded.includes(b.id))
    .flatMap((b) => {
      const fits = Object.entries(bottle.axes).flatMap(([key, a]) => (b.axes[key] ? [near(a.value, b.axes[key].value)] : []));
      const shared = bottle.aromaFamilies.filter((f) => b.aromaFamilies.includes(f));
      const all = new Set([...bottle.aromaFamilies, ...b.aromaFamilies]);
      const profile = fits.length >= MIN_AXES ? mean(fits) : null;
      const aromas = bottle.aromaFamilies.length > 0 && b.aromaFamilies.length > 0 ? shared.length / all.size : null;
      if (profile === null && aromas === null) return [];
      const sameType = bottle.categoryKey !== null && bottle.categoryKey === b.categoryKey;
      const parts = [profile !== null ? [profile, 0.5] : null, aromas !== null ? [aromas, 0.25] : null, [sameType ? 1 : 0, 0.25]].filter((p) => p !== null);
      const score = parts.reduce((s, [v, w]) => s + v * w, 0) / parts.reduce((s, [, w]) => s + w, 0);
      const why = [
        sameType ? (b.category ?? '') : '',
        profile !== null && profile >= CLOSE_MIN ? 'profil proche' : '',
        shared.length > 0 ? shared.slice(0, 2).map((f) => families.find((x) => x.key === f)?.label ?? f).join(' et ').toLowerCase() : '',
      ].filter(Boolean);
      return score >= SIMILAR_MIN ? [{ bottle: b, why, score }] : [];
    })
    .sort((a, b) => b.score - a.score || a.bottle.name.localeCompare(b.bottle.name, 'fr'))
    .slice(0, SIMILAR_MAX)
    .map(({ bottle: b, why }) => ({ bottle: b, why }));
}
