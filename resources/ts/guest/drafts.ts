import { useSyncExternalStore } from 'react';
import { notebookData, type NotebookData, RATING_LABELS, type TastingInput } from './notebook';
import type { PublicBottle } from './types';

/**
 * Souvenirs d'un invité sans compte (mandat du 28.12, décision 0056) : gardés dans ce navigateur seulement, avec leur
 * date d'origine, jusqu'au rattachement réussi à son carnet. Seule une évaluation part aux hôtes, sans nom (décision 0094).
 */
export interface Draft extends TastingInput {
  /** Clé de l'appareil : la même pour l'avis anonyme et pour le carnet, donc jamais de doublon. */
  key: string;
  bottle: string;
  name: string;
  /** Preuve gardée ici pour modifier ou retirer l'avis transmis ; présente dès la tentative d'envoi. */
  secret?: string;
  /** Envoi confirmé par le serveur. */
  sent?: boolean;
  /** Évaluée en sachant que les hôtes la voient ; absent : souvenir plus ancien, gardé pour soi. */
  told?: boolean;
}

export interface Drafts {
  tastings: Draft[];
  favorites: { id: string; name: string }[];
  /** Nombre de dégustations lors du dernier « Plus tard » : la proposition revient à la suivante. */
  later: number;
}

const KEY = 'et.carte.souvenirs';
const EMPTY: Drafts = { tastings: [], favorites: [], later: 0 };
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

function isDraft(v: unknown): v is Draft {
  const d = v as Draft;
  return (
    typeof d === 'object' && d !== null && typeof d.key === 'string' && UUID.test(d.key) && typeof d.bottle === 'string' && UUID.test(d.bottle) &&
    typeof d.name === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(d.tasted_on) && typeof d.comment === 'string' && Array.isArray(d.flavors) &&
    (d.rating === null || d.rating in RATING_LABELS)
  );
}

export function parseDrafts(raw: string | null): Drafts {
  try {
    const v = JSON.parse(raw ?? '') as Partial<Drafts>;
    return {
      // Souvenirs gardés avant la décision 0067 : sans intensités.
      tastings: Array.isArray(v.tastings) ? v.tastings.filter(isDraft).map((t) => ({ ...t, perceptions: t.perceptions ?? {} })) : [],
      favorites: Array.isArray(v.favorites) ? v.favorites.filter((f) => typeof f?.id === 'string' && UUID.test(f.id) && typeof f.name === 'string') : [],
      later: typeof v.later === 'number' ? v.later : 0,
    };
  } catch {
    return EMPTY;
  }
}

function read(): string | null {
  try {
    return window.localStorage.getItem(KEY);
  } catch {
    return null;
  }
}

let cached: { raw: string | null; value: Drafts } = { raw: null, value: EMPTY };
const listeners = new Set<() => void>();

export function getDrafts(): Drafts {
  const raw = read();
  if (raw !== cached.raw) cached = { raw, value: parseDrafts(raw) };
  return cached.value;
}

/** Relit puis écrit d'un trait (un autre onglet peut avoir écrit) ; faux si le navigateur refuse de garder. */
function change(update: (d: Drafts) => Drafts): boolean {
  const next = update(getDrafts());
  try {
    if (next.tastings.length === 0 && next.favorites.length === 0) window.localStorage.removeItem(KEY);
    else window.localStorage.setItem(KEY, JSON.stringify(next));
  } catch {
    return false;
  }
  listeners.forEach((l) => l());
  return true;
}

function subscribe(listener: () => void): () => void {
  const onStorage = (e: StorageEvent) => (e.key === KEY || e.key === null) && listener();
  listeners.add(listener);
  window.addEventListener('storage', onStorage);
  return () => {
    listeners.delete(listener);
    window.removeEventListener('storage', onStorage);
  };
}

export const useDrafts = (): Drafts => useSyncExternalStore(subscribe, getDrafts);

export const putDraft = (draft: Draft) => change((d) => ({ ...d, tastings: [draft, ...d.tastings.filter((t) => t.key !== draft.key)] }));
export const patchDraft = (key: string, patch: Partial<Draft>) =>
  change((d) => ({ ...d, tastings: d.tastings.map((t) => (t.key === key ? { ...t, ...patch } : t)) }));
export const dropDraft = (key: string) => change((d) => ({ ...d, tastings: d.tastings.filter((t) => t.key !== key) }));
export const setDraftFavorite = (id: string, name: string, on: boolean) =>
  change((d) => ({ ...d, favorites: on ? [...d.favorites.filter((f) => f.id !== id), { id, name }] : d.favorites.filter((f) => f.id !== id) }));
export const postpone = () => change((d) => ({ ...d, later: d.tastings.length }));

/** Secret de 256 bits, encodé en base64url (43 caractères). */
export function newSecret(): string {
  const bytes = crypto.getRandomValues(new Uint8Array(32));
  return btoa(String.fromCharCode(...bytes)).replaceAll('+', '-').replaceAll('/', '_').replaceAll('=', '');
}

/** Souvenirs de l'appareil présentés comme un carnet ; une référence sortie de la carte garde son nom. */
export function draftsAsNotebook(d: Drafts, bottles: PublicBottle[]): NotebookData {
  const live = new Map(bottles.map((b) => [b.id, b.name]));
  const bottle = (id: string, name: string) =>
    live.has(id) ? { id, name: live.get(id)!, state: 'available' as const } : { id: null, name, state: 'removed' as const };
  return {
    tastings: d.tastings.map((t) => ({ id: t.key, bottle: bottle(t.bottle, t.name), tastedOn: t.tasted_on, rating: t.rating, comment: t.comment || null, flavors: t.flavors, perceptions: t.perceptions, device: t.sent ? ('sent' as const) : t.told ? ('told' as const) : ('kept' as const) })),
    favorites: d.favorites.map((f) => ({ id: f.id, bottle: bottle(f.id, f.name) })),
    ratings: {},
  };
}

const BATCH = 50;

/**
 * Rattache les souvenirs de l'appareil au carnet identifié. Chaque lot n'est effacé ici qu'après l'accord du serveur ;
 * un nouvel essai ne crée aucun doublon. `held` : souvenirs qui restent ici, leur envoi aux hôtes n'étant pas confirmé.
 */
export async function attachDrafts(ref: string, held: (t: Draft) => boolean = () => false): Promise<number> {
  let attached = 0;
  for (;;) {
    const d = getDrafts();
    const tastings = d.tastings.filter((t) => !held(t)).slice(-BATCH);
    const favorites = d.favorites.slice(0, 200);
    if (tastings.length === 0 && favorites.length === 0) return attached;
    await notebookData.attach(
      ref,
      tastings.map(({ key, bottle, name, tasted_on, rating, comment, flavors, perceptions, secret }) => ({ key, bottle, name, tasted_on, rating, comment, flavors, perceptions, secret })),
      favorites.map(({ id, name }) => ({ id, name })),
    );
    const done = new Set(tastings.map((t) => t.key));
    const doneFavorites = new Set(favorites.map((f) => f.id));
    if (!change((now) => ({ ...now, tastings: now.tastings.filter((t) => !done.has(t.key)), favorites: now.favorites.filter((f) => !doneFavorites.has(f.id)) }))) return attached;
    attached += tastings.length + favorites.length;
  }
}
