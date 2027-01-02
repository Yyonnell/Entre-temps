import { INTENSITY, type Perceptions } from './AromaScales';

/** Bouteille dévoilée d'une dégustation : extrait de la fiche publique. */
export interface Sheet {
  name: string;
  category: string | null;
  subcategory: string | null;
  country: string | null;
  region: string | null;
  abv: number | null;
  photo: { thumb: string | null; detail: string | null; transparent: boolean };
  nose: string | null;
  palate: string | null;
  finish: string | null;
  signature: { family: string; label: string; descriptors: string[] }[];
  producer: string | null;
  distillery: string | null;
  bottler: string | null;
  age: string | null;
  vintage: number | string | null;
  cask: string | null;
  edition: string | null;
  description: string | null;
  /** Histoire validée seulement, comme sur la fiche. */
  story: string | null;
  storyTitle: string | null;
}

/** Résultats d'un verre, sans nom. Une absence d'avis est comptée à part, jamais comme une note. */
export interface GroupResults {
  count: number;
  /** Avis donnés sans note : arômes ou commentaire seuls. */
  unrated: number;
  average: number | null;
  favourites: number;
  skipped: number;
  missing: number;
  /** Intensité moyenne par axe, à partir de trois avis. */
  aromas: Record<string, number>;
}

export interface RecapRow {
  position: number;
  name: string;
  thumb?: string | null;
  results: GroupResults;
  /** Avis de l'invité ; absent chez l'hôte. */
  mine?: { rating: number | null; perceptions: Perceptions };
}

export type Ranked = RecapRow & { rank: number };

/** Bouteilles notées, de la mieux appréciée à la moins appréciée ; à moyenne égale, même rang. */
export function ranking(rows: RecapRow[]): Ranked[] {
  const rated = rows.filter((r) => r.results.average !== null).sort((a, b) => b.results.average! - a.results.average! || b.results.count - a.results.count || a.position - b.position);
  return rated.map((r) => ({ ...r, rank: 1 + rated.filter((o) => o.results.average! > r.results.average!).length }));
}

/** Écart d'intensité (échelle 0 à 5) à partir duquel une différence de perception mérite d'être dite. */
const GAP = 1;

/** « Fumé : toi marqué, groupe léger », de l'écart le plus net au plus faible ; rien sans deux valeurs renseignées. */
export function differences(row: RecapRow, axes: { key: string; label: string }[]): string[] {
  return axes
    .flatMap((a) => {
      const mine = row.mine?.perceptions[a.key];
      const group = row.results.aromas[a.key];
      if (mine === undefined || group === undefined || Math.abs(mine - group) < GAP) return [];
      return [{ gap: Math.abs(mine - group), text: `${a.label} : toi ${INTENSITY[mine].toLowerCase()}, groupe ${INTENSITY[Math.round(group)].toLowerCase()}` }];
    })
    .sort((a, b) => b.gap - a.gap)
    .slice(0, 3)
    .map((d) => d.text);
}

/** « Fumé marqué · Boisé léger » : intensités moyennes du groupe. */
export const groupAromas = (row: RecapRow, axes: { key: string; label: string }[]): string =>
  axes
    .filter((a) => row.results.aromas[a.key] !== undefined)
    .map((a) => `${a.label} ${INTENSITY[Math.round(row.results.aromas[a.key])].toLowerCase()}`)
    .join(' · ');

/** Répartition des participants : notes, avis sans note, pas goûté et sans avis restent distincts. */
export const tally = ({ count, unrated, favourites, skipped, missing }: GroupResults): string =>
  [
    count > 0 && plural(count, 'note'),
    favourites > 0 && `${plural(favourites, 'coup')} de cœur`,
    unrated > 0 && `${unrated} avis sans note`,
    skipped > 0 && `${skipped} pas goûté`,
    missing > 0 && `${missing} sans avis`,
  ]
    .filter(Boolean)
    .join(' · ');

export const plural = (n: number, word: string): string => `${n} ${word}${n > 1 ? 's' : ''}`;
