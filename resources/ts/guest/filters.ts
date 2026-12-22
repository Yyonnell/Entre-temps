/** Filtres « Affiner » et tris de la carte (logique pure, testée par Vitest). */
import type { PublicBottle } from './types';

export type AbvRange = 'all' | 'le40' | '40to46' | 'gt46';
/** with : âge ou mention (12 ans, XO…) · nas : « sans mention d’âge » déclarée · unknown : non renseigné. */
export type AgeFilter = 'all' | 'with' | 'nas' | 'unknown';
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

const NAS = /^\s*(nas|n\.a\.s\.?|sans (mention d[’']\s?)?âge|non âgé)\s*$/i;

export type AgeKind = Exclude<AgeFilter, 'all'>;

/** Distingue un âge inconnu (rien de renseigné) d’une absence de mention d’âge déclarée (NAS). */
export function ageKind(b: PublicBottle): AgeKind {
  const text = (b.age ?? '').trim();
  if (b.ageYears !== null || (text !== '' && !NAS.test(text))) return 'with';
  return text !== '' ? 'nas' : 'unknown';
}

export const AGE_LABELS: Record<AgeKind, string> = {
  with: 'Avec mention d’âge',
  nas: 'Sans mention d’âge',
  unknown: 'Âge non renseigné',
};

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
      (f.age === 'all' || ageKind(b) === f.age),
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
  const ages = (Object.keys(AGE_LABELS) as AgeKind[]).filter((k) => bottles.some((b) => ageKind(b) === k));
  return {
    countries,
    families,
    styles: [...styles.entries()].map(([value, label]) => ({ value, label })).sort((a, b) => collator.compare(a.label, b.label)),
    abv,
    ages,
  };
}

type Options = ReturnType<typeof availableOptions>;

/**
 * Retire les critères devenus invisibles (absents de la catégorie courante, ou groupe masqué
 * faute de choix) : aucun filtre ne reste actif sans être affiché.
 */
export function pruneFilters(f: Filters, o: Options): Filters {
  const keep = (values: string[], allowed: string[]) => (allowed.length > 1 ? values.filter((v) => allowed.includes(v)) : []);
  return {
    ...f,
    countries: keep(f.countries, o.countries),
    families: keep(f.families, o.families),
    styles: keep(
      f.styles,
      o.styles.map((s) => s.value),
    ),
    abv: o.abv.length > 1 && f.abv !== 'all' && o.abv.includes(f.abv) ? f.abv : 'all',
    age: o.ages.length > 1 && f.age !== 'all' && o.ages.includes(f.age) ? f.age : 'all',
  };
}

export interface ActiveCriterion {
  key: string;
  label: string;
  remove: (f: Filters) => Filters;
}

/** Critères actifs, affichés en permanence sous la barre de recherche. */
export function activeCriteria(f: Filters, families: { key: string; label: string }[], styles: StyleOption[]): ActiveCriterion[] {
  const out: ActiveCriterion[] = [];
  for (const c of f.countries) out.push({ key: `c:${c}`, label: c, remove: (x) => ({ ...x, countries: x.countries.filter((v) => v !== c) }) });
  for (const k of f.families)
    out.push({ key: `f:${k}`, label: families.find((x) => x.key === k)?.label ?? k, remove: (x) => ({ ...x, families: x.families.filter((v) => v !== k) }) });
  for (const s of f.styles)
    out.push({ key: `s:${s}`, label: styles.find((x) => x.value === s)?.label ?? s, remove: (x) => ({ ...x, styles: x.styles.filter((v) => v !== s) }) });
  if (f.abv !== 'all') out.push({ key: 'abv', label: ABV_LABELS[f.abv], remove: (x) => ({ ...x, abv: 'all' }) });
  if (f.age !== 'all') out.push({ key: 'age', label: AGE_LABELS[f.age], remove: (x) => ({ ...x, age: 'all' }) });
  return out;
}
