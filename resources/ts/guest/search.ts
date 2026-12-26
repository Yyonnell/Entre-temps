/**
 * Recherche locale de la carte (mission 1b-A).
 *
 * Elle travaille uniquement sur la projection publique déjà chargée : aucune
 * donnée privée n'entre dans l'index et rien n'est envoyé au serveur.
 *
 * Règles :
 * - insensible à la casse et aux accents, mots partiels (« glen », « reposa ») ;
 * - fautes tolérées : 1 lettre pour les mots de 4 à 7 lettres, 2 au-delà ;
 * - synonymes : table intégrée + synonymes des mots-clés envoyés par le serveur ;
 * - négations : « sans tourbe », « pas boisé », « sans tourbe ni sucre », « -fumé » ;
 * - notions distinctes : tourbé ≠ fumé, douceur perçue ≠ sucre ajouté ;
 *   absent (0), faible et inconnu ne sont pas confondus ;
 * - exclusion prudente : une négation retire les références où la notion est
 *   présente (même faiblement) ; une valeur inconnue n'est pas traitée comme
 *   « présente », mais n'est pas non plus présentée comme « absente ».
 */
import type { PublicBottle } from './types';

export function normalize(text: string): string {
  return text
    .replace(/œ/gi, 'oe')
    .replace(/æ/gi, 'ae')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase()
    .replace(/[’'`´]/g, ' ')
    .replace(/[^a-z0-9%\s]/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
}

export function words(text: string): string[] {
  const n = normalize(text);
  return n ? n.split(' ') : [];
}

/** Distance d'édition bornée (au-delà de `max`, renvoie max + 1). */
export function editDistance(a: string, b: string, max: number): number {
  if (Math.abs(a.length - b.length) > max) return max + 1;
  let prev = Array.from({ length: b.length + 1 }, (_, i) => i);
  for (let i = 1; i <= a.length; i++) {
    const cur = [i];
    let rowMin = i;
    for (let j = 1; j <= b.length; j++) {
      const cost = a[i - 1] === b[j - 1] ? 0 : 1;
      cur[j] = Math.min(prev[j] + 1, cur[j - 1] + 1, prev[j - 1] + cost);
      rowMin = Math.min(rowMin, cur[j]);
    }
    if (rowMin > max) return max + 1;
    prev = cur;
  }
  return prev[b.length];
}

export function allowedTypos(term: string): number {
  if (term.length >= 8) return 2;
  if (term.length >= 4) return 1;
  return 0;
}

/** Un mot de la requête correspond-il à un mot indexé ? */
export function wordMatches(term: string, word: string, fuzzy = true): boolean {
  if (word === term || word.startsWith(term)) return true;
  if (!fuzzy) return false;
  const max = allowedTypos(term);
  if (max === 0) return false;
  if (editDistance(term, word, max) <= max) return true;
  // Mot partiel avec une faute (« reposdo » → « reposado »).
  return term.length >= 5 && word.length > term.length && editDistance(term, word.slice(0, term.length), max) <= max;
}

// ---------------------------------------------------------------------------
// Notions : évaluées sur les données structurées, pas seulement sur le texte.

type Presence = 'yes' | 'no' | 'unknown';

interface Concept {
  terms: string[];
  /** Présence pour une recherche positive (seuil « net »). */
  positive: (b: PublicBottle) => Presence;
  /** Présence pour une exclusion (seuil prudent : même faible). */
  negative: (b: PublicBottle) => Presence;
}

const detail = (b: PublicBottle, key: string) => b.typeDetails.find((d) => d.key === key)?.code ?? null;
const axis = (b: PublicBottle, key: string): number | null => b.axes[key]?.value ?? null;
const hasFamily = (b: PublicBottle, key: string) => b.aromaFamilies.includes(key);
const hasTag = (b: PublicBottle, ...labels: string[]) => b.tags.some((t) => labels.includes(normalize(t)));

function peat(b: PublicBottle): Presence {
  if (hasTag(b, 'tourbe', 'tourbee')) return 'yes';
  const level = detail(b, 'peat_level');
  if (level === 'none') return 'no';
  if (typeof level === 'string') return 'yes';
  return b.categoryKey === 'whisky' ? 'unknown' : 'no';
}

function family(key: string, axisKey: string | null, positiveMin: number, negativeMin: number, tags: string[] = []) {
  const test = (min: number) => (b: PublicBottle): Presence => {
    if (hasFamily(b, key) || hasTag(b, ...tags)) return 'yes';
    const v = axisKey ? axis(b, axisKey) : null;
    if (v === null) return 'unknown';
    return v >= min ? 'yes' : 'no';
  };
  return { positive: test(positiveMin), negative: test(negativeMin) };
}

function addedSugar(b: PublicBottle): Presence {
  if (b.categoryKey === 'liqueurs') return 'yes';
  const v = detail(b, 'added_sugar');
  if (v === 'added') return 'yes';
  if (v === 'none') return 'no';
  return 'unknown';
}

export const CONCEPTS: Record<string, Concept> = {
  // Tourbé ≠ fumé : un mezcal fumé n'est pas tourbé.
  tourbe: { terms: ['tourbe', 'tourbee', 'tourbes', 'tourbees', 'peat', 'peated', 'peaty'], positive: peat, negative: peat },
  fume: {
    terms: ['fume', 'fumee', 'fumes', 'fumees', 'smoky', 'smoke', 'fumo'],
    ...family('fume', 'fume', 2, 1, ['fume', 'fumee']),
    // Exclusion prudente : une référence tourbée est aussi écartée de « sans fumé ».
    negative: (b) => {
      const f = family('fume', 'fume', 2, 1, ['fume', 'fumee']).negative(b);
      return f === 'yes' || peat(b) === 'yes' ? 'yes' : f;
    },
  },
  boise: { terms: ['boise', 'boisee', 'boises', 'bois', 'chene', 'oak', 'woody'], ...family('boise', 'boise', 3, 2, ['boise']) },
  fruite: { terms: ['fruite', 'fruitee', 'fruites', 'fruity'], ...family('fruite', 'fruite', 3, 2, ['fruite']) },
  epice: { terms: ['epice', 'epicee', 'epices', 'epicees', 'spicy'], ...family('epice', 'epices', 3, 2, ['epice', 'epicee']) },
  floral: { terms: ['floral', 'florale', 'floraux', 'fleuri', 'fleurie'], ...family('floral', null, 9, 9, ['floral']) },
  vegetal: { terms: ['vegetal', 'vegetale', 'herbace', 'herbacee'], ...family('vegetal', null, 9, 9, ['vegetal', 'herbace']) },
  gourmand: { terms: ['gourmand', 'gourmande'], ...family('gourmand', null, 9, 9, ['gourmand']) },
  // Douceur perçue (axe) ≠ sucre ajouté (caractéristique du rhum, liqueurs).
  doux: { terms: ['doux', 'douce', 'douceur', 'suave'], ...family('__aucune__', 'douceur', 4, 3) },
  sucre: { terms: ['sucre', 'sucree', 'sucres', 'sucrees', 'sugar'], positive: addedSugar, negative: addedSugar },
};

export const CONCEPT_BY_TERM = new Map<string, string>();
for (const [key, c] of Object.entries(CONCEPTS)) for (const t of c.terms) CONCEPT_BY_TERM.set(t, key);

/** Synonymes et abréviations intégrés (les synonymes des mots-clés viennent du serveur). */
export const BUILTIN_SYNONYMS: Record<string, string[]> = {
  px: ['pedro ximenez'],
  pedro: ['px'],
  ximenez: ['px'],
  nas: ['sans age'],
  cs: ['brut de fut'],
  agricole: ['pur jus de canne'],
  bourbon: ['bourbon', 'ex bourbon'],
  sherry: ['xeres', 'oloroso', 'pedro ximenez'],
  xeres: ['sherry', 'oloroso'],
  rum: ['rhum'],
  ron: ['rhum'],
  whiskey: ['whisky'],
  scotch: ['ecosse'],
  japonais: ['japon'],
  ecossais: ['ecosse'],
};

// ---------------------------------------------------------------------------
// Analyse de la requête.

const NEGATIONS = new Set(['sans', 'pas', 'non', 'ni', 'aucun', 'aucune', 'jamais', 'hors']);
const STOPWORDS = new Set([
  'de', 'd', 'du', 'des', 'la', 'le', 'les', 'l', 'un', 'une', 'et', 'ou', 'a', 'au', 'aux', 'trop', 'tres', 'en', 'avec', 'qui', 'est', 'peu',
]);

export interface QueryTerm {
  term: string;
  negated: boolean;
}

export interface ParsedQuery {
  terms: QueryTerm[];
  /** « sans âge » : référence sans mention d'âge (et non une négation). */
  noAgeStatement: boolean;
}

export function parseQuery(query: string): ParsedQuery {
  const raw = query.replace(/(^|\s)-(\S)/g, '$1sans $2');
  const tokens = words(raw);
  const terms: QueryTerm[] = [];
  let noAgeStatement = false;
  let negating = false;

  for (let i = 0; i < tokens.length; i++) {
    const tok = tokens[i];
    if (tok === 'sans' && tokens[i + 1] === 'age') {
      noAgeStatement = true;
      i++;
      negating = false;
      continue;
    }
    if (NEGATIONS.has(tok)) {
      negating = true;
      continue;
    }
    if (STOPWORDS.has(tok)) continue;
    terms.push({ term: tok, negated: negating });
    negating = false;
  }
  return { terms, noAgeStatement };
}

// ---------------------------------------------------------------------------
// Index.

export interface IndexedBottle {
  bottle: PublicBottle;
  words: string[];
  text: string;
}

export function indexBottle(b: PublicBottle, familyLabels: Record<string, string> = {}): IndexedBottle {
  const parts: (string | null | number)[] = [
    b.name, b.brand, b.expression, b.distillery, b.producer, b.bottler, b.country, b.region,
    b.category, b.subcategory, b.character, b.age, b.vintage, b.description, b.nose, b.palate, b.finish,
    ...b.tags,
    ...b.aromaFamilies.map((k) => familyLabels[k] ?? k),
    ...b.typeDetails.flatMap((d) => (Array.isArray(d.value) ? d.value : typeof d.code === 'boolean' ? (d.code ? [d.label] : []) : [d.value])),
  ];
  const text = normalize(parts.filter((p) => p !== null && p !== '').join(' '));
  return { bottle: b, words: [...new Set(text.split(' ').filter(Boolean))], text };
}

export type SynonymTable = Map<string, string[]>;

/** Construit la table de synonymes (dans les deux sens) à partir de la table intégrée et du serveur. */
export function buildSynonyms(server: { term: string; tag: string }[] = []): SynonymTable {
  const table: SynonymTable = new Map();
  const add = (a: string, b: string) => {
    const k = normalize(a);
    const v = normalize(b);
    if (!k || !v || k === v) return;
    table.set(k, [...new Set([...(table.get(k) ?? []), v])]);
  };
  for (const [k, list] of Object.entries(BUILTIN_SYNONYMS)) for (const v of list) add(k, v);
  for (const { term, tag } of server) {
    add(term, tag);
    add(tag, term);
  }
  return table;
}

/**
 * Associations aromatiques du serveur (lot 6d), dans les deux sens et sans la table intégrée : des
 * rapprochements pour les seules préférences positives de Me conseiller, jamais des équivalences de
 * recherche ni d'exclusion (revue ChatGPT de la PR 54).
 */
export function buildAssociations(server: { term: string; tag: string }[] = []): SynonymTable {
  const table: SynonymTable = new Map();
  const add = (a: string, b: string) => {
    const k = normalize(a);
    const v = normalize(b);
    if (!k || !v || k === v) return;
    table.set(k, [...new Set([...(table.get(k) ?? []), v])]);
  };
  for (const { term, tag } of server) {
    add(term, tag);
    add(tag, term);
  }
  return table;
}

function textMatches(entry: IndexedBottle, alternative: string, fuzzy: boolean): boolean {
  if (alternative.includes(' ')) return entry.text.includes(alternative);
  return entry.words.some((w) => wordMatches(alternative, w, fuzzy));
}

export function termMatches(entry: IndexedBottle, term: string, synonyms: SynonymTable, negated: boolean): boolean {
  const conceptKey = CONCEPT_BY_TERM.get(term);
  if (conceptKey) {
    const c = CONCEPTS[conceptKey];
    // Négation : exclusion prudente sur la notion structurée et sur le texte des mots-clés et familles.
    const presence = negated ? c.negative(entry.bottle) : c.positive(entry.bottle);
    // Notion non documentée : on se rabat sur le texte (description, nez, bouche…).
    return presence === 'yes' || (presence === 'unknown' && c.terms.some((t) => textMatches(entry, t, false)));
  }
  const alternatives = [term, ...(synonyms.get(term) ?? [])];
  // Une exclusion ne s'applique pas « à peu près » : pas de tolérance aux fautes.
  return alternatives.some((alt) => textMatches(entry, alt, !negated));
}

export function matchesQuery(entry: IndexedBottle, query: ParsedQuery, synonyms: SynonymTable): boolean {
  if (query.noAgeStatement && (entry.bottle.ageYears !== null || /\d/.test(entry.bottle.age ?? ''))) return false;
  return query.terms.every(({ term, negated }) => {
    const hit = termMatches(entry, term, synonyms, negated);
    return negated ? !hit : hit;
  });
}

/** Filtre les références selon la requête, en conservant l'ordre reçu. */
export function search(
  entries: IndexedBottle[],
  query: string,
  synonyms: SynonymTable = buildSynonyms(),
): PublicBottle[] {
  const parsed = parseQuery(query);
  if (parsed.terms.length === 0 && !parsed.noAgeStatement) return entries.map((e) => e.bottle);
  return entries.filter((e) => matchesQuery(e, parsed, synonyms)).map((e) => e.bottle);
}
