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
export type Filled = Partial<Record<keyof BottleForm, { value: string | number; origin: Origin; url?: string }>>;

export const ORIGIN: Record<Origin, string> = { etiquette: 'lu sur l’étiquette', page: 'lu sur la page', deduit: 'déduit, à vérifier' };

/**
 * Remplit seulement ce qui est vide ou posé par une lecture précédente : une saisie de l'hôte n'est jamais remplacée.
 * `volume_ml` part de 700 par défaut, donc `untouched` dit si l'hôte l'a changé ; de même pour la catégorie.
 */
export function prefill(form: BottleForm, filled: Filled, reading: Reading, untouched: { category: boolean; volume: boolean }): { form: BottleForm; filled: Filled; kept: (keyof BottleForm)[] } {
  const next = { ...form } as BottleForm & Record<string, unknown>;
  const now: Filled = {};
  const kept: (keyof BottleForm)[] = [];
  const free = (key: keyof BottleForm) =>
    form[key] === null || form[key] === '' || (filled[key] !== undefined && filled[key].value === form[key]) || (key === 'volume_ml' && untouched.volume);
  // Une valeur d'une lecture précédente, absente de la nouvelle, ne reste pas : elle pouvait venir d'une autre photo.
  for (const key of Object.keys(filled) as (keyof BottleForm)[])
    if (filled[key]?.value === form[key]) (next as Record<string, unknown>)[key] = key === 'name' ? '' : key === 'volume_ml' ? 700 : null;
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
  for (const [key, f] of Object.entries(filled) as [keyof BottleForm, { value: string | number; origin: Origin }][])
    if (key !== 'story_title' && form[key] === f.value) out[key] = f.origin;
  return out;
}

/** Adresse propre à chaque champ trouvé sur Internet et laissé tel quel (décision 0079). */
export function sources(form: BottleForm, filled: Filled): Record<string, string> {
  const kept = origins(form, filled);
  return Object.fromEntries(Object.entries(filled).flatMap(([k, f]) => (f.url && kept[k] ? [[k, f.url]] : [])));
}

export interface Research {
  fields: { field: keyof BottleForm; value: string | number; origin: 'page'; confidence: number; url: string }[];
  story: { title: null; text: string; origin: 'page'; url: string } | null;
  sources: { url: string; site: string }[];
  message: string | null;
}

const KNOWN = ['abv', 'volume_ml', 'age_years', 'vintage', 'bottled_year', 'edition', 'batch', 'cask', 'expression', 'age_statement', 'distillery', 'bottler', 'brand', 'country'] as const;

/** Repères d'édition envoyés avec le nom : ce qui est écrit sur l'étiquette ou saisi, jamais une déduction. */
export function known(form: BottleForm, filled: Filled, volumeChosen: boolean): Record<string, string | number> {
  const out: Record<string, string | number> = {};
  for (const k of KNOWN) {
    const v = form[k];
    if (v === null || v === '' || (filled[k]?.value === v && filled[k]?.origin === 'deduit') || (k === 'volume_ml' && !volumeChosen && filled[k]?.value !== v)) continue;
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
  const free = (key: keyof BottleForm) =>
    form[key] === null || form[key] === '' || (filled[key]?.value === form[key] && filled[key]?.origin === 'deduit') || (key === 'volume_ml' && !volumeChosen && filled[key] === undefined);
  for (const f of found.fields) {
    if (!free(f.field)) continue;
    (next as Record<string, unknown>)[f.field] = f.value;
    now[f.field] = { value: f.value, origin: 'page', url: f.url };
  }
  if (next.country !== form.country && (form.country_code === null || form.country_code === countryCode(form.country))) next.country_code = countryCode(next.country);
  if (found.story && free('story_text')) {
    next.story_title = found.story.title;
    next.story_text = found.story.text;
    next.story_validated = false;
    now.story_text = { value: found.story.text, origin: 'page', url: found.story.url };
    delete now.story_title;
  }
  return { form: next, filled: now };
}

export const searchPages = (a: Asked): Promise<Research> => requestJson<Research>('POST', '/gestion/api/ia-directe/recherche', a);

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
