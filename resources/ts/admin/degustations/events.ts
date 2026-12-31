import { matches } from '../ListTools';
import type { EventSummary } from './types';

/** Rangement de la liste, tiré de l'état réel et de la date prévue : « à venir » est un brouillon daté d'aujourd'hui ou plus tard. */
export type Stage = 'en_cours' | 'a_venir' | 'brouillon' | 'terminee';
export const STAGE_LABELS: Record<Stage, string> = { en_cours: 'En cours', a_venir: 'À venir', brouillon: 'Brouillon', terminee: 'Terminée' };
const ORDER: Stage[] = ['en_cours', 'a_venir', 'brouillon', 'terminee'];

export const stageOf = (e: Pick<EventSummary, 'status' | 'held_on'>, today: string): Stage =>
  e.status === 'brouillon' ? (e.held_on !== null && e.held_on >= today ? 'a_venir' : 'brouillon') : e.status;

/** En cours, à venir (la plus proche d'abord), brouillons, terminées (les plus récentes d'abord). */
export function arrange(events: EventSummary[], today: string, stage: Stage | 'toutes', query: string): (EventSummary & { stage: Stage })[] {
  return events
    .map((e) => ({ ...e, stage: stageOf(e, today) }))
    .filter((e) => (stage === 'toutes' || e.stage === stage) && matches(e.title, query))
    .sort((a, b) => {
      if (a.stage !== b.stage) return ORDER.indexOf(a.stage) - ORDER.indexOf(b.stage);
      const [x, y] = [a.held_on ?? '', b.held_on ?? ''];
      return a.stage === 'a_venir' ? x.localeCompare(y) : y.localeCompare(x);
    });
}
