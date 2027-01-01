import type { Form } from './offerForm';

export interface Point {
  text: string;
  url?: string;
  site?: string;
}
/** Bouteille reconnue : lue sur des sites, ou estimée de mémoire par l'IA. */
export interface Opinion {
  name: string;
  read: boolean;
  auto: boolean;
  source: string;
  about: string | null;
  qualities: Point[];
  cautions: Point[];
  facts: { label: string; value: string }[];
  sources: { url: string; site: string }[];
  passages: { label: string; passage: string; url: string }[];
  /** Cherché et non trouvé, puis sites écartés et pourquoi : dit tel quel, jamais compté comme un défaut de la bouteille. */
  absent?: string[];
  aside?: string[];
  /** Valeurs avec leur page et leur passage : gardées avec l'envie, puis reprises dans la fiche après achat (décision 0098). */
  kept?: Kept;
}
export interface Kept {
  fields: Record<string, { value: string | number; origin: 'etiquette' | 'page' | 'deduit'; url?: string | null; passage?: string | null }>;
  profile: { kind: 'axes' | 'families'; key: string; url: string; passage: string }[];
}
/** Ce que le serveur garde d'une envie enrichie : texte et adresses de pages seulement, jamais une photo de marchand. */
export type Enrichment = Omit<Opinion, 'name' | 'auto' | 'kept'> & Partial<Kept> & { advice?: { summary: string | null; for: string[]; against: string[]; unknown: string[]; at: string } };

const KEPT = ['country', 'region', 'distillery', 'cask', 'age_statement', 'age_years', 'abv', 'volume_ml', 'description', 'nose', 'palate', 'finish'];
/** Avis déjà obtenu, à garder avec l'envie sans nouvel appel. */
export function toKeep(o: Opinion): Omit<Enrichment, 'advice'> {
  const cut = (t: string, n: number) => (t.length > n ? `${t.slice(0, n - 1)}…` : t);
  const points = (l: Point[]) => l.slice(0, 12).map((p) => ({ text: cut(p.text, 600), ...(p.url && p.site ? { url: p.url, site: p.site } : {}) }));
  return {
    source: cut(o.source, 300),
    read: o.read,
    about: o.about && cut(o.about, 2000),
    qualities: points(o.qualities),
    cautions: points(o.cautions),
    facts: o.facts.slice(0, 12).map((f) => ({ label: f.label, value: cut(f.value, 1000) })),
    sources: o.sources.slice(0, 12).map((s) => ({ url: s.url, site: s.site })),
    passages: o.passages.slice(0, 30).map((p) => ({ ...p, passage: cut(p.passage, 1000) })),
    absent: (o.absent ?? []).slice(0, 20),
    aside: (o.aside ?? []).slice(0, 20),
    ...(o.kept
      ? {
          fields: Object.fromEntries(Object.entries(o.kept.fields).filter(([k]) => KEPT.includes(k)).map(([k, f]) => [k, { ...f, ...(f.passage ? { passage: cut(f.passage, 1000) } : {}) }])),
          profile: o.kept.profile.slice(0, 30).map((p) => ({ ...p, passage: cut(p.passage, 1000) })),
        }
      : {}),
  };
}
export interface WebOffer {
  fields: { field: string; value: string | number; url: string; passage: string }[];
  classification: { families?: { value: string[]; proofs?: { key: string; url: string; passage: string }[] } } | null;
  offer: { axes: Record<string, { value: number; url: string; passage: string }>; category: { slug: string; name: string } | null; points: { side: 'qualite' | 'vigilance'; text: string; url: string; site: string }[] } | null;
  conflicts: { field: string; values: { value: string | number; site: string; url: string }[] }[];
  sources: { url: string; site: string }[];
  sites: { site: string; state: string }[];
  /** Type et degré que les pages disent toutes, lus sans IA : acquis même si l'IA refuse. */
  read?: { category: { slug: string; name: string; url: string; site: string } | null; abv: { value: number; url: string; site: string } | null } | null;
  message: string | null;
  /** Un appel d'IA a réellement été compté. */
  billed?: boolean;
}
export interface MarketOffer {
  amount_chf: number;
  volume_cl: number | null;
  per_70cl: number | null;
  merchant: string;
  source_url: string;
  observed_on: string;
  status: string | null;
  delivery_chf: number | null;
  /** Degré écrit par le vendeur ; absent, l'édition n'est pas attestée. */
  abv: number | null;
  comparable: boolean;
  /** Photo publiée par ce marchand, servie par l'application. */
  image?: string | null;
  /** Pourquoi ce prix ne désigne peut-être pas cette édition. */
  doubt?: string | null;
}
/** Offre retenue pour une suggestion : montant à payer, livraison comprise quand elle est connue. */
export type PricedOffer = MarketOffer & { payable_chf: number };
export interface Market {
  observations: MarketOffer[];
  range: { min: number; max: number; sources: number } | null;
  position: string | null;
  comparison: { reference: string; reference_chf: number; seen_chf: number | null; gap_chf: number | null; gap_percent: number | null; sources: number; unit: string } | null;
  message: string | null;
  searched: boolean;
}

const LABELS: Record<string, string> = {
  country: 'Pays',
  region: 'Région',
  distillery: 'Distillerie',
  age_years: 'Âge',
  age_statement: 'Âge',
  abv: 'Degré',
  cask: 'Fût',
  volume_ml: 'Format',
  description: 'Présentation',
  nose: 'Nez',
  palate: 'Bouche',
  finish: 'Finale',
};
export const fieldLabel = (k: string) => LABELS[k] ?? k;

/** Les pages lues disent-elles quelque chose de cette bouteille ? Un simple message ou un site écarté, non. */
export const foundSomething = (r: WebOffer) => r.fields.length > 0 || r.offer !== null || (r.classification?.families?.value.length ?? 0) > 0;
/** La demande a compté : dit par le serveur ; à défaut, des pages ont été envoyées à l'IA. */
export const billed = (r: WebOffer) => r.billed ?? r.sites.some((s) => s.state === 'lu');

const ASIDE: Record<string, string> = { autre: 'autre bouteille ou autre édition', refuse: 'lecture refusée par le site', illisible: 'page illisible' };

export function fromPages(name: string, r: WebOffer): { opinion: Opinion; values: { category?: string; abv?: number; volume?: number; axes: Record<string, number>; families: string[] } } {
  const value = (k: string) => r.fields.find((f) => f.field === k)?.value;
  const text = (k: string) => (value(k) === undefined ? null : String(value(k)));
  const age = value('age_years');
  const origin = [text('country'), text('region'), text('distillery')].filter(Boolean).join(', ');
  const facts = [
    ['Origine', origin],
    ['Âge', age !== undefined ? `${age} ans` : text('age_statement')],
    ['Fût', text('cask')],
    ...['nose', 'palate', 'finish'].map((k) => [fieldLabel(k), text(k)]),
  ].flatMap(([label, v]) => (label && v ? [{ label, value: v }] : []));
  const points = (side: 'qualite' | 'vigilance') => (r.offer?.points ?? []).filter((p) => p.side === side);
  const abv = Number(value('abv'));
  const judged = r.offer?.category ?? null;
  const written = r.read?.category ?? null;
  // Type jugé par l'IA et type écrit par les pages en désaccord : aucun n'est retenu, le désaccord est dit.
  const split = judged !== null && written !== null && judged.slug !== written.slug;
  const degree = value('abv') !== undefined ? (Number.isFinite(abv) ? abv : undefined) : r.conflicts.some((c) => c.field === 'abv') ? undefined : r.read?.abv?.value;
  // La page qui écrit le type ou le degré retenu compte parmi les sources.
  const plain = [degree !== undefined && value('abv') === undefined ? r.read?.abv : null, !split && judged === null ? written : null].flatMap((p) => (p ? [{ url: p.url, site: p.site }] : []));
  const volume = Number(value('volume_ml')) / 10;
  const disputed = (k: string) => r.conflicts.some((c) => c.field === k);
  const absent = [
    ['l’origine', !origin && !disputed('country')],
    ['l’âge', age === undefined && text('age_statement') === null && !disputed('age_years') && !disputed('age_statement')],
    ['le fût', text('cask') === null && !disputed('cask')],
    ['les notes de dégustation', ['nose', 'palate', 'finish'].every((k) => text(k) === null)],
  ].flatMap(([what, none]) => (none ? [String(what)] : []));
  const sources = [...r.sources, ...plain].filter((s, i, all) => all.findIndex((x) => x.url === s.url) === i);
  return {
    opinion: {
      name,
      read: true,
      auto: false,
      source: `D’après ${sources.length > 1 ? `${sources.length} sites lus` : 'un seul site lu'} aujourd’hui`,
      about: text('description'),
      qualities: points('qualite'),
      cautions: [
        ...(split ? [{ text: `Type à vérifier : ${judged.name} selon l’analyse, ${written.name} sur ${written.site}.` }] : []),
        ...points('vigilance'),
        ...r.conflicts.map((c) => ({ text: `${fieldLabel(c.field)} : les sites se contredisent (${c.values.map((v) => `${v.value}${c.field === 'abv' ? ' %' : ''} sur ${v.site}`).join(', ')}).${c.field === 'abv' ? ' Les prix d’un autre degré ne sont pas comparés, et le goût n’est repris que des pages de l’édition vendue.' : ''}` })),
      ],
      facts,
      sources,
      passages: [
        ...r.fields.map((f) => ({ label: fieldLabel(f.field), passage: f.passage, url: f.url })),
        ...Object.values(r.offer?.axes ?? {}).map((a) => ({ label: 'Profil gustatif', passage: a.passage, url: a.url })),
      ],
      absent,
      aside: r.sites.filter((s) => s.state !== 'lu').map((s) => `${s.site} (${ASIDE[s.state] ?? 'écarté'})`),
      kept: {
        fields: {
          ...(degree !== undefined && value('abv') === undefined && r.read?.abv ? { abv: { value: degree, origin: 'page' as const, url: r.read.abv.url } } : {}),
          ...Object.fromEntries(r.fields.map((f) => [f.field, { value: f.value, origin: 'page' as const, url: f.url, passage: f.passage }])),
        },
        profile: [
          ...Object.entries(r.offer?.axes ?? {}).map(([key, a]) => ({ kind: 'axes' as const, key, url: a.url, passage: a.passage })),
          ...(r.classification?.families?.proofs ?? []).map((p) => ({ kind: 'families' as const, key: p.key, url: p.url, passage: p.passage })),
        ],
      },
    },
    values: {
      category: split ? undefined : (judged ?? written)?.slug,
      abv: degree,
      volume: Number.isInteger(volume) && volume >= 3 ? volume : undefined,
      axes: Object.fromEntries(Object.entries(r.offer?.axes ?? {}).map(([k, a]) => [k, a.value])),
      families: r.classification?.families?.value ?? [],
    },
  };
}

/** Prix lu sur l'offre quand l'hôte en a saisi un autre : le sien sert, les deux sont montrés. */
export const otherPrice = (typed: number | null, origin: Form['origin']['price'], read: number | null) => (typed !== null && origin === 'saisi' && read !== null && read !== typed ? read : null);

/** Le prix, distinct du goût : une conclusion seulement face à au moins deux vendeurs, au même format. */
export function priceInterest(price: number | null, m: Market | null): string {
  if (price === null) return 'aucun prix indiqué, donc aucun avis sur le prix.';
  if (!m?.comparison) return 'pas de conclusion, faute de prix comparable.';
  if (!m.range) return 'pas de conclusion : un seul prix relevé n’est pas une fourchette.';
  if (!m.position) return 'pas de conclusion tant que le format de ce prix n’est pas connu.';
  return m.position.startsWith('sous') ? 'favorable, sous les prix relevés.' : m.position.startsWith('au-dessus') ? 'peu favorable, au-dessus des prix relevés.' : 'dans la moyenne des prix relevés.';
}
/** Titre de la recommandation : le goût d'abord ; « intéressant » seulement si le prix ne dit pas le contraire. */
export function recommendation(verdict: string, price: number | null, m: Market | 'loading' | null): string {
  if (verdict === 'Informations insuffisantes') return 'Analyse insuffisante pour conclure';
  if (verdict.startsWith('Peu d’intérêt')) return 'Peu recommandé pour votre collection';
  if (verdict !== 'Très pertinent') return verdict;
  const favorable = m !== 'loading' && priceInterest(price, m).startsWith('favorable');
  return favorable ? 'Achat intéressant' : 'Proche de vos goûts, prix à juger à part';
}
export const signed = (n: number, text: string) => `${n > 0 ? '+' : n < 0 ? '−' : ''}${text}`;
export const day = (iso: string) => new Date(`${iso.slice(0, 10)}T12:00:00`).toLocaleDateString('fr-CH');
export const delivery = (d: number | null, chf: (n: number) => string) => (d === null ? 'frais de livraison non précisés' : d === 0 ? 'livraison gratuite' : `livraison ${chf(d)} en plus`);

/** Mots d'une page de rayon : son titre ne nomme aucune bouteille précise. */
const SHELF = /\b(?:nos|tous|toutes|notre|our|all|unsere?|alle|accueil|home|boutique|shop|catalogue|gamme|range|sortiment|rayon|cat[ée]gories?|s[ée]lection|collections?|promotions?|nouveaut[ée]s|offres?|whiskys|whiskies|rhums|rums|gins|cognacs|spiritueux|bouteilles)\b/iu;
/** Titre de page assez précis pour être analysé sans demander à l'hôte de le confirmer. */
export const exploitable = (title: string): boolean => !SHELF.test(title) && (title.match(/[\p{L}\d]{2,}/gu) ?? []).length >= 2 && /\p{L}{4,}/u.test(title);

const plain = (s: string) => s.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim();
const terms = (s: string) => plain(s).split(' ').filter((w) => w.length > 1 && !['ans', 'the', 'de', 'la', 'le', 'du', 'et'].includes(w));
/** Le nom proposé contient tout ce qui est attesté, sans âge ni autre nombre différent : ce n'est pas une autre bouteille de la maison. */
export function compatible(attested: string, proposed: string): boolean {
  const [mine, theirs] = [terms(attested), terms(proposed)];
  const numbers = (l: string[]) => l.filter((w) => /^\d+$/.test(w));
  return mine.length > 0 && mine.every((w) => theirs.includes(w)) && (numbers(mine).length === 0 || numbers(theirs).every((n) => mine.includes(n)));
}
/**
 * Bouteille retenue sans question : la seule proposée avec une certitude forte et qui garde chaque mot écrit, ou la seule dont le nom dit tout ce que l'hôte a
 * écrit sans rien y changer. Sinon, il choisit.
 */
export function evident<T extends { name: string; confidence: string }>(typed: string, list: T[]): T | null {
  if (list.length === 1 && list[0]!.confidence === 'forte' && compatible(typed, list[0]!.name)) return list[0]!;
  const words = (s: string) => plain(s).split(' ').filter(Boolean).sort().join(' ');
  const exact = list.filter((c) => words(c.name) === words(typed) && c.confidence !== 'faible');
  return exact.length === 1 ? exact[0]! : null;
}
