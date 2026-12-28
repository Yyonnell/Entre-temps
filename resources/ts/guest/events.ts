import { requestJson } from '../shared/http';
import { hashOfLink } from './access';

/**
 * Dégustations organisées côté invité (lot 6e-2, décision 0038). Le jeton du lien dédié arrive dans
 * le fragment « #degustation=… » : jamais envoyé au serveur par le navigateur, effacé de l'adresse.
 */
export const EVENT_FRAGMENT_KEY = 'degustation';

export function extractEventToken(hash: string): string | null {
  const raw = hash.startsWith('#') ? hash.slice(1) : hash;
  if (!raw) return null;
  const token = new URLSearchParams(raw).get(EVENT_FRAGMENT_KEY);
  if (!token || !/^[A-Za-z0-9_-]{43}$/.test(token)) return null;
  return token;
}

/** Jeton d'une dégustation dans un lien de ce site ; null sinon. */
export const eventTokenFromLink = (link: string, origin?: string): string | null => extractEventToken(hashOfLink(link, origin) ?? '');

export type EventStatus = 'brouillon' | 'en_cours' | 'terminee';

export interface EventSummary {
  id: string;
  title: string;
  held_on: string | null;
  theme: string | null;
  mode: 'classique' | 'aveugle' | 'progressive';
  status: EventStatus;
}

export interface Glass {
  position: number;
  revealed: boolean;
  rating: number | null;
  comment: string | null;
  in_notebook: boolean;
  /** Présents seulement une fois le verre dévoilé. */
  name?: string;
  bottle?: string | null;
  can_add?: boolean;
  /** Résultats du groupe, seulement une fois la dégustation terminée. */
  results?: { count: number; average: number | null; favourites: number };
}

export interface EventDetail extends EventSummary {
  participants: number;
  glasses: Glass[];
}

const base = '/api/card/moi/degustations-organisees';
const scoped = (ref: string) => ({ 'X-Carnet-Ref': ref });

export const eventsApi = {
  list: (ref: string) => requestJson<{ events: EventSummary[] }>('GET', base, undefined, scoped(ref)),
  join: (ref: string, token: string) => requestJson<{ event: EventDetail }>('POST', `${base}/rejoindre`, { token }, scoped(ref)),
  show: (ref: string, id: string) => requestJson<{ event: EventDetail }>('GET', `${base}/${id}`, undefined, scoped(ref)),
  rate: (ref: string, id: string, position: number, rating: number | null, comment: string) =>
    requestJson<{ event: EventDetail }>('PUT', `${base}/${id}/verres/${position}`, { rating, comment }, scoped(ref)),
  toNotebook: (ref: string, id: string, position: number) => requestJson<{ event: EventDetail }>('POST', `${base}/${id}/verres/${position}/carnet`, undefined, scoped(ref)),
};

/** Libellé d'un verre : numéro tant qu'il est masqué, nom une fois dévoilé. */
export function glassLabel(g: Glass): string {
  return g.revealed && g.name ? `Verre ${g.position} · ${g.name}` : `Verre ${g.position}`;
}
