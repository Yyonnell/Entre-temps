/**
 * « Me conseiller » sans compte (lot 3, CDC §3.3) : classement LOCAL, instantané, sur la seule
 * projection publique déjà chargée. Aucun appel réseau, aucune IA, aucune donnée personnelle.
 *
 * Règles :
 * - seules les références de la carte sont proposées (le serveur n'envoie que celles-ci) ;
 * - un curseur est une préférence d'intensité, jamais une note de qualité ; « sans préférence »
 *   n'influence rien ;
 * - un profil inconnu n'est jamais confondu avec un profil faible : il est signalé et compte
 *   moins qu'une correspondance avérée ;
 * - les exclusions du texte libre (« sans tourbe ») écartent les références où la notion est
 *   présente ; si elle est seulement inconnue, la référence reste mais la réserve est dite ;
 * - sélection limitée et expliquée, résultat vide honnête.
 */
import { ageKind } from './filters';
import { buildSynonyms, CONCEPT_BY_TERM, CONCEPTS, indexBottle, normalize, parseQuery, termMatches, type IndexedBottle, type SynonymTable } from './search';
import type { PublicBottle, RefItem } from './types';

/** 1 = très faible ou absent … 5 = très marqué. Absent de l'objet = sans préférence. */
export type Level = 1 | 2 | 3 | 4 | 5;

export interface AdvisorPrefs {
  text: string;
  category: string | null;
  axes: Partial<Record<string, Level>>;
  /** Types nommés dans le texte, sans type choisi : la sélection s'y tient (décision 0083). */
  types?: string[];
}

export const EMPTY_PREFS: AdvisorPrefs = { text: '', category: null, axes: {} };

/** Axes présentés en tête (CDC) ; depuis le mandat du 27.12, tous les axes sont visibles d'office. */
export const MAIN_AXES = ['fruite', 'douceur', 'intensite'];

export const LEVEL_LABELS: Record<Level, string> = { 1: 'Très faible ou absent', 2: 'Faible', 3: 'Moyen', 4: 'Marqué', 5: 'Très marqué' };

/** Position visée sur l'échelle de la fiche (0 = absent … 5). */
const TARGET: Record<Level, number> = { 1: 0.5, 2: 1.5, 3: 2.5, 4: 3.75, 5: 5 };

/** Poids d'un critère dont la donnée est inconnue : ni correspondance, ni rejet. */
const UNKNOWN_CREDIT = 0.4;
/** Crédit d'un rapprochement par association aromatique : moins qu'une correspondance, plus qu'une inconnue. */
const ASSOCIATION_CREDIT = 0.6;

/** Score minimal (0 à 1) pour être proposé. */
export const MIN_SCORE = 0.55;

export const MAX_RESULTS = 5;

/**
 * Tolérance élargie (mandat du 27.12) : une référence à un niveau près de chaque préférence d'axe
 * (fruité 3 pour une envie à 2) est proposée en complément, derrière les meilleures correspondances.
 * Une donnée inconnue n'en fait jamais partie, et le texte libre doit correspondre.
 */
export const NEARBY_MAX = 3;
/** Écart maximal avec la cible pour un voisin : un niveau de l'échelle des envies. */
const NEIGHBOUR_GAP = 1.75;

/**
 * Profil gustatif de l'invité (lot 3d), utilisé seulement s'il le demande : niveaux retenus par axe et
 * références déjà dans son carnet. Un curseur réglé à la main l'emporte toujours sur le profil.
 */
export interface AdvisorProfile {
  axes: Partial<Record<string, Level>>;
  /** Goûts propres aux types assez évalués (décision 0083) : une bouteille se compare à ceux de son type, sinon à `axes`. */
  byType?: Record<string, Partial<Record<string, Level>>>;
  tasted: ReadonlySet<string>;
  /** « Découvrir d'autres horizons » (décision 0066) : ce qui s'écarte du profil, jamais ce qui est déjà au carnet. */
  explore?: boolean;
}

/** Autres noms d'un type, comme sur le serveur (`OfferIdentity::TYPES`). */
const TYPE_WORDS: Record<string, string> = { rum: 'rhum', ron: 'rhum', whiskey: 'whisky', scotch: 'whisky', bourbon: 'whisky' };

/** Types nommés et voulus dans le texte libre, comme sur le serveur (`OfferIdentity::wanted`). */
export function typesInText(text: string, types: RefItem[]): string[] {
  const wanted = parseQuery(normalize(text).replace(/\bsingle malts?\b/g, 'whisky').replace(/\b(?:futs?|finition|finish|barriques?)(?: de| d)? \w+/g, ' ').replace(/\b\w+ (?=casks?\b|finish\b)/g, ' '))
    .terms.filter((t) => !t.negated)
    .map((t) => t.term);
  return types.filter((t) => wanted.some((w) => [w, w.replace(/s$/, '')].some((x) => x === normalize(t.label) || TYPE_WORDS[x] === t.key))).map((t) => t.key);
}

/** Seul type en jeu ; null s'il n'y en a aucun, ou plusieurs. */
export function typeInText(text: string, types: RefItem[]): string | null {
  const found = typesInText(text, types);
  return found.length === 1 ? found[0] : null;
}

/** Écart (0 à 1) avec le profil à partir duquel une référence dépayse pleinement : au-delà, rien à gagner. */
const EXPLORE_FULL = 0.5;

/** Poids d'un axe venu du profil (moindre qu'un curseur réglé à la main). */
const PROFILE_WEIGHT = 0.5;

/** Proximité minimale (0 à 1) avec le profil pour parler de « proche de vos goûts ». */
const CLOSE_MIN = 0.75;

export type AdviceKind = 'tasted' | 'close' | 'discovery';

export interface Advice {
  /** Avec un profil : déjà dans le carnet, proche des goûts, ou découverte. */
  kind?: AdviceKind;
  bottle: PublicBottle;
  score: number;
  matches: string[];
  compromises: string[];
  unknown: string[];
  /** Différence principale avec l'alternative suivante, s'il y en a une. */
  versus: string | null;
  /** Recommandée par le sommelier IA : ses raisons, en tête de la carte. */
  ai?: string[];
}

export interface AdviceResult {
  results: Advice[];
  /** Références de la catégorie choisie, avant exclusions. */
  considered: number;
  excluded: number;
  /** Mots du texte que le classement local ne sait pas exploiter. */
  ignoredWords: string[];
  /** Exclusions inexploitables (mot inconnu de toute la carte) : non appliquées, ni garanties. */
  unusableExclusions: string[];
  /** Aucune préférence exprimée : sélection d'ouverture. */
  neutral: boolean;
  /** Références voisines (un niveau d'écart), en complément des meilleures correspondances. */
  nearby: Advice[];
}

function axisLabel(axes: RefItem[], key: string): string {
  return axes.find((a) => a.key === key)?.label ?? key;
}

function describe(v: number): string {
  if (v === 0) return 'absent';
  if (v <= 1) return 'très faible';
  if (v <= 2) return 'faible';
  if (v <= 3) return 'moyen';
  if (v <= 4) return 'marqué';
  return 'très marqué';
}

interface Scored {
  entry: IndexedBottle;
  total: number;
  weight: number;
  matches: string[];
  compromises: string[];
  unknown: string[];
  /** Proximité moyenne avec les axes du profil connus de la fiche (null : rien à comparer). */
  near?: number | null;
  /** Toutes les envies explicites sont connues de la fiche et à un niveau près au plus. */
  neighbour: boolean;
}

export function recommend(
  bottles: PublicBottle[],
  prefs: AdvisorPrefs,
  axes: RefItem[],
  synonyms: SynonymTable = buildSynonyms(),
  familyLabels: Record<string, string> = {},
  profile: AdvisorProfile | null = null,
  associations: SynonymTable = new Map(),
  /** Références choisies par le sommelier IA : toutes gardées, sans seuil, si elles respectent type et exclusions. */
  only: ReadonlySet<string> | null = null,
): AdviceResult {
  const explore = profile?.explore === true;
  const scope = prefs.category ? [prefs.category] : (prefs.types ?? []);
  const inCategory = scope.length > 0 ? bottles.filter((b) => scope.includes(b.categoryKey ?? '')) : bottles;
  const pool = explore ? inCategory.filter((b) => !profile.tasted.has(b.id)) : inCategory;
  const index = pool.map((b) => indexBottle(b, familyLabels));
  const parsed = parseQuery(prefs.text);
  const axisPrefs = Object.entries(prefs.axes).filter((e): e is [string, Level] => typeof e[1] === 'number');
  const positives = parsed.terms.filter((t) => !t.negated);
  const negatives = parsed.terms.filter((t) => t.negated);

  // Un mot qui ne correspond à rien dans toute la carte n'est pas exploitable localement : on le dit.
  const allIndex = scope.length > 0 || explore ? bottles.map((b) => indexBottle(b, familyLabels)) : index;
  // Rapprochement par association (lot 6d) : vaut aussi pour une notion structurée (« tourbé » pour « fumé »).
  const associated = (entry: IndexedBottle, term: string) => (associations.get(term) ?? []).find((alt) => termMatches(entry, alt, synonyms, false));
  const ignoredWords = positives
    .filter(({ term }) => !CONCEPT_BY_TERM.has(term) && !allIndex.some((e) => termMatches(e, term, synonyms, false) || associated(e, term)))
    .map((t) => t.term);
  // Plusieurs types nommés : la sélection les respecte déjà, et aucune bouteille ne peut répondre à deux.
  const named = (t: string) => scope.length > 1 && [t, t.replace(/s$/, '')].some((x) => scope.includes(TYPE_WORDS[x] ?? x));
  const usable = positives.filter((t) => !ignoredWords.includes(t.term) && !named(t.term));
  // « scotch » : aucune fiche ne l'écrit, mais il a servi à choisir le type.
  const unused = ignoredWords.filter((w) => !scope.includes(TYPE_WORDS[w] ?? ''));
  // Exclusion d'un mot que ni les notions ni aucune fiche ne connaissent : inexploitable localement.
  const unusableExclusions = negatives
    .filter(({ term }) => !CONCEPT_BY_TERM.has(term) && !allIndex.some((e) => termMatches(e, term, synonyms, false)))
    .map((t) => t.term);
  // Axes du profil non réglés à la main : ils complètent les préférences avec un poids moindre.
  const usableAxes = (levels: Partial<Record<string, Level>>) =>
    Object.entries(levels).filter((e): e is [string, Level] => typeof e[1] === 'number' && prefs.axes[e[0]] === undefined);
  const generalAxes = profile ? usableAxes(profile.axes) : [];
  const axesByType = new Map(Object.entries(profile?.byType ?? {}).map(([type, levels]) => [type, usableAxes(levels)]));
  const neutral = !prefs.types?.length && axisPrefs.length === 0 && generalAxes.length === 0 && ![...axesByType.values()].some((l) => l.length > 0) && usable.length === 0 && negatives.length === 0 && !parsed.noAgeStatement;

  let excluded = 0;
  const scored: Scored[] = [];
  for (const entry of index) {
    const b = entry.bottle;
    const profileAxes = axesByType.get(b.categoryKey ?? '') ?? generalAxes;
    const s: Scored = { entry, total: 0, weight: 0, matches: [], compromises: [], unknown: [], neighbour: true };

    // Exclusions explicites : la notion présente (même faiblement) écarte la référence.
    let out = false;
    for (const { term } of negatives) {
      if (termMatches(entry, term, synonyms, true)) {
        out = true;
        break;
      }
      const concept = CONCEPT_BY_TERM.get(term);
      if (concept) {
        // Notion structurée : absence attestée par la fiche, ou seulement non documentée.
        if (CONCEPTS[concept].negative(b) === 'no') s.matches.push(`sans ${term} (indiqué par la fiche)`);
        else s.unknown.push(`absence de « ${term} » non confirmée`);
      } else if (!unusableExclusions.includes(term)) {
        // Mot simplement absent du texte de la fiche : ce n'est pas une absence garantie.
        s.unknown.push(`« ${term} » non mentionné, absence non garantie`);
      }
    }
    if (parsed.noAgeStatement) {
      // Décision 0014 : âge renseigné (chiffre ou mention comme XO), NAS déclaré, ou inconnu.
      const kind = ageKind(b);
      if (kind === 'with') out = true;
      else if (kind === 'nas') s.matches.push('sans mention d’âge (déclaré)');
      else s.unknown.push('âge non renseigné');
    }
    if (out) {
      excluded++;
      continue;
    }

    for (const [key, level] of axisPrefs) {
      const label = axisLabel(axes, key);
      const v = b.axes[key]?.value;
      s.weight += 1;
      if (v === undefined || v === null) {
        s.total += UNKNOWN_CREDIT;
        s.unknown.push(`${label} : profil inconnu`);
        s.neighbour = false;
        continue;
      }
      const d = v - TARGET[level];
      s.total += Math.max(0, 1 - Math.abs(d) / 3);
      const estimated = b.axes[key]?.certainty === 'estimated' ? ' (estimé)' : '';
      if (Math.abs(d) <= 1) s.matches.push(`${label} ${describe(v)}${estimated}`);
      else if (Math.abs(d) <= NEIGHBOUR_GAP)
        s.compromises.push(`${label} un peu ${d > 0 ? 'plus' : 'moins'} marqué que souhaité : ${describe(v)}${estimated}`);
      else {
        s.compromises.push(`${label} ${d > 0 ? 'plus marqué' : 'moins marqué'} que souhaité : ${describe(v)}${estimated}`);
        s.neighbour = false;
      }
    }

    let near = 0;
    let nearWeight = 0;
    for (const [key, level] of profileAxes) {
      const label = axisLabel(axes, key);
      const v = b.axes[key]?.value;
      if (!explore) s.weight += PROFILE_WEIGHT;
      if (v === undefined || v === null) {
        if (!explore) s.total += UNKNOWN_CREDIT * PROFILE_WEIGHT;
        continue;
      }
      const d = v - TARGET[level];
      const fit = Math.max(0, 1 - Math.abs(d) / 3);
      near += fit;
      nearWeight += 1;
      if (explore) {
        if (Math.abs(d) > NEIGHBOUR_GAP) s.matches.push(`${d > 0 ? 'plus' : 'moins'} marqué que tes habitudes : ${label}`);
        continue;
      }
      s.total += fit * PROFILE_WEIGHT;
      if (Math.abs(d) <= 1) s.matches.push(`${label} ${describe(v)} (ton profil)`);
    }
    s.near = nearWeight ? near / nearWeight : null;
    if (explore && profileAxes.length > 0) {
      // Dépaysement jugé sur l'ensemble des axes connus ; sans donnée commune, on ne promet rien.
      s.weight += 1;
      if (s.near === null) {
        s.total += UNKNOWN_CREDIT;
        s.unknown.push('écart avec ton profil inconnu');
      } else s.total += Math.min(1, (1 - s.near) / EXPLORE_FULL);
    }

    for (const { term } of usable) {
      s.weight += 1;
      const concept = CONCEPT_BY_TERM.get(term);
      if (concept) {
        const p = CONCEPTS[concept].positive(b);
        const near = p === 'yes' || termMatches(entry, term, synonyms, false) ? undefined : associated(entry, term);
        if (p === 'yes' || termMatches(entry, term, synonyms, false)) {
          s.total += 1;
          s.matches.push(`« ${term} »`);
        } else if (near) {
          s.total += ASSOCIATION_CREDIT;
          s.matches.push(`proche de « ${term} » (${near})`);
        } else if (p === 'unknown') {
          s.total += UNKNOWN_CREDIT;
          s.unknown.push(`« ${term} » : non documenté`);
          s.neighbour = false;
        } else {
          s.neighbour = false;
          s.compromises.push(`peu ou pas « ${term} »`);
        }
      } else if (termMatches(entry, term, synonyms, false)) {
        s.total += 1;
        s.matches.push(`« ${term} »`);
      } else if (associated(entry, term)) {
        s.total += ASSOCIATION_CREDIT;
        s.matches.push(`proche de « ${term} » (${associated(entry, term)})`);
      } else {
        s.neighbour = false;
        s.compromises.push(`ne correspond pas à « ${term} »`);
      }
    }
    scored.push(s);
  }

  const score = (s: Scored) => (s.weight === 0 ? 1 : s.total / s.weight);
  const order = (a: Scored, b: Scored) =>
    score(b) - score(a) || b.matches.length - a.matches.length || a.entry.bottle.name.localeCompare(b.entry.bottle.name, 'fr');
  const ranked = only
    ? scored.filter((s) => only.has(s.entry.bottle.id)).sort(order)
    : neutral
    ? scored.slice(0, MAX_RESULTS)
    : scored
        .filter((s) => score(s) >= MIN_SCORE && (s.weight === 0 || s.matches.length > 0 || s.unknown.length > 0))
        .sort(order)
        .slice(0, MAX_RESULTS);
  // Voisins : seulement pour des envies d'axe explicites, jamais une inconnue prise pour une correspondance.
  const shown = new Set(ranked);
  const neighbours =
    only || neutral || axisPrefs.length === 0
      ? []
      : scored
          .filter((s) => !shown.has(s) && s.neighbour && s.unknown.length === 0)
          .sort(order)
          .slice(0, NEARBY_MAX);

  const kind = (s: Scored): AdviceKind | undefined => {
    if (!profile) return undefined;
    if (profile.tasted.has(s.entry.bottle.id)) return 'tasted';
    // Sans donnée commune avec le profil, rien ne dit si elle est proche ou dépaysante : aucun libellé.
    if (s.near == null) return undefined;
    return s.near >= CLOSE_MIN ? 'close' : 'discovery';
  };
  const advice = (list: Scored[]) =>
    list.map((s, i) => ({
      kind: kind(s),
      bottle: s.entry.bottle,
      score: Math.round(score(s) * 100) / 100,
      matches: s.matches,
      compromises: s.compromises,
      unknown: s.unknown,
      versus: !neutral && list[i + 1] ? difference(s.entry.bottle, list[i + 1].entry.bottle, axes) : null,
    }));

  return { results: advice(ranked), considered: pool.length, excluded, ignoredWords: unused, unusableExclusions, neutral, nearby: advice(neighbours) };
}

/**
 * Recommandations du sommelier IA replacées dans la carte de l'invité (décision 0075) : mêmes exclusions, type et
 * « découvrir » que le calcul local. Sans profil, l'ordre de l'IA est gardé ; avec un profil, connu de l'appareil seul,
 * il est combiné au classement local. Rien n'est ajouté à ce que l'IA a proposé.
 */
export function recommendPicks(
  picks: { id: string; reasons: string[] }[],
  bottles: PublicBottle[],
  prefs: AdvisorPrefs,
  axes: RefItem[],
  synonyms: SynonymTable = buildSynonyms(),
  familyLabels: Record<string, string> = {},
  profile: AdvisorProfile | null = null,
  associations: SynonymTable = new Map(),
): Advice[] {
  const place = new Map(picks.map((p, i) => [p.id, i]));
  const local = recommend(bottles, prefs, axes, synonyms, familyLabels, profile, associations, new Set(place.keys())).results;
  const rank = (a: Advice, i: number) => place.get(a.bottle.id)! + (profile ? i : 0);
  const chosen = local
    .map((advice, i) => ({ advice, rank: rank(advice, i) }))
    // À rang égal, le profil tranche (`local` est déjà trié par le classement local).
    .sort((a, b) => a.rank - b.rank)
    .slice(0, MAX_RESULTS)
    .map(({ advice }) => advice);
  return chosen.map((a, i) => ({
    ...a,
    ai: picks[place.get(a.bottle.id)!].reasons,
    versus: chosen[i + 1] ? difference(a.bottle, chosen[i + 1].bottle, axes) : null,
  }));
}

/** « Par rapport à X : plus boisé, moins fruité » (axes connus des deux, écart net seulement). */
export function difference(a: PublicBottle, b: PublicBottle, axes: RefItem[]): string | null {
  const parts: string[] = [];
  for (const { key, label } of axes) {
    const va = a.axes[key]?.value;
    const vb = b.axes[key]?.value;
    if (va === undefined || vb === undefined || va === null || vb === null || Math.abs(va - vb) < 2) continue;
    const l = label.toLowerCase();
    parts.push(`${va > vb ? 'plus' : 'moins'} ${/^[aeéèêiîoôuh]/.test(l) ? 'd’' : 'de '}${l}`);
  }
  return parts.length ? `Par rapport à ${b.name} : ${parts.slice(0, 3).join(', ')}.` : null;
}
