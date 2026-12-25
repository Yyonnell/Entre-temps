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

export const notebookApi = {
  me: () => requestJson<Identity>('GET', base),
  requestLink: (email: string) => requestJson<{ ok: true }>('POST', `${base}/lien`, { email }),
  consume: (token: string) => requestJson<Identity>('POST', `${base}/connexion`, { token }),
  leave: () => requestJson('DELETE', `${base}/session`),
  closeOthers: () => requestJson<{ closedSessions: number }>('POST', `${base}/sessions/fermeture`),
  erase: () => requestJson('DELETE', base),
  removeDevice: (id: string) => requestJson<{ closedSessions: number }>('DELETE', `${base}/cles/${id}`),

  async addDevice(name: string): Promise<DeviceKey> {
    const { options } = await requestJson<{ options: CreationOptionsJSON }>('POST', `${base}/cles/options`);
    const credential = (await navigator.credentials.create({ publicKey: creationOptionsFromJSON(options) })) as PublicKeyCredential | null;
    if (!credential) throw new DOMException('', 'NotAllowedError');
    const r = await requestJson<{ passkey: DeviceKey }>('POST', `${base}/cles`, { name, credential: credentialToJSON(credential) });
    return r.passkey;
  },

  async loginWithDevice(): Promise<Identity> {
    const { options } = await requestJson<{ options: RequestOptionsJSON }>('POST', `${base}/cles/connexion/options`);
    const credential = (await navigator.credentials.get({ publicKey: requestOptionsFromJSON(options) })) as PublicKeyCredential | null;
    if (!credential) throw new DOMException('', 'NotAllowedError');
    return requestJson<Identity>('POST', `${base}/cles/connexion`, { credential: credentialToJSON(credential) });
  },
};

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

export interface NotebookData {
  tastings: Tasting[];
  favorites: NotebookBottle[];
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

export const notebookData = {
  load: () => requestJson<NotebookData>('GET', carnet),
  add: (bottle: string, input: TastingInput, clientKey: string) =>
    requestJson<{ tasting: Tasting }>('POST', `${carnet}/degustations`, { bottle, client_key: clientKey, ...input }),
  update: (id: string, input: TastingInput) => requestJson<{ tasting: Tasting }>('PUT', `${carnet}/degustations/${id}`, input),
  remove: (id: string) => requestJson('DELETE', `${carnet}/degustations/${id}`),
  favorite: (bottle: string, on: boolean) => requestJson<{ favorites: string[] }>(on ? 'PUT' : 'DELETE', `${carnet}/favoris/${bottle}`),
  exportUrl: `${carnet}/export`,
};
