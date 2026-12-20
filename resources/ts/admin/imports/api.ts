import { HttpError, requestJson } from '../../shared/http';

export type ItemStatus = 'blocked' | 'draft' | 'pending' | 'validated' | 'skipped' | 'reverted';
export type Decision = 'create' | 'update' | 'attach' | 'skip';

export interface BatchRow {
  id: string;
  title: string;
  kind: 'catalogue' | 'notes';
  formatVersion: string;
  status: 'ready_for_review' | 'partially_applied' | 'applied' | 'reverted' | 'rejected';
  createdAt: string | null;
  appliedAt: string | null;
  revertibleUntil: string | null;
  revertible: boolean;
  counts: Partial<Record<ItemStatus, number>>;
  report?: { errors: string[]; warnings: string[] };
}

export interface Match {
  id: string;
  name: string;
  status: string;
  reason: string;
}

export interface DiffRow {
  field: string;
  current: unknown;
  proposed: unknown;
  action: 'complete' | 'replace' | 'locked';
}

export interface ItemMedia {
  id: string;
  kind: string;
  url: string;
  derivedFrom: string | null;
  generative: boolean;
  primary: boolean;
  width: number | null;
  height: number | null;
}

export interface Item {
  recordId: string;
  status: ItemStatus;
  decision: Decision | null;
  reviewToken: string;
  chosenTarget: string | null;
  errors: string[];
  warnings: string[];
  info: string[];
  quality: { warnings?: string[]; notes_for_lionel?: string } | null;
  matches: { certain: Match[]; probable: Match[]; similar: Match[] } | null;
  diff: DiffRow[] | null;
  bottle: { id: string; name: string } | null;
  identity: Record<string, unknown> | null;
  tasting: Record<string, string> | null;
  story: { title?: string; text?: string } | null;
  preparationStatus: string | null;
  externalRatings: number;
  sources: number;
  media: ItemMedia[];
  target: { expected_name?: string; expected_category?: string } | null;
  private: { ratings: number; acquisitions: number; marketPriceChf: number | null; favorite: boolean; notes: boolean } | null;
  appliedAt: string | null;
}

export interface BatchDetail {
  batch: BatchRow;
  items: Item[];
  categories: { key: string; label: string }[];
}

export interface ApplyBody {
  records: string[];
  tokens: Record<string, string>;
  decisions: Record<string, Decision>;
  approve_media: Record<string, string[]>;
  accept_fields: Record<string, string[]>;
  validate_story: string[];
  accept_external_ratings: string[];
  publish: boolean;
}

export interface RevertPlan {
  remove_bottles: string[];
  keep_bottles: Record<string, string>;
  restore_fields: string[];
  keep_fields: string[];
  remove_rows: number;
  keep_rows: string[];
}

const base = '/gestion/api/imports';

export const api = {
  list: () => requestJson<{ batches: BatchRow[] }>('GET', base),
  get: (id: string) => requestJson<BatchDetail>('GET', `${base}/${id}`),
  revise: (id: string, record: string, changes: Record<string, string | number | null>) =>
    requestJson<{ item: Item }>('PUT', `${base}/${id}/items/${encodeURIComponent(record)}`, { changes }),
  target: (id: string, record: string, bottle: string | null) =>
    requestJson<{ item: Item }>('PUT', `${base}/${id}/items/${encodeURIComponent(record)}/target`, { bottle }),
  refresh: (id: string) => requestJson<{ counts: Partial<Record<ItemStatus, number>> }>('POST', `${base}/${id}/refresh`, {}),
  apply: (id: string, body: ApplyBody) =>
    requestJson<{ result: { applied: string[]; skipped: string[]; refused: Record<string, string> }; batch: BatchRow }>('POST', `${base}/${id}/apply`, body),
  revertPreview: (id: string) => requestJson<{ plan: RevertPlan; revertible: boolean }>('GET', `${base}/${id}/revert`),
  revert: (id: string) => requestJson<{ plan: RevertPlan; batch: BatchRow }>('POST', `${base}/${id}/revert`, {}),
  abandon: (id: string) => requestJson<{ ok: boolean }>('DELETE', `${base}/${id}`),
};

/** Envoi d'une archive (multipart) ; renvoie le dossier analysé. */
export async function upload(file: File): Promise<BatchRow> {
  const body = new FormData();
  body.append('archive', file);
  const response = await fetch(base, {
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
  return ((await response.json()) as { batch: BatchRow }).batch;
}

/** Rangement d'une fiche pour la revue : bloquée, à vérifier, validable ou traitée. */
export type Group = 'check' | 'ready' | 'blocked' | 'done';

export function groupOf(item: Item): Group {
  if (item.status === 'blocked') return 'blocked';
  if (['validated', 'skipped', 'reverted'].includes(item.status)) return 'done';
  if (item.status === 'draft' || item.decision === null || item.warnings.length > 0 || item.media.some((m) => m.generative)) return 'check';
  return 'ready';
}

export const GROUP_LABELS: Record<Group, string> = {
  check: 'À vérifier',
  ready: 'Validables',
  blocked: 'Bloquées',
  done: 'Traitées',
};

export const STATUS_LABELS: Record<ItemStatus, string> = {
  blocked: 'Bloquée',
  draft: 'Brouillon',
  pending: 'En attente',
  validated: 'Importée',
  skipped: 'Ignorée',
  reverted: 'Annulée',
};

export const FIELD_LABELS: Record<string, string> = {
  name: 'Nom', brand: 'Marque', expression: 'Expression', producer: 'Producteur', distillery: 'Distillerie', bottler: 'Embouteilleur',
  bottler_type: 'Type d’embouteillage', country: 'Pays', country_code: 'Code pays', region: 'Région', abv: 'Degré', age_years: 'Âge',
  age_statement: 'Mention d’âge', vintage: 'Millésime', bottled_year: 'Année de mise en bouteille', edition: 'Édition', batch: 'Lot',
  cask: 'Fût', volume_ml: 'Contenance', barcode: 'Code-barres', description: 'Description', character: 'Caractère', nose: 'Nez',
  palate: 'Bouche', finish: 'Finale', story_title: 'Titre de l’histoire', story_text: 'Histoire', type_details: 'Caractéristiques',
  subcategory_id: 'Sous-catégorie',
};
