import { matches } from '../ListTools';
import type { HistoryRating } from '../collection/api';

export interface HistoryFilters {
  query: string;
  category: string;
  /** Nombre de jours (« 30 »), ou année (« a2025 »). */
  period: string;
  score: string;
}
export const NO_FILTER: HistoryFilters = { query: '', category: '', period: '', score: '' };

export const SCORES: Record<string, { label: string; keep: (s: number | null) => boolean }> = {
  '90': { label: '90 et plus', keep: (s) => s !== null && s >= 90 },
  '80': { label: '80 à 89', keep: (s) => s !== null && s >= 80 && s < 90 },
  '70': { label: '70 à 79', keep: (s) => s !== null && s >= 70 && s < 80 },
  '0': { label: 'Moins de 70', keep: (s) => s !== null && s < 70 },
  aucune: { label: 'Sans note', keep: (s) => s === null },
};

const daysBefore = (today: string, days: number) => new Date(Date.parse(`${today}T12:00:00Z`) - days * 86_400_000).toISOString().slice(0, 10);

/** Historique filtré, le plus récent d'abord. Chaque évaluation reste distincte, même deux le même jour. */
export function filterHistory(list: HistoryRating[], f: HistoryFilters, today: string, brandOf: (id: string) => string | null = () => null): HistoryRating[] {
  return list.filter(
    (r) =>
      matches([r.bottle.name, brandOf(r.bottle.id), r.bottle.category].filter(Boolean).join(' '), f.query) &&
      (f.category === '' || r.bottle.category === f.category) &&
      (f.period === '' || (r.ratedOn !== null && (f.period.startsWith('a') ? r.ratedOn.startsWith(f.period.slice(1)) : r.ratedOn >= daysBefore(today, Number(f.period))))) &&
      (f.score === '' || SCORES[f.score]!.keep(r.score100)),
  );
}

/** Groupes dans l'ordre reçu : par jour, ou par bouteille d'après son repère. */
export function groupHistory(list: HistoryRating[], by: 'date' | 'bouteille'): { key: string; items: HistoryRating[] }[] {
  const groups = new Map<string, HistoryRating[]>();
  for (const r of list) {
    const key = by === 'date' ? (r.ratedOn ?? '') : r.bottle.id;
    groups.set(key, [...(groups.get(key) ?? []), r]);
  }
  return [...groups].map(([key, items]) => ({ key, items }));
}
