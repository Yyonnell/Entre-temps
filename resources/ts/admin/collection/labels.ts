import { HttpError, requestJson } from '../../shared/http';
import type { BottleForm } from './api';
import { countryCode } from './identity';
import type { PhotoOffer } from './ProductPhotoChoice';

/** Lecture des photos par l'IA (décision 0078) : ce que le serveur propose, avec l'origine de chaque valeur. */
export type Origin = 'etiquette' | 'page' | 'deduit';
export interface Proposal {
  kind: 'category' | 'subcategory';
  label: string;
  parent: string | null;
  why: string;
}
export interface Reading {
  fields: { field: keyof BottleForm; value: string | number; origin: Origin; confidence: number; /** Mots lus sur l’étiquette. */ passage?: string | null; /** Écrit en toutes lettres et lu sans hésitation. */ certain?: boolean }[];
  category: string | null;
  subcategory: string | null;
  candidates: string[];
  /** Bouteille incertaine, sans nom à proposer : l'hôte le saisit avant toute recherche. */
  unsure?: boolean;
  /** Type ou sous-catégorie absents du référentiel : Charles les propose, seul l'hôte les crée (décision 0102). */
  proposal?: Proposal | null;
  story: { title: string | null; text: string; origin: 'page' | 'etiquette'; passage?: string } | null;
  page: { url: string; site: string } | null;
  page_message: string | null;
  message: string | null;
}

/** Valeurs posées par l'IA dans le formulaire : tant qu'elles n'ont pas changé, leur origine reste connue. */
export type Filled = Partial<Record<keyof BottleForm, { value: unknown; origin: Origin; url?: string; passage?: string; proofs?: Proof[]; certain?: boolean }>>;
/** Preuve d'une valeur classée : le passage lu et son site, pour cette valeur seulement. */
export interface Proof {
  key: string;
  label: string;
  /** Valeur avec les mots de l'application. */
  value: string;
  url: string;
  site: string;
  passage: string;
}

export const ORIGIN: Record<Origin, string> = { etiquette: 'lu sur l’étiquette, à vérifier', page: 'lu sur la page', deduit: 'déduit, à vérifier' };

/** Textes rédigés d'après ce qui est lu : un ressenti ou un récit, jamais un fait « confirmé ». */
export const TEXTS: (keyof BottleForm)[] = ['character', 'description', 'nose', 'palate', 'finish', 'story_text'];

/** Listes et caractéristiques comprises : la valeur posée par l'IA est-elle encore celle de la fiche ? */
const same = (a: unknown, b: unknown) => a === b || (typeof a === 'object' && typeof b === 'object' && JSON.stringify(a) === JSON.stringify(b));

/** Caractéristiques du type posées par l'IA et laissées telles quelles par l'hôte. */
const ourDetails = (form: BottleForm, filled: Filled): Record<string, unknown> =>
  Object.fromEntries(Object.entries((filled.type_details?.value ?? {}) as Record<string, unknown>).filter(([k, v]) => same(form.type_details[k], v)));

/** Intensités posées par l'IA et laissées telles quelles par l'hôte. */
const ourAxes = (form: BottleForm, filled: Filled): string[] =>
  Object.entries((filled.axes?.value ?? {}) as Record<string, unknown>).filter(([k, v]) => same(form.axes[k], v)).map(([k]) => k);

/** Champ encore tel que l'IA l'a posé. Pour les caractéristiques du type et les intensités : au moins une l'est encore. */
export const untouchedByHost = (form: BottleForm, filled: Filled, key: keyof BottleForm): boolean => {
  const f = filled[key];
  if (!f) return false;
  if (key === 'type_details') return Object.keys(ourDetails(form, filled)).length > 0;
  if (key === 'axes') return ourAxes(form, filled).length > 0;
  return same(form[key], f.value);
};

/** Champ sans valeur, listes et axes compris. */
const blank = (v: unknown): boolean => v === null || v === undefined || v === '' || (Array.isArray(v) ? v.length === 0 : typeof v === 'object' && Object.values(v).every((x) => blank((x as { value?: unknown } | null)?.value)));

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
    // Un type ne se vide pas : il redevient une valeur de départ.
    if (key === 'category') continue;
    if (key === 'type_details') {
      const ours = filled.type_details?.value as Record<string, unknown>;
      next.type_details = Object.fromEntries(Object.entries(form.type_details).filter(([k, v]) => !(k in ours && same(ours[k], v))));
    } else if (key === 'axes') {
      const ours = ourAxes(form, filled);
      next.axes = Object.fromEntries(Object.entries(form.axes).filter(([k]) => !ours.includes(k)));
    } else if (untouchedByHost(form, filled, key)) (next as Record<string, unknown>)[key] = key === 'name' ? '' : key === 'volume_ml' ? 700 : key === 'families' || key === 'tags' ? [] : null;
  }
  for (const f of reading.fields) {
    if (!free(f.field)) {
      if (form[f.field] !== f.value) kept.push(f.field);
      continue;
    }
    (next as Record<string, unknown>)[f.field] = f.value;
    now[f.field] = { value: f.value, origin: f.origin, ...(f.passage ? { passage: f.passage } : {}), ...(f.certain ? { certain: true } : {}) };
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
    now.story_text = { value: reading.story.text, origin: reading.story.origin, ...(reading.story.passage ? { passage: reading.story.passage } : {}) };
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
    // Les axes portent leur propre certitude, dans la fiche.
    if (key !== 'story_title' && key !== 'axes' && untouchedByHost(form, filled, key)) out[key] = f.origin;
  return out;
}

/** Champs écrits en toutes lettres sur l'étiquette et laissés tels quels (décision 0104). */
export const confirmed = (form: BottleForm, filled: Filled): (keyof BottleForm)[] =>
  (Object.keys(filled) as (keyof BottleForm)[]).filter((k) => filled[k]?.certain === true && filled[k]?.origin === 'etiquette' && untouchedByHost(form, filled, k));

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

/** Preuves d'un champ classé, pour les seules valeurs encore en place. */
export const proofsOf = (form: BottleForm, filled: Filled, key: keyof BottleForm): Proof[] =>
  untouchedByHost(form, filled, key) ? (filled[key]?.proofs ?? []).filter((p) => (key === 'type_details' ? p.key in ourDetails(form, filled) : key !== 'axes' || ourAxes(form, filled).includes(p.key))) : [];

/** Preuves des classements encore en place, valeur par valeur, à enregistrer. */
export function choices(form: BottleForm, filled: Filled): Record<string, Pick<Proof, 'key' | 'url' | 'passage'>[]> {
  const of = (Object.keys(filled) as (keyof BottleForm)[]).map((k) => [k, proofsOf(form, filled, k).map(({ key, url, passage }) => ({ key, url, passage }))] as const);
  return Object.fromEntries(of.filter(([, p]) => p.length > 0));
}

/** Choix dans les référentiels de l'application, déduits des textes lus. */
interface Choice<T> {
  value: T;
  proofs: Proof[];
}
/** Sites qui se contredisent ; `detail` précise la caractéristique du type en cause. */
export interface Conflict {
  field: keyof BottleForm;
  detail?: string;
  label?: string;
  /** L'étiquette dit autre chose que les sites : sa valeur reste dans la fiche, le désaccord est montré. */
  kept?: boolean;
  values: { value: string | number; site: string; url: string }[];
}
export interface Research {
  fields: { field: keyof BottleForm; value: string | number; origin: 'page' | 'deduit'; confidence: number; url: string; passage?: string }[];
  story: { title: string | null; text: string; origin: 'page'; url: string; passage?: string } | null;
  classification?: { families?: Choice<string[]>; tags?: Choice<string[]>; subcategory?: Choice<string>; type_details?: Choice<Record<string, unknown>> } | null;
  /** Intensités de 0 à 5 tirées des notes de dégustation lues : une estimation. */
  offer?: { axes: Record<string, { value: number; label?: string; url: string; site?: string; passage: string }>; category?: { slug: string; name: string } | null } | null;
  /** Type et degré écrits en toutes lettres sur les pages, relevés sans IA. */
  read?: { category: { slug: string; url: string; passage?: string } | null; abv: { value: number; url: string; passage?: string } | null } | null;
  /** Photos de cette édition publiées par les pages lues, la plus sûre d'abord (décision 0105). */
  photos?: PhotoOffer[];
  /** Dit si une relance peut servir : `arrete`, le moteur, le budget, un quota ou deux éditions l'empêchent. */
  outcome?: 'trouve' | 'rien' | 'aucune-page' | 'arrete';
  /** Champs proposés sans preuve suffisante, donc écartés. */
  refused?: string[];
  sources: { url: string; site: string }[];
  /** Sites qui se contredisent : rien n'est posé, l'hôte voit les valeurs. */
  conflicts?: Conflict[];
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
  /** Null : ni choisi, ni lu, donc à trouver. */
  category: string | null;
  known: Record<string, string | number>;
}
export const asked = (form: BottleForm, filled: Filled, volumeChosen: boolean, typed = true): Asked => ({ name: form.name.trim(), category: typed ? form.category : null, known: known(form, filled, volumeChosen) });

/** Repères qui distinguent deux éditions : saisis, corrigés ou effacés après la recherche, ils peuvent désigner une autre bouteille. */
const EDITION = KNOWN.filter((k) => k !== 'volume_ml' && k !== 'brand' && k !== 'country');

/** La fiche décrit-elle toujours la bouteille cherchée ? Une valeur apportée par la recherche elle-même ne la change pas. */
export function sameBottle(a: Asked, form: BottleForm, filled: Filled): boolean {
  if (a.name !== form.name.trim() || (a.category !== null && a.category !== form.category)) return false;
  if (Object.entries(a.known).some(([k, v]) => form[k as keyof BottleForm] !== v)) return false;
  return EDITION.every((k) => k in a.known || form[k] === null || form[k] === '' || (filled[k]?.value === form[k] && filled[k]?.origin !== 'etiquette'));
}

/** Retire ce qu'Internet avait apporté et que l'hôte n'a pas corrigé ; les photos et la saisie restent. */
export function withdrawWeb(form: BottleForm, filled: Filled): { form: BottleForm; filled: Filled } {
  const pick = (web: boolean) => Object.fromEntries(Object.entries(filled).filter(([, f]) => (f.url !== undefined) === web)) as Filled;
  return { form: withdraw(form, pick(true)), filled: pick(false) };
}

/** Deux valeurs vraiment différentes : « Islay » et « Islay, Écosse » disent la même chose. */
const plain = (v: unknown) => String(v).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim();
const apart = (a: unknown, b: unknown) => !plain(a).includes(plain(b)) && !plain(b).includes(plain(a));

/**
 * Complète seulement ce qui est vide ou simplement déduit : ni l'étiquette, ni une saisie ne sont remplacées. `disputed` :
 * caractéristiques déjà en désaccord entre des sites ; une relance ne les tranche pas. `conflicts` : désaccords avec ce
 * qu'une recherche précédente avait posé, alors retiré. `typeFree` : le type n'est encore qu'une valeur de départ.
 */
export function complete(form: BottleForm, filled: Filled, found: Research, volumeChosen: boolean, disputed: string[] = [], typeFree = false): { form: BottleForm; filled: Filled; conflicts: Conflict[] } {
  const next = { ...form } as BottleForm & Record<string, unknown>;
  const now: Filled = { ...filled };
  // Une déduction faite d'après la photo cède à un fait lu ; une déduction déjà tirée d'une page, non.
  const free = (key: keyof BottleForm) =>
    blank(form[key]) || (untouchedByHost(form, filled, key) && filled[key]?.origin === 'deduit' && filled[key]?.url === undefined) || (key === 'volume_ml' && !volumeChosen && filled[key] === undefined);
  const put = (key: keyof BottleForm, value: unknown, from: { origin: Origin; url: string; passage?: string }) => {
    (next as Record<string, unknown>)[key] = value;
    now[key] = { value, origin: from.origin, url: from.url, passage: from.passage };
  };
  const differ: Conflict[] = [];
  for (const f of found.fields) {
    if (free(f.field)) put(f.field, f.value, f);
    else if (filled[f.field]?.origin === 'etiquette' && f.origin === 'page' && !TEXTS.includes(f.field) && untouchedByHost(form, filled, f.field) && apart(form[f.field], f.value))
      differ.push({ field: f.field, kept: true, values: [{ value: form[f.field] as string | number, site: 'votre étiquette', url: '' }, { value: f.value, site: new URL(f.url).hostname.replace(/^www\./, ''), url: f.url }] });
  }
  // Écrits en toutes lettres sur les pages : posés même quand l'IA ne les a pas repris. Un type déjà précisé par l'hôte reste.
  const read = found.read;
  if (read?.abv && blank(next.abv)) put('abv', read.abv.value, { origin: 'page', ...read.abv });
  if (typeFree && blank(form.subcategory) && blank(form.type_details)) {
    const [said, guessed] = [read?.category, found.offer?.category];
    if (said && (!guessed || guessed.slug === said.slug)) put('category', said.slug, { origin: 'page', ...said });
    else if (!said && guessed) put('category', guessed.slug, { origin: 'deduit', url: found.sources[0]?.url ?? '' });
  }
  const c = found.classification ?? {};
  if (c.subcategory && free('subcategory')) {
    put('subcategory', c.subcategory.value, { origin: 'deduit', url: c.subcategory.proofs[0]?.url ?? '' });
    now.subcategory = { ...now.subcategory!, proofs: c.subcategory.proofs };
  }
  for (const key of ['families', 'tags'] as const) {
    const more = c[key];
    if (!more) continue;
    // Liste venue des pages et laissée telle quelle : complétée, dans la limite de la fiche. Une liste retouchée par l'hôte reste.
    const ours = !free(key) && filled[key]?.origin === 'deduit' && untouchedByHost(form, filled, key);
    if (!free(key) && !ours) continue;
    const start = ours ? form[key] : [];
    const added = more.value.filter((v) => !start.includes(v)).slice(0, Math.max(0, MOST[key] - start.length));
    if (added.length === 0) continue;
    const proofs = [...(ours ? (filled[key]?.proofs ?? []) : []), ...more.proofs.filter((p) => added.includes(p.key))];
    put(key, [...start, ...added], { origin: 'deduit', url: proofs[0]?.url ?? '' });
    now[key] = { ...now[key]!, proofs };
  }
  // Une seule intensité donnée par l'hôte, et toutes restent les siennes (décision 0088) ; sinon, chacune se complète à part.
  const mine = ourAxes(form, filled);
  const removed = Object.keys((filled.axes?.value ?? {}) as Record<string, unknown>).filter((k) => !mine.includes(k));
  const axes = Object.entries(found.offer?.axes ?? {}).filter(([k]) => !mine.includes(k) && !removed.includes(k));
  if (axes.length > 0 && Object.entries(form.axes).every(([k, v]) => mine.includes(k) || blank(v?.value))) {
    const kept = proofsOf(form, filled, 'axes');
    put('axes', { ...Object.fromEntries(mine.map((k) => [k, form.axes[k]])), ...Object.fromEntries(axes.map(([k, a]) => [k, { value: a.value, certainty: 'estimated' }])) }, { origin: 'deduit', url: kept[0]?.url ?? axes[0]![1].url });
    // Chaque intensité garde sa propre preuve : celle de la première ne vaut pas pour les autres.
    now.axes = { ...now.axes!, proofs: [...kept, ...axes.map(([k, a]) => ({ key: k, label: a.label ?? k, value: `${a.value} sur 5`, url: a.url, site: a.site ?? new URL(a.url).hostname.replace(/^www\./, ''), passage: a.passage }))] };
  }
  const conflicts: Conflict[] = differ;
  if (c.type_details || found.conflicts?.some((x) => x.detail)) {
    // Caractéristique par caractéristique, chacune avec ses preuves : celles déjà choisies restent.
    const details = { ...form.type_details };
    const ours = ourDetails(form, filled);
    let proofs = proofsOf(form, filled, 'type_details');
    const drop = (k: string) => {
      delete details[k];
      delete ours[k];
      proofs = proofs.filter((p) => p.key !== k);
    };
    for (const x of found.conflicts ?? []) if (x.detail && x.detail in ours) drop(x.detail);
    for (const [k, v] of Object.entries(c.type_details?.value ?? {})) {
      const theirs = c.type_details!.proofs.filter((p) => p.key === k);
      if (disputed.includes(k)) continue;
      if (blank(details[k])) {
        details[k] = v;
        ours[k] = v;
        proofs.push(...theirs);
      } else if (k in ours && !same(ours[k], v) && !Array.isArray(v)) {
        // Une seconde recherche contredit la première : rien ne reste posé, l'hôte tranche.
        const said = proofs.find((p) => p.key === k);
        conflicts.push({ field: 'type_details', detail: k, label: theirs[0]?.label ?? said?.label ?? k, values: [...(said ? [{ value: said.value, site: said.site, url: said.url }] : []), ...theirs.slice(0, 1).map((p) => ({ value: p.value, site: p.site, url: p.url }))] });
        drop(k);
      }
    }
    next.type_details = details;
    if (Object.keys(ours).length > 0) now.type_details = { value: ours, origin: 'deduit', url: proofs[0]?.url, proofs };
    else delete now.type_details;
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
  return { form: next, filled: now, conflicts };
}

/** Taille d'une liste complète : au-delà, une relance n'ajoute rien. */
const MOST = { families: 4, tags: 6 } as const;

/**
 * Ce qu'une seconde recherche peut encore préciser, sans le réclamer : repères souvent absents, listes à peine commencées par
 * l'IA. Ajouté à une relance déjà utile, jamais une raison d'en payer une.
 */
export function extras(form: BottleForm, filled: Filled, volumeChosen: boolean): (keyof BottleForm)[] {
  const secondary = (['age_years', 'producer', 'bottler', 'expression', 'vintage', 'bottled_year', 'batch', 'edition'] as const).filter((k) => blank(form[k]));
  const short = (['families', 'tags'] as const).filter((k) => form[k].length > 0 && form[k].length < MOST[k] / 2 && filled[k]?.url !== undefined && untouchedByHost(form, filled, k));
  const mine = ourAxes(form, filled);
  const axes = mine.length > 0 && Object.entries(form.axes).every(([k, v]) => mine.includes(k) || blank(v?.value));
  return [...secondary, ...short, ...(axes ? (['axes'] as const) : []), ...(!volumeChosen && filled.volume_ml === undefined ? (['volume_ml'] as const) : [])];
}

/** Ce qu'une fiche complète contient, hors saisie personnelle ; l'année ou le lot, souvent absents, ne sont pas réclamés. */
const EXPECTED = ['brand', 'distillery', 'country', 'region', 'abv', 'age_statement', 'cask', 'description', 'character', 'nose', 'palate', 'finish', 'story_text', 'subcategory', 'families', 'axes', 'tags', 'type_details'] as const;
/** Spiritueux sans vieillissement en fût, en règle générale : ni âge ni fût à chercher. */
const UNAGED = ['gin', 'vodka', 'liqueurs', 'vermouths-et-aperitifs'];

/** Champs encore vides après la recherche, et ceux qui n'ont pas de sens pour ce type de spiritueux. Une caractéristique vide parmi d'autres remplies manque aussi. */
export function gaps(form: BottleForm, has: { subcategories: boolean; details: string[] }): { missing: (keyof BottleForm)[]; notApplicable: (keyof BottleForm)[] } {
  const none = (k: (typeof EXPECTED)[number]) =>
    (UNAGED.includes(form.category) && (k === 'age_statement' || k === 'cask')) || (k === 'subcategory' && !has.subcategories) || (k === 'type_details' && has.details.length === 0);
  const empty = EXPECTED.filter((k) => (k === 'age_statement' ? blank(form.age_statement) && form.age_years === null : k === 'type_details' ? has.details.some((d) => blank(form.type_details[d])) : blank(form[k])));
  return { missing: empty.filter((k) => !none(k)), notApplicable: empty.filter((k) => none(k) && k !== 'subcategory' && k !== 'type_details') };
}

export interface SearchOptions {
  /** Page choisie par l'hôte, lue en premier. */
  link?: string;
  /** Relance : seulement ces champs, sur d'autres sites. */
  only?: (keyof BottleForm)[];
  seen?: string[];
  /** Caractéristiques déjà en désaccord : une relance ne les tranche pas. */
  disputed?: string[];
}

/**
 * Demandes parties et encore sans réponse. « Arrêter » n'interrompt pas le serveur : reprendre la même demande attend la réponse
 * déjà en route au lieu d'en payer une seconde. Le serveur fait le même contrôle entre deux pages.
 */
const flying: { about: unknown[]; reply: Promise<unknown> }[] = [];
function once<T>(about: unknown[], send: () => Promise<T>): Promise<T> {
  const known = flying.find((f) => f.about.length === about.length && f.about.every((x, i) => x === about[i]));
  if (known) return known.reply as Promise<T>;
  const mine = { about, reply: send().finally(() => flying.splice(flying.indexOf(mine), 1)) };
  flying.push(mine);
  return mine.reply;
}

export const searchPages = (a: Asked, o: SearchOptions = {}): Promise<Research> => {
  const body = { ...a, ...(o.link ? { lien: o.link } : {}), ...(o.only ? { seulement: o.only.includes('age_statement') ? [...o.only, 'age_years'] : o.only, deja: o.seen ?? [] } : {}) };
  return once(['recherche', JSON.stringify(body)], () => requestJson<Research>('POST', '/gestion/api/ia-directe/recherche', body));
};

export const readLabels = (face: File, back: File | null, link: string): Promise<Reading> => once(['photos', face, back, link.trim()], () => sendLabels(face, back, link));

async function sendLabels(face: File, back: File | null, link: string): Promise<Reading> {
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
