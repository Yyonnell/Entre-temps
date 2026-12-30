import { HttpError, requestJson } from '../../shared/http';
import type { BottleForm } from './api';
import { countryCode } from './identity';

/** Lecture des photos par l'IA (décision 0078) : ce que le serveur propose, avec l'origine de chaque valeur. */
export type Origin = 'etiquette' | 'page' | 'deduit';
export interface Reading {
  fields: { field: keyof BottleForm; value: string | number; origin: Origin; confidence: number }[];
  category: string | null;
  subcategory: string | null;
  candidates: string[];
  story: { title: string | null; text: string; origin: 'page' } | null;
  page: { url: string; site: string } | null;
  page_message: string | null;
  message: string | null;
}

/** Valeurs posées par l'IA dans le formulaire : tant qu'elles n'ont pas changé, leur origine reste connue. */
export type Filled = Partial<Record<keyof BottleForm, { value: unknown; origin: Origin; url?: string; passage?: string }>>;

export const ORIGIN: Record<Origin, string> = { etiquette: 'lu sur l’étiquette', page: 'lu sur la page', deduit: 'déduit, à vérifier' };

/** Listes et caractéristiques comprises : la valeur posée par l'IA est-elle encore celle de la fiche ? */
const same = (a: unknown, b: unknown) => a === b || (typeof a === 'object' && typeof b === 'object' && JSON.stringify(a) === JSON.stringify(b));

/** Champ encore tel que l'IA l'a posé. Pour les caractéristiques du type, l'hôte peut en avoir ajouté d'autres à côté. */
export const untouchedByHost = (form: BottleForm, filled: Filled, key: keyof BottleForm): boolean => {
  const f = filled[key];
  if (!f) return false;
  if (key === 'type_details') return Object.entries(f.value as Record<string, unknown>).every(([k, v]) => same(form.type_details[k], v));
  return same(form[key], f.value);
};

/** Champ sans valeur, listes comprises. */
const blank = (v: unknown) => v === null || v === undefined || v === '' || (Array.isArray(v) && v.length === 0);

/**
 * Remplit seulement ce qui est vide ou posé par une lecture précédente : une saisie de l'hôte n'est jamais remplacée.
 * `volume_ml` part de 700 par défaut, donc `untouched` dit si l'hôte l'a changé ; de même pour la catégorie.
 */
export function prefill(form: BottleForm, filled: Filled, reading: Reading, untouched: { category: boolean; volume: boolean }): { form: BottleForm; filled: Filled; kept: (keyof BottleForm)[] } {
  const next = { ...form } as BottleForm & Record<string, unknown>;
  const now: Filled = {};
  const kept: (keyof BottleForm)[] = [];
  const free = (key: keyof BottleForm) => blank(form[key]) || untouchedByHost(form, filled, key) || (key === 'volume_ml' && untouched.volume);
  // Une valeur d'une lecture précédente, absente de la nouvelle, ne reste pas : elle pouvait venir d'une autre photo.
  for (const key of Object.keys(filled) as (keyof BottleForm)[]) {
    if (key === 'type_details') {
      const ours = filled.type_details?.value as Record<string, unknown>;
      next.type_details = Object.fromEntries(Object.entries(form.type_details).filter(([k, v]) => !(k in ours && same(ours[k], v))));
    } else if (untouchedByHost(form, filled, key)) (next as Record<string, unknown>)[key] = key === 'name' ? '' : key === 'volume_ml' ? 700 : key === 'families' || key === 'tags' ? [] : null;
  }
  for (const f of reading.fields) {
    if (!free(f.field)) {
      if (form[f.field] !== f.value) kept.push(f.field);
      continue;
    }
    (next as Record<string, unknown>)[f.field] = f.value;
    now[f.field] = { value: f.value, origin: f.origin };
  }
  if (next.country !== form.country && (form.country_code === null || form.country_code === countryCode(form.country))) next.country_code = countryCode(next.country);
  if (untouched.category && reading.category) {
    if (reading.category !== form.category) next.type_details = {};
    next.category = reading.category;
    next.subcategory = reading.subcategory;
  }
  if (reading.story && free('story_text')) {
    next.story_title = reading.story.title;
    next.story_text = reading.story.text;
    now.story_text = { value: reading.story.text, origin: reading.story.origin };
    if (reading.story.title) now.story_title = { value: reading.story.title, origin: reading.story.origin };
    // Jamais montrée aux invités sans relecture.
    next.story_validated = false;
  }
  return { form: next, filled: now, kept };
}

/** Photo changée : retire ce que la lecture précédente avait posé et que l'hôte n'a pas corrigé. Sa saisie reste. */
export const withdraw = (form: BottleForm, filled: Filled): BottleForm =>
  prefill(form, filled, { fields: [], category: null, subcategory: null, candidates: [], story: null, page: null, page_message: null, message: null }, { category: false, volume: false }).form;

/** Origines à enregistrer : seulement les champs encore tels que l'IA les a posés, anecdote comprise (sa validation reste à part). */
export function origins(form: BottleForm, filled: Filled): Record<string, Origin> {
  const out: Record<string, Origin> = {};
  for (const [key, f] of Object.entries(filled) as [keyof BottleForm, { value: unknown; origin: Origin }][])
    if (key !== 'story_title' && untouchedByHost(form, filled, key)) out[key] = f.origin;
  return out;
}

/** Adresse propre à chaque champ trouvé sur Internet et laissé tel quel (décision 0079). */
export function sources(form: BottleForm, filled: Filled): Record<string, string> {
  const kept = origins(form, filled);
  return Object.fromEntries(Object.entries(filled).flatMap(([k, f]) => (f.url && kept[k] ? [[k, f.url]] : [])));
}

/** Passages lus qui justifient chaque valeur encore en place (décision 0084). */
export function proofs(form: BottleForm, filled: Filled): Record<string, string> {
  const kept = origins(form, filled);
  return Object.fromEntries(Object.entries(filled).flatMap(([k, f]) => (f.passage && kept[k] ? [[k, f.passage]] : [])));
}

/** Choix dans les référentiels de l'application, déduits des textes lus. */
interface Choice<T> {
  value: T;
  url: string;
  passage: string;
}
export interface Research {
  fields: { field: keyof BottleForm; value: string | number; origin: 'page' | 'deduit'; confidence: number; url: string; passage?: string }[];
  story: { title: string | null; text: string; origin: 'page'; url: string; passage?: string } | null;
  classification?: { families?: Choice<string[]>; tags?: Choice<string[]>; subcategory?: Choice<string>; type_details?: Choice<Record<string, unknown>> } | null;
  sources: { url: string; site: string }[];
  /** Sites qui se contredisent : rien n'est posé, l'hôte voit les valeurs. */
  conflicts?: { field: keyof BottleForm; values: { value: string | number; site: string; url: string }[] }[];
  /** Ce que chaque site a donné : lu, autre bouteille, lecture refusée ou page illisible. */
  sites?: { site: string; state: 'lu' | 'autre' | 'refuse' | 'illisible' }[];
  message: string | null;
}

const KNOWN = ['abv', 'volume_ml', 'age_years', 'vintage', 'bottled_year', 'edition', 'batch', 'cask', 'expression', 'age_statement', 'distillery', 'bottler', 'brand', 'country'] as const;

/** Repères d'édition envoyés avec le nom : ce qui est écrit sur l'étiquette ou saisi, jamais une déduction. */
export function known(form: BottleForm, filled: Filled, volumeChosen: boolean): Record<string, string | number> {
  const out: Record<string, string | number> = {};
  for (const k of KNOWN) {
    const v = form[k];
    if (v === null || v === '' || typeof v === 'object' || (filled[k]?.value === v && filled[k]?.origin === 'deduit') || (k === 'volume_ml' && !volumeChosen && filled[k]?.value !== v)) continue;
    out[k] = v;
  }
  return out;
}

/** Bouteille pour laquelle Internet a été interrogé : nom, catégorie et repères d'édition envoyés. */
export interface Asked {
  name: string;
  category: string;
  known: Record<string, string | number>;
}
export const asked = (form: BottleForm, filled: Filled, volumeChosen: boolean): Asked => ({ name: form.name.trim(), category: form.category, known: known(form, filled, volumeChosen) });

/** Repères qui distinguent deux éditions : saisis, corrigés ou effacés après la recherche, ils peuvent désigner une autre bouteille. */
const EDITION = KNOWN.filter((k) => k !== 'volume_ml' && k !== 'brand' && k !== 'country');

/** La fiche décrit-elle toujours la bouteille cherchée ? Une valeur apportée par la recherche elle-même ne la change pas. */
export function sameBottle(a: Asked, form: BottleForm, filled: Filled): boolean {
  if (a.name !== form.name.trim() || a.category !== form.category) return false;
  if (Object.entries(a.known).some(([k, v]) => form[k as keyof BottleForm] !== v)) return false;
  return EDITION.every((k) => k in a.known || form[k] === null || form[k] === '' || (filled[k]?.value === form[k] && filled[k]?.origin !== 'etiquette'));
}

/** Retire ce qu'Internet avait apporté et que l'hôte n'a pas corrigé ; les photos et la saisie restent. */
export function withdrawWeb(form: BottleForm, filled: Filled): { form: BottleForm; filled: Filled } {
  const pick = (web: boolean) => Object.fromEntries(Object.entries(filled).filter(([, f]) => (f.url !== undefined) === web)) as Filled;
  return { form: withdraw(form, pick(true)), filled: pick(false) };
}

/** Complète seulement ce qui est vide ou simplement déduit : ni l'étiquette, ni une saisie ne sont remplacées. */
export function complete(form: BottleForm, filled: Filled, found: Research, volumeChosen: boolean): { form: BottleForm; filled: Filled } {
  const next = { ...form } as BottleForm & Record<string, unknown>;
  const now: Filled = { ...filled };
  // Une déduction faite d'après la photo cède à un fait lu ; une déduction déjà tirée d'une page, non.
  const free = (key: keyof BottleForm) =>
    blank(form[key]) || (untouchedByHost(form, filled, key) && filled[key]?.origin === 'deduit' && filled[key]?.url === undefined) || (key === 'volume_ml' && !volumeChosen && filled[key] === undefined);
  const put = (key: keyof BottleForm, value: unknown, from: { origin: Origin; url: string; passage?: string }) => {
    (next as Record<string, unknown>)[key] = value;
    now[key] = { value, origin: from.origin, url: from.url, passage: from.passage };
  };
  for (const f of found.fields) if (free(f.field)) put(f.field, f.value, f);
  const c = found.classification ?? {};
  for (const key of ['families', 'tags', 'subcategory'] as const) if (c[key] && free(key)) put(key, c[key].value, { ...c[key], origin: 'deduit' });
  if (c.type_details) {
    // Caractéristique par caractéristique : celles déjà choisies restent.
    const added = Object.fromEntries(Object.entries(c.type_details.value).filter(([k]) => blank(form.type_details[k])));
    if (Object.keys(added).length > 0) {
      const before = untouchedByHost(form, filled, 'type_details') ? (filled.type_details?.value as Record<string, unknown>) : {};
      next.type_details = { ...form.type_details, ...added };
      now.type_details = { value: { ...before, ...added }, origin: 'page', url: c.type_details.url, passage: c.type_details.passage };
    }
  }
  if (next.country !== form.country && (form.country_code === null || form.country_code === countryCode(form.country))) next.country_code = countryCode(next.country);
  if (found.story && free('story_text')) {
    next.story_title = found.story.title;
    next.story_text = found.story.text;
    next.story_validated = false;
    now.story_text = { value: found.story.text, origin: 'page', url: found.story.url, passage: found.story.passage };
    delete now.story_title;
    if (found.story.title) now.story_title = { value: found.story.title, origin: 'page', url: found.story.url };
  }
  return { form: next, filled: now };
}

/** Ce qu'une fiche complète contient, hors saisie personnelle ; l'année ou le lot, souvent absents, ne sont pas réclamés. */
const EXPECTED = ['brand', 'distillery', 'country', 'region', 'abv', 'age_statement', 'cask', 'description', 'character', 'nose', 'palate', 'finish', 'story_text', 'subcategory', 'families', 'tags', 'type_details'] as const;
/** Spiritueux sans vieillissement en fût, en règle générale : ni âge ni fût à chercher. */
const UNAGED = ['gin', 'vodka', 'liqueurs', 'vermouths-et-aperitifs'];

/** Champs encore vides après la recherche, et ceux qui n'ont pas de sens pour ce type de spiritueux. */
export function gaps(form: BottleForm, has: { subcategories: boolean; details: boolean }): { missing: (keyof BottleForm)[]; notApplicable: (keyof BottleForm)[] } {
  const none = (k: (typeof EXPECTED)[number]) =>
    (UNAGED.includes(form.category) && (k === 'age_statement' || k === 'cask')) || (k === 'subcategory' && !has.subcategories) || (k === 'type_details' && !has.details);
  const empty = EXPECTED.filter((k) => (k === 'age_statement' ? blank(form.age_statement) && form.age_years === null : k === 'type_details' ? Object.keys(form.type_details).length === 0 : blank(form[k])));
  return { missing: empty.filter((k) => !none(k)), notApplicable: empty.filter((k) => none(k) && k !== 'subcategory' && k !== 'type_details') };
}

export interface SearchOptions {
  /** Page choisie par l'hôte, lue en premier. */
  link?: string;
  /** Relance : seulement ces champs, sur d'autres sites. */
  only?: (keyof BottleForm)[];
  seen?: string[];
}
export const searchPages = (a: Asked, o: SearchOptions = {}): Promise<Research> =>
  requestJson<Research>('POST', '/gestion/api/ia-directe/recherche', { ...a, ...(o.link ? { lien: o.link } : {}), ...(o.only ? { seulement: o.only.includes('age_statement') ? [...o.only, 'age_years'] : o.only, deja: o.seen ?? [] } : {}) });

export async function readLabels(face: File, back: File | null, link: string): Promise<Reading> {
  const body = new FormData();
  body.append('face', face);
  if (back) body.append('dos', back);
  if (link.trim()) body.append('lien', link.trim());
  const response = await fetch('/gestion/api/ia-directe/etiquettes', {
    method: 'POST',
    credentials: 'same-origin',
    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '' },
    body,
  });
  const data = (await response.json().catch(() => ({}))) as Record<string, unknown>;
  if (!response.ok) throw new HttpError(response.status, null, data);
  return data as unknown as Reading;
}
