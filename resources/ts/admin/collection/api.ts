import type { Perceptions } from '../../shared/AromaScales';
import { HttpError, requestJson } from '../../shared/http';
import type { Catalog, PublicBottle, RefItem } from '../../guest/types';
import type { HostTastes } from './tastes';

export type Status = 'available' | 'finished';
export type CertaintyLevel = 'unknown' | 'estimated' | 'sourced' | 'verified_by_owner';

export interface Row {
  id: string;
  name: string;
  brand: string | null;
  expression: string | null;
  category: string | null;
  categoryKey: string | null;
  country: string | null;
  region: string | null;
  age: string | null;
  vintage: number | null;
  abv: number | null;
  status: Status;
  published: boolean;
  archivedAt: string | null;
  updatedAt: string | null;
  thumb: string | null;
  score: number | null;
  favorite: boolean;
}

export interface SourceInput {
  id?: number;
  type: string;
  title: string;
  url: string | null;
  publisher: string | null;
  retrieved_at: string | null;
  notes: string | null;
}

/** Valeurs du formulaire : mêmes clés que l'API (BottleRequest). */
export interface BottleForm {
  category: string;
  subcategory: string | null;
  name: string;
  brand: string | null;
  expression: string | null;
  producer: string | null;
  distillery: string | null;
  bottler: string | null;
  bottler_type: string | null;
  country: string | null;
  country_code: string | null;
  region: string | null;
  abv: number | null;
  age_years: number | null;
  age_statement: string | null;
  vintage: number | null;
  bottled_year: number | null;
  edition: string | null;
  batch: string | null;
  cask: string | null;
  volume_ml: number | null;
  character: string | null;
  description: string | null;
  nose: string | null;
  palate: string | null;
  finish: string | null;
  story_title: string | null;
  story_text: string | null;
  story_validated: boolean;
  story_revalidated: boolean;
  published: boolean;
  type_details: Record<string, unknown>;
  families: string[];
  tags: string[];
  axes: Record<string, { value: number | null; certainty: CertaintyLevel | null }>;
  sources: SourceInput[];
}

export interface Rating {
  id: number;
  ratedOn: string | null;
  score100: number | null;
  detail20: Record<string, number> | null;
  valueForMoney10: number | null;
  likedSignals: string[];
  dislikedSignals: string[];
  /** Intensités perçues, 0 à 5 ; axe absent = non renseigné. */
  perceptions: Perceptions;
  comment: string | null;
  /** Lot 8b-2 : évaluation exclue de « L'avis des hôtes ». */
  hiddenFromCard?: boolean;
}

/** Signaux de l'évaluation rapide (lot 7b), en liste fermée côté serveur. */
export interface SignalCatalogue {
  positive: { key: string; label: string }[];
  negative: { key: string; label: string }[];
}

/** « Mes dégustations » : une évaluation et sa bouteille. */
export interface HistoryRating extends Rating {
  bottle: { id: string; name: string; category: string | null; status: string };
}

/** Saisie d'une évaluation, telle qu'à l'écran et même incomplète (décision 0073). */
export interface RatingDraftValues {
  rated_on: string;
  score: string;
  value_for_money: string;
  liked: string[];
  disliked: string[];
  perceptions: Perceptions;
  intent: string | null;
  intent_touched: boolean;
  comment: string;
  detailed: boolean;
  detail: Record<string, string>;
}

export interface UnfinishedRating {
  bottle: { id: string; name: string };
  /** Évaluation en cours de modification ; null : nouvelle évaluation. */
  ratingId: number | null;
  savedAt: string;
}

export interface Acquisition {
  id: number;
  priceChf: number | null;
  acquiredOn: string | null;
  precision: 'day' | 'month' | 'year' | null;
  supplier: string | null;
  comment: string | null;
}

export interface AdminBottle {
  id: string;
  status: Status;
  published: boolean;
  onCard: boolean;
  storyValidated: boolean;
  archivedAt: string | null;
  card: PublicBottle;
  form: BottleForm;
  photos: {
    id: string;
    kind: string;
    variant: string;
    guestVisible: boolean;
    needsReview: boolean;
    primary?: boolean;
    url: string;
    width: number | null;
    height: number | null;
    /** Détourage local en attente : empreinte du groupe (validation ou refus). */
    cutout?: { source: string; model: string | null } | null;
    /** Traitement de l'image publiable : « none » = photo issue de l'original (recadrable). */
    processing?: string | null;
    /** Cadrage manuel appliqué (rotation, zone retenue de l'original en fractions). */
    framing?: Framing | null;
    /** Photo d'une source citée (« reference ») : d'où elle vient. */
    source?: { site: string | null; page: string | null; license: string | null; retrievedAt: string | null } | null;
    /** Photo dont ce visuel est tiré, quand il est détouré. */
    from?: string | null;
  }[];
  private: {
    acquisitions: Acquisition[];
    ratings: Rating[];
    favorite: boolean;
    repurchaseIntent: 'yes' | 'maybe' | 'no' | null;
    notes: string | null;
    marketPriceChf: number | null;
    /** Lot 8b : avis de l'autre hôte, en lecture seule (ses notes libres restent à lui). */
    otherHosts?: { name: string; displayName?: string | null; ratings: Rating[]; favorite: boolean; repurchaseIntent: 'yes' | 'maybe' | 'no' | null }[];
  };
  fromRevertedImport: boolean;
  importQuality: { warnings?: string[]; notes_for_lionel?: string } | null;
}

export interface TypeFieldDef {
  label: string;
  type: 'enum' | 'list' | 'bool' | 'text';
  options?: Record<string, string>;
}

/** Lot 6d : un vrai synonyme élargit la recherche ; une association aromatique ne sert qu'aux suggestions. */
export type SynonymKind = 'synonym' | 'association';

export interface Meta {
  categories: { key: string; label: string; parent: string | null; bottles: number }[];
  axes: RefItem[];
  families: RefItem[];
  typeFields: Record<string, Record<string, TypeFieldDef>>;
  tags: { id: number; label: string; family: string | null; bottles: number; synonyms: { id: number; term: string; kind: SynonymKind }[] }[];
  signals: SignalCatalogue;
}

export interface Duplicates {
  same: Row[];
  /** Saisie incomplète, sans contradiction avec cette fiche : peut-être la même bouteille. */
  possible: (Row & { unsaid: string[] })[];
  similar: Row[];
}

/** « Ma carte » : toutes les références dans la forme de la carte, et l'état de chacune pour l'hôte connecté. */
export interface HostCard extends Catalog {
  own: Record<string, { status: Status; published: boolean; score: number | null; favorite: boolean }>;
}

const base = '/gestion/api/collection';

const draftUrl = (id: string, ratingId?: number) => `${base}/bottles/${id}/brouillon${ratingId ? `?evaluation=${ratingId}` : ''}`;

export const api = {
  list: (status: Status) => requestJson<{ bottles: Row[]; counts: Record<Status, number> }>('GET', `${base}/bottles?status=${status}`),
  card: () => requestJson<HostCard>('GET', `${base}/carte`),
  tastes: () => requestJson<HostTastes>('GET', '/gestion/api/conseils/profil'),
  get: (id: string) => requestJson<{ bottle: AdminBottle }>('GET', `${base}/bottles/${id}`),
  save: (id: string | null, form: BottleForm, confirmDuplicate = false) =>
    requestJson<{ bottle: AdminBottle }>(id ? 'PUT' : 'POST', id ? `${base}/bottles/${id}` : `${base}/bottles`, {
      ...form,
      confirm_duplicate: confirmDuplicate,
    }),
  archive: (id: string) => requestJson<{ bottle: Row }>('POST', `${base}/bottles/${id}/archive`),
  restore: (id: string, undo = false) => requestJson<{ bottle: Row }>('POST', `${base}/bottles/${id}/restore`, { undo }),
  impact: (id: string) =>
    requestJson<{ impact: { name: string; onCard: boolean; ratings: number; acquisitions: number; photos: number; sources: number } }>(
      'GET',
      `${base}/bottles/${id}/deletion-impact`,
    ),
  destroy: (id: string, confirmName: string) => requestJson('DELETE', `${base}/bottles/${id}`, { confirm_name: confirmName }),
  approveVisual: (id: string, media: string) => requestJson<{ bottle: AdminBottle }>('POST', `${base}/bottles/${id}/visuals/${media}/approve`, {}),
  reframePhoto: (id: string, framing: Framing) => requestJson<{ bottle: AdminBottle }>('POST', `${base}/bottles/${id}/photo/cadrage`, framing),
  useSourcePhoto: (id: string, token: string, confirmed: boolean) => requestJson<{ bottle: AdminBottle; photo: string }>('POST', `${base}/bottles/${id}/photo/source`, { token, confirmed }),
  restoreOwnPhoto: (id: string) => requestJson<{ bottle: AdminBottle }>('POST', `${base}/bottles/${id}/photo/retour`),
  removePhoto: (id: string) => requestJson<{ bottle: AdminBottle }>('DELETE', `${base}/bottles/${id}/photo`),
  approveCutout: (id: string, source: string) => requestJson<{ bottle: AdminBottle }>('POST', `${base}/bottles/${id}/detourage/validation`, { source }),
  refuseCutout: (id: string, source: string) => requestJson<{ bottle: AdminBottle }>('POST', `${base}/bottles/${id}/detourage/refus`, { source }),
  rating: (id: string, body: unknown, ratingId?: number) =>
    requestJson<{ bottle: AdminBottle }>(ratingId ? 'PUT' : 'POST', `${base}/bottles/${id}/ratings${ratingId ? `/${ratingId}` : ''}`, body),
  drafts: () => requestJson<{ drafts: UnfinishedRating[] }>('GET', `${base}/evaluations/brouillons`),
  draft: (id: string, ratingId?: number) => requestJson<{ draft: { values: RatingDraftValues; savedAt: string } | null }>('GET', draftUrl(id, ratingId)),
  saveDraft: (id: string, values: RatingDraftValues, ratingId?: number) => requestJson<{ savedAt: string }>('PUT', draftUrl(id, ratingId), values, {}, true),
  forgetDraft: (id: string, ratingId?: number) => requestJson<unknown>('DELETE', draftUrl(id, ratingId), undefined, {}, true),
  history: () => requestJson<{ ratings: HistoryRating[]; truncated: boolean }>('GET', `${base}/evaluations`),
  ratingCard: (id: string, ratingId: number, hidden: boolean) =>
    requestJson<{ bottle: AdminBottle }>('PUT', `${base}/bottles/${id}/ratings/${ratingId}/carte`, { hidden }),
  deleteRating: (id: string, ratingId: number) => requestJson<{ bottle: AdminBottle }>('DELETE', `${base}/bottles/${id}/ratings/${ratingId}`),
  ownerNote: (id: string, body: unknown) => requestJson<{ bottle: AdminBottle }>('PUT', `${base}/bottles/${id}/owner-note`, body),
  acquisition: (id: string, body: unknown) => requestJson<{ bottle: AdminBottle }>('POST', `${base}/bottles/${id}/acquisitions`, body),
  deleteAcquisition: (id: string, acqId: number) => requestJson<{ bottle: AdminBottle }>('DELETE', `${base}/bottles/${id}/acquisitions/${acqId}`),
  bulk: (body: unknown) => requestJson<{ changed: number }>('POST', `${base}/bulk`, body),
  duplicates: (body: unknown) => requestJson<Duplicates>('POST', `${base}/duplicates`, body),
  meta: () => requestJson<Meta>('GET', `${base}/meta`),
  settings: () => requestJson<{ settings: Record<string, boolean> }>('GET', `${base}/settings`),
  saveSettings: (body: Record<string, boolean>) => requestJson<{ settings: Record<string, boolean> }>('PUT', `${base}/settings`, body),
  preview: () => requestJson<Catalog>('GET', `${base}/preview`),
  addCategory: (label: string, parent: string | null, justification?: string) =>
    requestJson<Meta & { created: string }>('POST', `${base}/categories`, { label, parent, justification }),
  renameCategory: (key: string, label: string) => requestJson<Meta>('PUT', `${base}/categories/${key}`, { label }),
  deleteCategory: (key: string) => requestJson<Meta>('DELETE', `${base}/categories/${key}`),
  updateTag: (id: number, body: unknown) => requestJson<Meta>('PUT', `${base}/tags/${id}`, body),
  deleteTag: (id: number) => requestJson<Meta>('DELETE', `${base}/tags/${id}`),
  addSynonym: (id: number, term: string, kind: SynonymKind = 'synonym') => requestJson<Meta>('POST', `${base}/tags/${id}/synonyms`, { term, kind }),
  updateSynonym: (id: number, kind: SynonymKind) => requestJson<Meta>('PUT', `${base}/synonyms/${id}`, { kind }),
  deleteSynonym: (id: number) => requestJson<Meta>('DELETE', `${base}/synonyms/${id}`),
};

/** Envoi de la photo (multipart) : l'original reste privé, l'image publiable est cadrée en 4:5 (bouteille entière, sans recadrage). */
export interface Framing {
  rotate: 0 | 90 | 180 | 270;
  crop: { x: number; y: number; w: number; h: number };
}

/** Contre-étiquette gardée en privé, comme preuve de ce qui y a été lu. */
export const uploadBackLabel = (id: string, file: File): Promise<AdminBottle> => uploadPhoto(id, file, 'photo/contre-etiquette');

export async function uploadPhoto(id: string, file: File, path = 'photo'): Promise<AdminBottle> {
  const body = new FormData();
  body.append('photo', file);
  const response = await fetch(`${base}/bottles/${id}/${path}`, {
    method: 'POST',
    credentials: 'same-origin',
    headers: {
      Accept: 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '',
    },
    body,
  });
  if (!response.ok) {
    const data = (await response.json().catch(() => ({}))) as Record<string, unknown>;
    throw new HttpError(response.status, null, data);
  }
  return ((await response.json()) as { bottle: AdminBottle }).bottle;
}

/** Masque du détourage local (calculé sur l'appareil) : le serveur compose le visuel depuis l'original. */
export async function uploadCutout(id: string, mask: Blob, original: string, sha256: string, model: string): Promise<AdminBottle> {
  const body = new FormData();
  body.append('masque', mask, 'masque.png');
  body.append('original', original);
  body.append('photo_sha256', sha256);
  body.append('model', model);
  const response = await fetch(`${base}/bottles/${id}/detourage`, {
    method: 'POST',
    credentials: 'same-origin',
    headers: {
      Accept: 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '',
    },
    body,
  });
  if (!response.ok) {
    const data = (await response.json().catch(() => ({}))) as Record<string, unknown>;
    throw new HttpError(response.status, null, data);
  }
  return ((await response.json()) as { bottle: AdminBottle }).bottle;
}

/** Motif rendu par la fenêtre de confirmation. */
export const confirmationMessage = (e: HttpError): string => (typeof e.body.message === 'string' ? e.body.message : 'Confirmation requise : rien n’a été fait.');

/** Message lisible ; 423 = confirmation annulée ou expirée (voir ConfirmIdentity) : rien n'a été exécuté. */
export function explain(e: unknown): string {
  if (e instanceof HttpError) {
    if (e.status === 423) return confirmationMessage(e);
    if (e.status === 422) {
      const errors = e.body.errors as Record<string, string[]> | undefined;
      const first = errors ? Object.values(errors)[0]?.[0] : undefined;
      return first ?? (typeof e.body.message === 'string' ? e.body.message : 'Certaines valeurs sont invalides.');
    }
    if (e.status === 401 || e.status === 419) return 'Votre session a expiré : rechargez la page, puis reconnectez-vous.';
    if (e.status === 429) return 'Trop de demandes en peu de temps : réessayez dans une minute.';
    if (e.status === 409) return typeof e.body.message === 'string' ? e.body.message : 'Une référence identique existe déjà.';
    if (e.status === 503 && typeof e.body.message === 'string') return e.body.message;
  }
  return 'L’action a échoué. Rechargez la page et réessayez.';
}
