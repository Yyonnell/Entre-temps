import { matches } from '../ListTools';
import type { EventSummary } from './types';

const day = (e: EventSummary & { stage: Stage }) => e.held_on ?? (e.stage === 'brouillon' ? (e.created_at ?? '').slice(0, 10) : '');

/** Rangement de la liste, tiré de l'état réel et de la date prévue : « à venir » est un brouillon daté d'aujourd'hui ou plus tard. */
export type Stage = 'en_cours' | 'a_venir' | 'brouillon' | 'terminee';
export const STAGE_LABELS: Record<Stage, string> = { en_cours: 'En cours', a_venir: 'À venir', brouillon: 'Brouillon', terminee: 'Terminée' };
const ORDER: Stage[] = ['en_cours', 'a_venir', 'brouillon', 'terminee'];

export const stageOf = (e: Pick<EventSummary, 'status' | 'held_on'>, today: string): Stage =>
  e.status === 'brouillon' ? (e.held_on !== null && e.held_on >= today ? 'a_venir' : 'brouillon') : e.status;

/**
 * En cours, à venir, brouillons, terminées ; dans chaque groupe, date décroissante. Un brouillon sans date se range à sa date de
 * création (sans la montrer comme date prévue) ; ailleurs, une absence de date passe en dernier.
 */
export function arrange(events: EventSummary[], today: string, stage: Stage | 'toutes', query: string): (EventSummary & { stage: Stage })[] {
  return events
    .map((e) => ({ ...e, stage: stageOf(e, today) }))
    .filter((e) => (stage === 'toutes' || e.stage === stage) && matches(e.title, query))
    .sort((a, b) => ORDER.indexOf(a.stage) - ORDER.indexOf(b.stage) || day(b).localeCompare(day(a)) || (b.created_at ?? '').localeCompare(a.created_at ?? '') || b.id.localeCompare(a.id));
}
