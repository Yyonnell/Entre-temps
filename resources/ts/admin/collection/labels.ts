import { HttpError } from '../../shared/http';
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
export type Filled = Partial<Record<keyof BottleForm, { value: string | number; origin: Origin }>>;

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

/** Origines à enregistrer : seulement les champs encore tels que l'IA les a posés. L'histoire a sa propre validation. */
export function origins(form: BottleForm, filled: Filled): Record<string, Origin> {
  const out: Record<string, Origin> = {};
  for (const [key, f] of Object.entries(filled) as [keyof BottleForm, { value: string | number; origin: Origin }][])
    if (key !== 'story_text' && key !== 'story_title' && form[key] === f.value) out[key] = f.origin;
  return out;
}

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
