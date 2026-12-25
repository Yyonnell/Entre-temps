import { HttpError, requestJson } from '../shared/http';
import { credentialToJSON, creationOptionsFromJSON, requestOptionsFromJSON, type CreationOptionsJSON, type RequestOptionsJSON } from '../shared/webauthn';

/** Identité invitée de Mon carnet (lot 3b). Aucune donnée n'est gardée sur l'appareil. */
export interface DeviceKey {
  id: string;
  name: string;
  createdAt: string | null;
  lastUsedAt: string | null;
}

export type Identity = { identified: false } | { identified: true; ref: string; email: string; devices: DeviceKey[] };

const base = '/api/card/moi';
const scoped = (ref: string) => ({ 'X-Carnet-Ref': ref });

/**
 * Réponses d'identité obsolètes : toute lecture d'identité est numérotée, et toute action qui change
 * l'invité (lien, appareil, sortie, effacement) invalide les lectures encore en cours. Une lecture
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
  consume: (token: string) => changing(() => requestJson<Identity>('POST', `${base}/connexion`, { token })),
  leave: () => changing(() => requestJson('DELETE', `${base}/session`)),
  // Actions sensibles : liées au carnet affiché (409 guest_changed si un autre invité est connecté entre-temps).
  closeOthers: (ref: string) => requestJson<{ closedSessions: number }>('POST', `${base}/sessions/fermeture`, undefined, scoped(ref)),
  erase: (ref: string) => changing(() => requestJson('DELETE', base, undefined, scoped(ref))),
  removeDevice: (ref: string, id: string) => requestJson<{ closedSessions: number }>('DELETE', `${base}/cles/${id}`, undefined, scoped(ref)),

  async addDevice(ref: string, name: string): Promise<DeviceKey> {
    const { options } = await requestJson<{ options: CreationOptionsJSON }>('POST', `${base}/cles/options`, undefined, scoped(ref));
    const credential = (await navigator.credentials.create({ publicKey: creationOptionsFromJSON(options) })) as PublicKeyCredential | null;
    if (!credential) throw new DOMException('', 'NotAllowedError');
    const r = await requestJson<{ passkey: DeviceKey }>('POST', `${base}/cles`, { name, credential: credentialToJSON(credential) }, scoped(ref));
    return r.passkey;
  },

  loginWithDevice: (): Promise<Identity> => changing(() => loginWithDevice()),
};

async function loginWithDevice(): Promise<Identity> {
  const { options } = await requestJson<{ options: RequestOptionsJSON }>('POST', `${base}/cles/connexion/options`);
  const credential = (await navigator.credentials.get({ publicKey: requestOptionsFromJSON(options) })) as PublicKeyCredential | null;
  if (!credential) throw new DOMException('', 'NotAllowedError');
  return requestJson<Identity>('POST', `${base}/cles/connexion`, { credential: credentialToJSON(credential) });
}

/** Message lisible pour l'invité ; jamais de détail technique. */
export function notebookError(e: unknown): string {
  if (e instanceof DOMException) {
    if (e.name === 'NotAllowedError') return 'Opération annulée ou délai dépassé.';
    if (e.name === 'InvalidStateError') return 'Cet appareil est déjà reconnu.';
    return 'La reconnaissance de cet appareil n’est pas possible ici.';
  }
  if (e instanceof HttpError) {
    if (e.status === 422) {
      const errors = e.body.errors as Record<string, string[]> | undefined;
      return errors ? (Object.values(errors)[0]?.[0] ?? 'Valeur invalide.') : 'Valeur invalide.';
    }
    if (e.status === 429) return 'Trop de demandes. Réessayez dans quelques minutes.';
    if (e.status === 503) return 'L’envoi d’e-mails est momentanément indisponible. Réessayez plus tard.';
    if (e.status === 401) return 'Votre identification a expiré. Demandez un nouveau lien.';
    if (e.status === 409 && e.code === 'guest_changed') return 'Un autre carnet a été ouvert dans ce navigateur : rien n’a été modifié.';
  }
  return 'L’action a échoué. Réessayez.';
}

/* ---- Mon carnet : dégustations et favoris (lot 3c) ---- */

export type BottleState = 'available' | 'finished' | 'removed';

export interface NotebookBottle {
  /** Identifiant seulement si la référence est à la carte. */
  id: string | null;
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
}

export interface NotebookFavorite {
  /** Identifiant propre au favori (retrait possible même hors carte). */
  id: string;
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
}

/** Échelle à 5 niveaux (CDC §5), identique à celle du serveur. */
export const RATING_LABELS: Record<number, string> = {
  1: 'Pas mon goût',
  2: 'Peu apprécié',
  3: 'Agréable',
  4: 'Très apprécié',
  5: 'Coup de cœur',
};

/** Date du jour à Zurich (AAAA-MM-JJ), quel que soit le fuseau de l'appareil. */
export function todayInZurich(now = new Date()): string {
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'Europe/Zurich', year: 'numeric', month: '2-digit', day: '2-digit' }).format(now);
}

/** Dégustations regroupées par date, de la plus récente à la plus ancienne (ordre du serveur conservé). */
export function groupByDate(tastings: Tasting[]): { date: string; items: Tasting[] }[] {
  const groups: { date: string; items: Tasting[] }[] = [];
  for (const t of [...tastings].sort((a, b) => (a.tastedOn < b.tastedOn ? 1 : a.tastedOn > b.tastedOn ? -1 : 0))) {
    const last = groups.at(-1);
    if (last && last.date === t.tastedOn) last.items.push(t);
    else groups.push({ date: t.tastedOn, items: [t] });
  }
  return groups;
}

/** Recherche par nom (sans accents ni casse) et filtre « coups de cœur » (note 5 ou favori). */
export function filterTastings(tastings: Tasting[], query: string, onlyFavorites: boolean, favoriteNames: Set<string>): Tasting[] {
  const fold = (s: string) => s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
  const q = fold(query.trim());
  return tastings.filter(
    (t) => (q === '' || fold(t.bottle.name).includes(q)) && (!onlyFavorites || t.rating === 5 || favoriteNames.has(t.bottle.name)),
  );
}

const carnet = `${base}/carnet`;

/**
 * Chaque lecture ou écriture annonce le carnet affiché (repère opaque `ref`) : si le cookie désigne
 * entre-temps un autre invité (autre onglet), le serveur refuse (409 guest_changed) sans rien lire ni écrire.
 */

export function isGuestChanged(e: unknown): boolean {
  return e instanceof HttpError && e.status === 409 && e.code === 'guest_changed';
}

export const notebookData = {
  load: (ref: string) => requestJson<NotebookData>('GET', carnet, undefined, scoped(ref)),
  add: (ref: string, bottle: string, input: TastingInput, clientKey: string) =>
    requestJson<{ tasting: Tasting }>('POST', `${carnet}/degustations`, { bottle, client_key: clientKey, ...input }, scoped(ref)),
  update: (ref: string, id: string, input: TastingInput) => requestJson<{ tasting: Tasting }>('PUT', `${carnet}/degustations/${id}`, input, scoped(ref)),
  remove: (ref: string, id: string) => requestJson('DELETE', `${carnet}/degustations/${id}`, undefined, scoped(ref)),
  favorite: (ref: string, bottle: string, on: boolean) => requestJson(on ? 'PUT' : 'DELETE', `${carnet}/favoris/${bottle}`, undefined, scoped(ref)),
  removeFavorite: (ref: string, id: string) => requestJson('DELETE', `${carnet}/favoris-enregistres/${id}`, undefined, scoped(ref)),
  profile: (ref: string) => requestJson<GuestProfile>('GET', `${carnet}/profil`, undefined, scoped(ref)),
  saveProfile: (ref: string, enabled: boolean, corrections: Record<string, Correction> = {}) =>
    requestJson<GuestProfile>('PUT', `${carnet}/profil`, { enabled, corrections }, scoped(ref)),
  exportUrl: (ref: string) => `${carnet}/export?ref=${encodeURIComponent(ref)}`,
};

/** Profil gustatif facultatif (lot 3d) : suggestion déduite de Mon carnet, corrigeable par l'invité. */
export type Correction = 1 | 2 | 3 | 4 | 5 | 'ignore';

export interface ProfileAxis {
  key: string;
  label: string;
  /** Niveau déduit (1 à 5) ; null si seules des références moins appréciées le renseignent. */
  suggested: number | null;
  trend: 'up' | 'down' | null;
  correction: Correction | null;
  /** Niveau retenu pour « Me conseiller » (correction, sinon déduction) ; null = non pris en compte. */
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

export type GuestProfile =
  | { enabled: false }
  | {
      enabled: true;
      liked: { name: string; why: string }[];
      disliked: { name: string; why: string }[];
      basis: { liked: number; disliked: number; unrated: number };
      axes: ProfileAxis[];
      families: { liked: ProfileFamily[]; disliked: ProfileFamily[] };
      categories: { name: string; count: number }[];
      confidence: string;
    };

/** Corrections actuelles, au format attendu par le serveur. */
export function profileCorrections(p: GuestProfile): Record<string, Correction> {
  if (!p.enabled) return {};
  return Object.fromEntries(p.axes.filter((a) => a.correction !== null).map((a) => [a.key, a.correction as Correction]));
}
