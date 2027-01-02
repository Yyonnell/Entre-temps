import { normalize } from './search';
import type { PublicBottle, RefItem } from './types';

/** Comparateur (1b-C) : 2 à 4 références de la carte, calculs locaux seulement. */
export const MAX_COMPARE = 4;

const KEY = 'et.carte.comparaison';
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

/** Sélection gardée le temps de l'onglet (identifiants seulement, jamais le contenu). */
export function loadSelection(): string[] {
  try {
    const raw: unknown = JSON.parse(window.sessionStorage.getItem(KEY) ?? '[]');
    return Array.isArray(raw) ? raw.filter((v): v is string => typeof v === 'string' && UUID.test(v)).slice(0, MAX_COMPARE) : [];
  } catch {
    return [];
  }
}

export function saveSelection(ids: string[]): void {
  try {
    if (!ids.length) window.sessionStorage.removeItem(KEY);
    else window.sessionStorage.setItem(KEY, JSON.stringify(ids.slice(0, MAX_COMPARE)));
  } catch {
    /* stockage indisponible : la sélection reste en mémoire */
  }
}

export function clearSelection(): void {
  try {
    window.sessionStorage.removeItem(KEY);
  } catch {
    /* rien à effacer */
  }
}

export interface AxisRow {
  key: string;
  label: string;
  /** null = inconnu (jamais confondu avec 0 = absent). */
  values: (number | null)[];
  /** Intensité estimée (non confirmée par une source), à signaler comme sur la fiche. */
  estimated: boolean[];
  differs: boolean;
  spread: number;
}

export function axisRows(bottles: PublicBottle[], axes: RefItem[]): AxisRow[] {
  return axes
    .map((a) => {
      const values = bottles.map((b) => b.axes[a.key]?.value ?? null);
      const estimated = bottles.map((b) => b.axes[a.key]?.certainty === 'estimated');
      const known = values.filter((v): v is number => v !== null);
      const spread = known.length >= 2 ? Math.max(...known) - Math.min(...known) : 0;
      return { key: a.key, label: a.label, values, estimated, differs: spread > 0, spread };
    })
    .filter((r) => r.values.some((v) => v !== null));
}

/**
 * Ce que les profils permettent de conclure : `none` tant que moins de deux axes sont connus d'au moins deux
 * références, `partial` quand une intensité manque quelque part, `full` sinon. Une valeur inconnue n'est jamais un zéro.
 */
export type Basis = 'none' | 'partial' | 'full';

/** Synthèse : les écarts les plus nets (au moins 2 niveaux), ce qui est commun et la solidité de la comparaison. */
export function summary(bottles: PublicBottle[], rows: AxisRow[]): { differences: string[]; common: string[]; basis: Basis; missing: string[] } {
  const comparable = rows.filter((r) => r.values.filter((v) => v !== null).length >= 2);
  const missing = bottles.filter((_, i) => rows.some((r) => r.values[i] === null)).map((b) => b.name);
  const basis: Basis = comparable.length < 2 ? 'none' : missing.length ? 'partial' : 'full';
  const differences = rows
    .filter((r) => r.spread >= 2)
    .sort((a, b) => b.spread - a.spread)
    .slice(0, 3)
    .map((r) => {
      const max = Math.max(...r.values.filter((v): v is number => v !== null));
      const names = bottles.filter((_, i) => r.values[i] === max).map((b) => b.name);
      return `${r.label} : plus marqué pour ${names.join(', ')}`;
    });
  const [first, ...rest] = bottles;
  const common = (first?.tags ?? []).filter((t) => rest.every((b) => b.tags.some((u) => normalize(u) === normalize(t))));
  return { differences, common, basis, missing };
}

/**
 * Références proches de la sélection, par calcul local : écart moyen sur les axes
 * connus des deux côtés (au moins deux axes communs), plus mots-clés et familles partagés.
 */
export function suggestions(selected: PublicBottle[], pool: PublicBottle[], axes: RefItem[], count = 3): PublicBottle[] {
  if (!selected.length) return [];
  const ids = new Set(selected.map((b) => b.id));
  const score = (c: PublicBottle): number | null => {
    let total = 0;
    let n = 0;
    for (const s of selected) {
      for (const a of axes) {
        const x = s.axes[a.key]?.value;
        const y = c.axes[a.key]?.value;
        if (x !== undefined && y !== undefined) {
          total += Math.abs(x - y);
          n++;
        }
      }
    }
    if (n < 2 * selected.length) return null;
    const shared = selected.reduce(
      (k, s) => k + s.tags.filter((t) => c.tags.includes(t)).length + s.aromaFamilies.filter((f) => c.aromaFamilies.includes(f)).length,
      0,
    );
    return total / n - shared * 0.15;
  };
  return pool
    .filter((c) => !ids.has(c.id))
    .map((c) => ({ c, s: score(c) }))
    .filter((x): x is { c: PublicBottle; s: number } => x.s !== null && x.s <= 1.5)
    .sort((a, b) => a.s - b.s || a.c.name.localeCompare(b.c.name, 'fr'))
    .slice(0, count)
    .map((x) => x.c);
}

export function toggleSelected(list: string[], id: string): { list: string[]; full: boolean } {
  if (list.includes(id)) return { list: list.filter((x) => x !== id), full: false };
  if (list.length >= MAX_COMPARE) return { list, full: true };
  return { list: [...list, id], full: false };
}

/**
 * Valeurs identiques pour « Différences seulement » : textes comparés sans tenir compte
 * de la casse, des accents ni des espaces ; deux « non renseigné » sont identiques.
 */
export function sameValues(values: (string | null | undefined)[]): boolean {
  const norm = values.map((v) => (v ? normalize(v).replace(/\s+/g, ' ').trim() : ''));
  return norm.every((v) => v === norm[0]);
}

/** Mots-clés identiques, quel que soit leur ordre. */
export function sameTags(lists: string[][]): boolean {
  return sameValues(lists.map((l) => l.map(normalize).sort().join('|')));
}

/**
 * Lot 8b-2 : lignes « L'avis des hôtes » du comparateur, une par auteur. Regroupées par clé publique stable,
 * jamais par nom : deux noms affichés identiques restent deux auteurs, distingués par un numéro.
 */
export function hostLines(bottles: PublicBottle[]): { key: string; label: string; scores: (number | null)[]; comments: (string | null)[] }[] {
  const keys = [...new Map(bottles.flatMap((b) => (b.hosts ?? []).map((h) => [h.key, h.name] as const))).entries()];
  return keys.map(([key, name], i) => {
    const twin = keys.filter(([, n]) => n === name).length > 1;
    const of = (b: PublicBottle) => b.hosts?.find((h) => h.key === key);
    return {
      key,
      label: twin ? `${name} (${i + 1})` : name,
      scores: bottles.map((b) => of(b)?.score ?? null),
      comments: bottles.map((b) => of(b)?.comment ?? null),
    };
  });
}
