/** Filtres « Affiner » et tris de la carte (logique pure, testée par Vitest). */
import type { PublicBottle } from './types';

export type AbvRange = 'all' | 'le40' | '40to46' | 'gt46';
export type AgeFilter = 'all' | 'with' | 'without';
export type SortKey = 'name' | 'category' | 'recent';

export interface Filters {
  category: string | null;
  countries: string[];
  abv: AbvRange;
  families: string[];
  styles: string[];
  age: AgeFilter;
}

export const EMPTY_FILTERS: Filters = { category: null, countries: [], abv: 'all', families: [], styles: [], age: 'all' };

export const ABV_LABELS: Record<Exclude<AbvRange, 'all'>, string> = {
  le40: 'Jusqu’à 40 %',
  '40to46': '40,1 à 46 %',
  gt46: 'Plus de 46 %',
};

/** Caractéristiques de type qui servent de « style » dans les filtres. */
const STYLE_KEYS = ['whisky_style', 'peat_level', 'gin_style', 'raw_material', 'tequila_class', 'mezcal_category', 'cru', 'appellation'];

export interface StyleOption {
  value: string;
  label: string;
}

export function styleOptions(b: PublicBottle): StyleOption[] {
  const out: StyleOption[] = b.typeDetails
    .filter((d) => STYLE_KEYS.includes(d.key) && typeof d.code === 'string')
    .map((d) => ({ value: `${d.key}:${String(d.code)}`, label: String(d.value) }));
  if (b.character) out.push({ value: `character:${b.character}`, label: b.character });
  return out;
}

export function hasAgeStatement(b: PublicBottle): boolean {
  return b.ageYears !== null || /\d/.test(b.age ?? '');
}

function inAbv(abv: number | null, range: AbvRange): boolean {
  if (range === 'all') return true;
  if (abv === null) return false;
  if (range === 'le40') return abv <= 40;
  if (range === '40to46') return abv > 40 && abv <= 46;
  return abv > 46;
}

export function applyFilters(bottles: PublicBottle[], f: Filters): PublicBottle[] {
  return bottles.filter(
    (b) =>
      (f.category === null || b.categoryKey === f.category) &&
      (f.countries.length === 0 || (b.country !== null && f.countries.includes(b.country))) &&
      inAbv(b.abv, f.abv) &&
      f.families.every((fam) => b.aromaFamilies.includes(fam)) &&
      (f.styles.length === 0 || styleOptions(b).some((s) => f.styles.includes(s.value))) &&
      (f.age === 'all' || (f.age === 'with') === hasAgeStatement(b)),
  );
}

/** Nombre de filtres secondaires actifs (hors catégorie, qui a son propre sélecteur). */
export function activeCount(f: Filters): number {
  return f.countries.length + f.families.length + f.styles.length + (f.abv !== 'all' ? 1 : 0) + (f.age !== 'all' ? 1 : 0);
}

const collator = new Intl.Collator('fr', { sensitivity: 'base', numeric: true });

export function sortBottles(bottles: PublicBottle[], sort: SortKey, categoryOrder: string[]): PublicBottle[] {
  const byName = (a: PublicBottle, b: PublicBottle) => collator.compare(a.name, b.name);
  const rank = (b: PublicBottle) => {
    const i = categoryOrder.indexOf(b.categoryKey ?? '');
    return i === -1 ? Number.MAX_SAFE_INTEGER : i;
  };
  const list = [...bottles];
  if (sort === 'category') return list.sort((a, b) => rank(a) - rank(b) || byName(a, b));
  if (sort === 'recent') return list.sort((a, b) => (b.addedAt ?? '').localeCompare(a.addedAt ?? '') || byName(a, b));
  return list.sort(byName);
}

/** Options proposées à partir des références de la catégorie courante (jamais de choix vide). */
export function availableOptions(bottles: PublicBottle[]) {
  const countries = [...new Set(bottles.map((b) => b.country).filter((c): c is string => !!c))].sort(collator.compare);
  const families = [...new Set(bottles.flatMap((b) => b.aromaFamilies))];
  const styles = new Map<string, string>();
  for (const b of bottles) for (const s of styleOptions(b)) styles.set(s.value, s.label);
  const abv = (Object.keys(ABV_LABELS) as Exclude<AbvRange, 'all'>[]).filter((r) => bottles.some((b) => inAbv(b.abv, r)));
  const withAge = bottles.some(hasAgeStatement);
  const withoutAge = bottles.some((b) => !hasAgeStatement(b));
  return {
    countries,
    families,
    styles: [...styles.entries()].map(([value, label]) => ({ value, label })).sort((a, b) => collator.compare(a.label, b.label)),
    abv,
    age: withAge && withoutAge,
  };
}
