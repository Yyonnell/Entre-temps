import type { EventSummary } from './events';
import { isPending, type NotebookBottle, type Tasting } from './notebook';

/** Bouteille dont on ouvre « Mes évaluations » : repère stable, jamais le nom ; deux éditions restent séparées. */
export interface HistoryOf {
  key: string | null;
  id: string | null;
  name: string;
}

export const historyOf = (b: NotebookBottle): HistoryOf => ({ key: b.key ?? null, id: b.id, name: b.name });

export const sameBottle = (of: HistoryOf, b: NotebookBottle): boolean =>
  of.id !== null && b.id !== null ? of.id === b.id : of.key !== null && of.key === b.key;

/** Dégustations, avis et notes se comptent séparément : un verre prévu n'est rien de tout cela, un avis sans note n'est pas une note. */
export function summarize(all: Tasting[]) {
  const tasted = all.filter((t) => !t.planned);
  const rated = tasted.filter((t) => t.rating !== null);
  return {
    tastings: tasted.length,
    opinions: tasted.filter((t) => !isPending(t)).length,
    ratings: rated.length,
    average: rated.length === 0 ? null : rated.reduce((sum, t) => sum + t.rating!, 0) / rated.length,
    /** Notes dans l'ordre du temps, pour la courbe. */
    points: [...rated].sort((a, b) => a.tastedOn.localeCompare(b.tastedOn)).map((t) => ({ id: t.id, on: t.tastedOn, rating: t.rating! })),
  };
}

export type Kind = 'all' | 'own' | 'organised';
export type Entry = { type: 'one'; date: string; tasting: Tasting } | { type: 'event'; date: string; id: string; title: string; items: Tasting[]; all: Tasting[]; open: boolean; visits: EventSummary[] };

/**
 * Liste chronologique : une carte par soirée, d'après son repère stable, une carte par dégustation individuelle. `keep` porte la
 * recherche et les états : une soirée reste si l'une de ses bouteilles y répond, et ne montre alors que celles-ci. `visits` : ses
 * participations terminées. Sans bouteille au carnet, la soirée garde sa carte et son bilan, si `keepTitle` l'accepte.
 */
export function timeline(tastings: Tasting[], kind: Kind, keep: (t: Tasting) => boolean, visits: EventSummary[] = [], keepTitle: (title: string) => boolean = () => true): Entry[] {
  const events = new Map<string, Tasting[]>();
  for (const t of tastings) if (t.eventId) events.set(t.eventId, [...(events.get(t.eventId) ?? []), t]);
  const out: Entry[] = [];
  if (kind !== 'own') {
    for (const [id, all] of events) {
      const items = all.filter(keep);
      if (items.length > 0) out.push({ type: 'event', id, all, items, title: all[0]!.event ?? 'Dégustation', date: all.map((t) => t.tastedOn).sort().at(-1)!, open: all.some((t) => t.eventOpen), visits: visits.filter((v) => v.id === id) });
    }
    for (const v of visits)
      if (!events.has(v.id) && keepTitle(v.title) && !out.some((e) => e.type === 'event' && e.id === v.id))
        out.push({ type: 'event', id: v.id, all: [], items: [], title: v.title, date: v.held_on ?? '', open: true, visits: visits.filter((x) => x.id === v.id) });
  }
  // Soirée ancienne sans repère : montrée seule, comme organisée ; rien n'est réuni par ressemblance.
  for (const t of tastings) if (!t.eventId && (kind === 'all' || (kind === 'organised') === Boolean(t.event)) && keep(t)) out.push({ type: 'one', date: t.tastedOn, tasting: t });
  return out.sort((a, b) => b.date.localeCompare(a.date));
}
