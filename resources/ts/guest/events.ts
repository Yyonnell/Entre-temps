import type { Perceptions } from '../shared/AromaScales';
import { HttpError, requestJson } from '../shared/http';
import type { GroupResults, Sheet } from '../shared/tasting';
import { hashOfLink } from './access';
import { notebookError } from './notebook';
import type { RefItem } from './types';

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
  /** Participation d'un compte ; sinon, de ce seul appareil (décision 0062). Les deux restent séparées. */
  account: boolean;
  /** Invitation de l'hôte pas encore ouverte. */
  invited?: boolean;
}

export interface Glass {
  position: number;
  /** Repère du verre : son avis le suit si l'ordre change. */
  key: string;
  revealed: boolean;
  rating: number | null;
  comment: string | null;
  perceptions: Perceptions;
  /** Verre que l'invité n'a pas goûté. */
  skipped: boolean;
  in_notebook: boolean;
  /** Dégustation finie : verre réellement servi, et non seulement prévu. */
  served?: boolean;
  /** Présents seulement une fois le verre dévoilé. */
  name?: string;
  bottle?: string | null;
  can_add?: boolean;
  /** Fiche publique de la bouteille ; null si elle n'est plus sur la carte. */
  sheet?: Sheet | null;
  /** Résultats du groupe, quand l'hôte les montre. */
  results?: GroupResults;
}

export interface EventDetail extends EventSummary {
  participants: number;
  /** Numéro du verre en cours, choisi par l'hôte. */
  current: number | null;
  /** Prénom facultatif donné sans compte, vu des hôtes. */
  name: string | null;
  axes: RefItem[];
  /** Verres ajoutés d'eux-mêmes au carnet de ce participant : aucun ajout à la main. */
  auto_notebook?: boolean;
  glasses: Glass[];
}

/** Avis complet sur un verre ; `tasted` faux : pas goûté, l'avis est effacé. */
export interface GlassOpinion {
  rating: number | null;
  comment: string;
  perceptions: Perceptions;
  tasted?: boolean;
}

const base = '/api/card/moi/degustations-organisees';
const scoped = (ref: string) => ({ 'X-Carnet-Ref': ref });

type One = { event: EventDetail };

/** Mêmes gestes avec Mon carnet ou par le seul QR de l'événement (décision 0062). */
export interface EventsAccess {
  list: () => Promise<{ events: EventSummary[] }>;
  join: (token: string) => Promise<One>;
  show: (id: string) => Promise<One>;
  rate: (id: string, glass: Pick<Glass, 'position' | 'key'>, opinion: GlassOpinion) => Promise<One>;
}

const access = (at: string, headers: Record<string, string>): EventsAccess => ({
  list: () => requestJson('GET', at, undefined, headers),
  join: (token) => requestJson('POST', `${at}/rejoindre`, { token }, headers),
  show: (id) => requestJson('GET', `${at}/${id}`, undefined, headers),
  rate: (id, glass, opinion) => requestJson('PUT', `${at}/${id}/verres/${glass.position}`, { ...opinion, glass: glass.key }, headers),
});

const deviceBase = '/api/card/degustation';
const device = access(deviceBase, {});

export const eventsApi = {
  /** Sans compte : seulement les dégustations rejointes sur cet appareil. */
  device: {
    ...device,
    rename: (id: string, name: string) => requestJson<{ ok: true }>('PUT', `${deviceBase}/${id}/prenom`, { name: name || null }),
  },
  /** Avec Mon carnet : ses participations, puis celles de cet appareil sans compte, consultées sans jamais être reliées. */
  account: (ref: string) => ({
    ...access(base, scoped(ref)),
    list: async (): Promise<{ events: EventSummary[] }> => {
      const [own, here] = await Promise.all([access(base, scoped(ref)).list(), device.list()]);
      return { events: [...own.events, ...here.events.filter((e) => !e.account)] };
    },
    /** Copie privée, sur demande, des verres appréciés sans compte sur cet appareil. */
    deviceToNotebook: (id: string) => requestJson<One>('POST', `${base}/${id}/appareil/carnet`, undefined, scoped(ref)),
    toNotebook: (id: string, glass: Pick<Glass, 'position' | 'key'>) => requestJson<One>('POST', `${base}/${id}/verres/${glass.position}/carnet`, { glass: glass.key }, scoped(ref)),
    allToNotebook: (id: string) => requestJson<One>('POST', `${base}/${id}/carnet`, undefined, scoped(ref)),
  }),
};

export const eventError = (e: unknown): string =>
  e instanceof HttpError && e.status === 403
    ? 'Ton hôte a fermé ton accès à cette dégustation.'
    : e instanceof HttpError && e.status === 429
      ? 'Trop d’essais. Réessaie dans une minute.'
      : notebookError(e);

/** Participation active : à reprendre depuis l'accueil du carnet. Une seule par dégustation, celle du compte d'abord. */
export const activeEvents = (events: EventSummary[]): EventSummary[] =>
  events.filter((e, i) => e.status !== 'terminee' && events.findIndex((x) => x.id === e.id) === i).sort((a, b) => Number(b.status === 'en_cours') - Number(a.status === 'en_cours'));

/** Repère d'une participation : la même dégustation peut être suivie avec le compte et, à part, sur cet appareil. */
export const visitKey = (e: Pick<EventSummary, 'id' | 'account'>): string => (e.account ? e.id : `${e.id}:appareil`);

/** Dégustation ouverte dans cet onglet, retrouvée après un rechargement ; un simple identifiant, sans aucun accès. */
const OPEN_KEY = 'et-degustation-ouverte';
/** Bilan affiché au moment d'un rechargement : gardé avec la page, oublié dès qu'un autre lien est ouvert. */
const shownIn = (state: unknown): string | null => {
  const id = (state as { bilan?: unknown } | null)?.bilan;
  return typeof id === 'string' ? id : null;
};
let finishedOne = typeof history === 'undefined' ? null : shownIn(history.state);

export const openEvent = {
  get: (): string | null => {
    try {
      return sessionStorage.getItem(OPEN_KEY) ?? finishedOne;
    } catch {
      return finishedOne;
    }
  },
  /** Une dégustation terminée n'est rouverte que par un rechargement de cette même page. */
  set: (id: string | null, finished = false): void => {
    finishedOne = finished ? id : null;
    if (shownIn(history.state) !== finishedOne) history.replaceState({ ...(history.state as object | null), bilan: finishedOne ?? undefined }, '');
    try {
      if (id && !finished) sessionStorage.setItem(OPEN_KEY, id);
      else sessionStorage.removeItem(OPEN_KEY);
    } catch {
      // Stockage refusé : la dégustation reste parmi celles de l'invité.
    }
  },
};

/** Un avis donné, même partiel ; « pas goûté » n'en est pas un. */
export const isRated = (g: Glass): boolean => g.rating !== null || g.comment !== null || Object.keys(g.perceptions).length > 0;

/** Verre terminé pour l'invité : un avis, ou pas goûté. */
export const isDone = (g: Glass): boolean => g.skipped || isRated(g);

/** Libellé d'un verre : numéro tant qu'il est masqué, nom une fois dévoilé. */
export function glassLabel(g: Glass): string {
  return g.revealed && g.name ? `Verre ${g.position} · ${g.name}` : `Verre ${g.position}`;
}
