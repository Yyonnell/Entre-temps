import type { Perceptions } from '../shared/AromaScales';
import type { Insight } from '../shared/TasteAnalysis';
import { HttpError, requestJson } from '../shared/http';

/**
 * Identité invitée de Mon carnet (lot 3b ; mot de passe : lot 3f, décision 0025). Aucune donnée d'un
 * carnet identifié n'est gardée sur l'appareil (sans compte : voir drafts.ts). `canSetPassword` : un lien e-mail vient d'être ouvert, le mot de passe peut être choisi sans l'ancien.
 */
export type Identity = { identified: false } | {
      identified: true;
      ref: string;
      firstName: string | null;
      email: string;
      hasPassword: boolean;
      canSetPassword: boolean;
    };

const base = '/api/card/moi';
const scoped = (ref: string) => ({ 'X-Carnet-Ref': ref });

/**
 * Réponses d'identité obsolètes : toute lecture d'identité est numérotée, et toute action qui change
 * l'invité (lien, mot de passe, sortie, effacement) invalide les lectures encore en cours. Une lecture
 * dépassée rend `null` et ne doit pas être appliquée.
 */
let identitySeq = 0;
const changing = <T>(p: () => Promise<T>) => {
  identitySeq += 1;
  return p().finally(() => {
    identitySeq += 1;
  });
};

export const notebookApi = {
  async me(): Promise<Identity | null> {
    const stamp = ++identitySeq;
    try {
      const me = await requestJson<Identity>('GET', base);
      return stamp === identitySeq ? me : null;
    } catch (e) {
      // Une erreur dépassée (401 d'un ancien invité…) ne doit pas non plus réinitialiser l'identité.
      if (stamp !== identitySeq) return null;
      throw e;
    }
  },
  requestLink: (email: string) => requestJson<{ ok: true }>('POST', `${base}/lien`, { email }),
  /** Inscription immédiate (décision 0061) : le carnet est ouvert dès la réponse. */
  register: (firstName: string, email: string, password: string, confirmation: string) =>
    changing(() => requestJson<Identity>('POST', `${base}/inscription`, { first_name: firstName, email, password, password_confirmation: confirmation })),
  consume: (token: string) => changing(() => requestJson<Identity>('POST', `${base}/connexion`, { token })),
  leave: () => changing(() => requestJson('DELETE', `${base}/session`)),
  // Actions sensibles : liées au carnet affiché (409 guest_changed si un autre invité est connecté entre-temps).
  closeOthers: (ref: string) => requestJson<{ closedSessions: number }>('POST', `${base}/sessions/fermeture`, undefined, scoped(ref)),
  erase: (ref: string) => changing(() => requestJson('DELETE', base, undefined, scoped(ref))),
  loginWithPassword: (email: string, password: string) =>
    changing(() => requestJson<Identity>('POST', `${base}/connexion-mot-de-passe`, { email, password })),
  setPassword: (ref: string, password: string, confirmation: string, current: string | null) =>
    requestJson<Identity>('PUT', `${base}/mot-de-passe`, { password, password_confirmation: confirmation, current_password: current }, scoped(ref)),
};

/** Message lisible pour l'invité ; jamais de détail technique. */
export function notebookError(e: unknown): string {
  if (e instanceof HttpError) {
    if (e.status === 422) {
      const errors = e.body.errors as Record<string, string[]> | undefined;
      return errors ? (Object.values(errors)[0]?.[0] ?? 'Valeur invalide.') : 'Valeur invalide.';
    }
    if (e.status === 429 && e.code === 'too_many_reviews') return 'Trop d’avis envoyés aujourd’hui. Ta dégustation reste gardée ici.';
    if (e.status === 429) return 'Trop d’essais. Réessaie dans quelques minutes, ou demande un lien par e-mail.';
    if (e.status === 503) return 'L’envoi d’e-mails est momentanément indisponible. Réessaie plus tard.';
    if (e.status === 401) return 'Ton identification a expiré. Reconnecte-toi.';
    if (e.status === 409 && e.code === 'guest_changed') return 'Un autre carnet a été ouvert dans ce navigateur : rien n’a été modifié.';
  }
  return 'L’action a échoué. Réessaie.';
}

/* ---- Mon carnet : dégustations et favoris (lot 3c) ---- */

export type BottleState = 'available' | 'finished' | 'removed';

export interface NotebookBottle {
  /** Identifiant seulement si la référence est à la carte. */
  id: string | null;
  /** Repère opaque et stable, gardé quand la référence quitte la carte ; absent sur l'appareil. */
  key?: string | null;
  name: string;
  state: BottleState;
}

export interface Tasting {
  id: string;
  bottle: NotebookBottle;
  tastedOn: string;
  rating: number | null;
  comment: string | null;
  flavors: string[];
  perceptions: Perceptions;
  /** Dégustation organisée d'origine. */
  event?: string | null;
  /** Repère stable de cette dégustation organisée ; absent pour une soirée ancienne déjà effacée. */
  eventId?: string | null;
  /** Elle est encore ouverte à l'invité. */
  eventOpen?: boolean;
  /** Verre noté au début d'une dégustation organisée : prévu, pas encore dégusté. */
  planned?: boolean;
  /** Jour où l'avis a été donné, distinct du jour dégusté. */
  reviewedOn?: string | null;
  /** Transmise anonymement avant l'inscription : les hôtes ne la voient jamais avec ton identité. */
  sharedAnonymously?: boolean;
  /** Gardée sur l'appareil avant la connexion : les hôtes ne la voient pas. */
  isPrivate?: boolean;
  /** Sans compte : évaluation envoyée, à envoyer, ou gardée pour soi avant la décision 0094. */
  device?: 'sent' | 'told' | 'kept';
}

export interface NotebookFavorite {
  /** Identifiant propre au favori (retrait possible même hors carte). */
  id: string;
  isPrivate?: boolean;
  bottle: NotebookBottle;
}

export interface NotebookData {
  tastings: Tasting[];
  favorites: NotebookFavorite[];
  ratings: Record<string, string>;
}

export interface TastingInput {
  tasted_on: string;
  rating: number | null;
  comment: string;
  flavors: string[];
  perceptions: Perceptions;
}

/** Dégusté sans aucun avis : à évaluer quand on veut, jamais obligatoire. */
export const isPending = (t: { rating: number | null; comment: string | null; flavors: string[]; perceptions: Perceptions }): boolean =>
  t.rating === null && !t.comment?.trim() && t.flavors.length === 0 && Object.keys(t.perceptions).length === 0;

/** État d'une dégustation en un mot. */
export const opinionLabel = (t: Parameters<typeof isPending>[0] & { planned?: boolean }): string => (t.planned ? 'Prévu · pas encore goûté' : isPending(t) ? 'À évaluer' : t.rating ? RATING_LABELS[t.rating] : 'Dégusté · Sans évaluation');

/** Échelle à 5 niveaux (CDC §5), identique à celle du serveur. */
export const RATING_LABELS: Record<number, string> = {
  1: 'Pas mon goût',
  2: 'Peu apprécié',
  3: 'Agréable',
  4: 'Très apprécié',
  5: 'Coup de cœur',
};

export { todayInZurich } from '../shared/today';

/** Recherche par nom (sans accents ni casse) et filtre « coups de cœur » (note 5 ou favori). */
export function filterTastings(tastings: Tasting[], query: string, onlyFavorites: boolean, favoriteNames: Set<string>): Tasting[] {
  const fold = (s: string) => s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
  const q = fold(query.trim());
  return tastings.filter(
    (t) => (q === '' || fold(t.bottle.name).includes(q)) && (!onlyFavorites || t.rating === 5 || favoriteNames.has(t.bottle.name)),
  );
}

const carnet = `${base}/carnet`;

/** Avis transmis volontairement sans compte (décision 0056) : seul le secret gardé ici permet de le modifier ou de le retirer. */
export const anonymousApi = {
  send: (key: string, secret: string, bottle: string, input: TastingInput) =>
    requestJson<{ ok: true }>('POST', `${base}/avis-anonymes`, { key, secret, bottle, ...input }),
  update: (key: string, secret: string, input: TastingInput) => requestJson<{ ok: true }>('PUT', `${base}/avis-anonymes/${key}`, { secret, ...input }),
  withdraw: (key: string, secret: string) => requestJson<{ ok: true }>('DELETE', `${base}/avis-anonymes/${key}`, { secret }),
};

export interface AttachedTasting extends TastingInput {
  key: string;
  bottle: string;
  name: string;
  secret?: string;
}

/**
 * Chaque lecture ou écriture annonce le carnet affiché (repère opaque `ref`) : si le cookie désigne
 * entre-temps un autre invité (autre onglet), le serveur refuse (409 guest_changed) sans rien lire ni écrire.
 */

export function isGuestChanged(e: unknown): boolean {
  return e instanceof HttpError && e.status === 409 && e.code === 'guest_changed';
}

/** Cette page dit, avant l'enregistrement, ce que les hôtes verront (décision 0094) ; une page plus ancienne ne l'envoie pas. */
const INFORMED = { informed: true };
/** Ces champs seulement : une saisie reprise d'une page plus ancienne peut porter un ancien choix de partage. */
export const opinion = ({ tasted_on, rating, comment, flavors, perceptions }: TastingInput): TastingInput => ({ tasted_on, rating, comment, flavors, perceptions });

export const notebookData = {
  load: (ref: string) => requestJson<NotebookData>('GET', carnet, undefined, scoped(ref)),
  /** `separate` : autre dégustation, même si une entrée du jour attend encore un avis. */
  add: (ref: string, bottle: string, input: TastingInput, clientKey: string, separate: boolean) =>
    requestJson<{ tasting: Tasting }>('POST', `${carnet}/degustations`, { bottle, client_key: clientKey, separate, ...opinion(input), ...INFORMED }, scoped(ref)),
  attach: (ref: string, tastings: AttachedTasting[], favorites: { id: string; name: string }[]) =>
    requestJson<{ ok: true }>('POST', `${carnet}/rattachement`, { tastings, favorites }, scoped(ref)),
  update: (ref: string, id: string, input: TastingInput) => requestJson<{ tasting: Tasting }>('PUT', `${carnet}/degustations/${id}`, { ...opinion(input), ...INFORMED }, scoped(ref)),
  remove: (ref: string, id: string) => requestJson('DELETE', `${carnet}/degustations/${id}`, undefined, scoped(ref)),
  favorite: (ref: string, bottle: string, on: boolean) => requestJson(on ? 'PUT' : 'DELETE', `${carnet}/favoris/${bottle}`, undefined, scoped(ref)),
  removeFavorite: (ref: string, id: string) => requestJson('DELETE', `${carnet}/favoris-enregistres/${id}`, undefined, scoped(ref)),
  /** `type` : ses avis sur ce seul type de spiritueux, à lire seulement. */
  profile: (ref: string, type = '') => requestJson<GuestProfile>('GET', `${carnet}/profil${type ? `?type=${encodeURIComponent(type)}` : ''}`, undefined, scoped(ref)),
  /** Analyse approfondie, à la demande : le profil relu, avec elle. */
  analyse: (ref: string) => requestJson<GuestProfile>('POST', `${carnet}/profil/analyse`, {}, scoped(ref)),
  /** `validate` : un profil gardé privé jusque-là devient visible des hôtes, sur ce geste seulement. */
  saveProfile: (ref: string, enabled: boolean, corrections: Record<string, Correction> = {}, validate = false) =>
    requestJson<GuestProfile>('PUT', `${carnet}/profil`, { enabled, corrections, ...(validate ? { shared: true } : {}), ...INFORMED }, scoped(ref)),
  exportUrl: (ref: string) => `${carnet}/export?ref=${encodeURIComponent(ref)}`,
};

/** Profil gustatif, actif par défaut (décision 0061) : suggestion déduite de Mon carnet, corrigeable par l'invité. */
export type Correction = 1 | 2 | 3 | 4 | 5 | 'ignore';

export interface ProfileAxis {
  key: string;
  label: string;
  /** Niveau déduit (1 à 5) ; null si seules des références moins appréciées le renseignent. */
  suggested: number | null;
  /** Niveau précisé par l'analyse gardée (décision 0096) ; null : rien de plus que la déduction. */
  refined?: number | null;
  trend: 'up' | 'down' | null;
  correction: Correction | null;
  /** Niveau retenu pour « Me conseiller » (correction, sinon analyse, sinon déduction) ; null = non pris en compte. */
  effective: number | null;
  confidence: string;
  liked: string[];
  disliked: string[];
}

export interface ProfileFamily {
  key: string;
  label: string;
  count: number;
  names: string[];
}

export interface EnabledProfile {
  enabled: true;
  /** Visible des hôtes. */
  shared: boolean;
  liked: { name: string; why: string }[];
  disliked: { name: string; why: string }[];
  basis: { liked: number; disliked: number; unrated: number; tastings: number };
  axes: ProfileAxis[];
  families: { liked: ProfileFamily[]; disliked: ProfileFamily[] };
  /** Axes perçus plus ou moins fort que sur les fiches : une sensibilité, pas un goût. */
  perception: { key: string; label: string; side: 'up' | 'down' }[];
  categories: { name: string; count: number }[];
  /** Types déjà dégustés, même s'ils ne sont plus sur la carte. */
  types: { key: string; label: string }[];
  confidence: string;
  /** Niveaux retenus par type assez évalué, pour « Me conseiller » ; absents de la vue d'un seul type. */
  by_type?: Record<string, Record<string, number>>;
  /** Vue d'un seul type ; `min` : avis marqués nécessaires pour en tirer un profil. */
  type?: { key: string; label: string; min: number };
  /** Une analyse approfondie peut être demandée : décidé par le serveur, à chaque lecture. */
  can_deepen?: boolean;
  insight?: Insight | null;
}

export type GuestProfile = { enabled: false } | EnabledProfile;

/** Corrections actuelles, au format attendu par le serveur. */
export function profileCorrections(p: GuestProfile): Record<string, Correction> {
  if (!p.enabled) return {};
  return Object.fromEntries(p.axes.filter((a) => a.correction !== null).map((a) => [a.key, a.correction as Correction]));
}
