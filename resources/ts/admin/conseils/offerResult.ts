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
}
export interface WebOffer {
  fields: { field: string; value: string | number; url: string; passage: string }[];
  classification: { families?: { value: string[]; url: string; passage: string } } | null;
  offer: { axes: Record<string, { value: number; url: string; passage: string }>; category: { slug: string; name: string } | null; points: { side: 'qualite' | 'vigilance'; text: string; url: string; site: string }[] } | null;
  conflicts: { field: string; values: { value: string | number; site: string; url: string }[] }[];
  sources: { url: string; site: string }[];
  sites: { site: string; state: string }[];
  /** Type et degré que les pages disent toutes, lus sans IA : acquis même si l'IA refuse. */
  read?: { category: { slug: string; name: string; url: string; site: string } | null; abv: { value: number; url: string; site: string } | null } | null;
  message: string | null;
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
  description: 'Présentation',
  nose: 'Nez',
  palate: 'Bouche',
  finish: 'Finale',
};
export const fieldLabel = (k: string) => LABELS[k] ?? k;

/** Les pages lues disent-elles quelque chose de cette bouteille ? Un simple message ou un site écarté, non. */
export const foundSomething = (r: WebOffer) => r.fields.length > 0 || r.offer !== null || (r.classification?.families?.value.length ?? 0) > 0;
/** Des pages ont été envoyées à l'IA : la demande a compté. */
export const billed = (r: WebOffer) => r.sites.some((s) => s.state === 'lu');

export function fromPages(name: string, r: WebOffer): { opinion: Opinion; values: { category?: string; abv?: number; axes: Record<string, number>; families: string[] } } {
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
        ...r.conflicts.map((c) => ({ text: `${fieldLabel(c.field)} : les sites se contredisent (${c.values.map((v) => `${v.value} sur ${v.site}`).join(', ')}).` })),
      ],
      facts,
      sources,
      passages: [
        ...r.fields.map((f) => ({ label: fieldLabel(f.field), passage: f.passage, url: f.url })),
        ...Object.values(r.offer?.axes ?? {}).map((a) => ({ label: 'Profil gustatif', passage: a.passage, url: a.url })),
      ],
    },
    values: {
      category: split ? undefined : (judged ?? written)?.slug,
      abv: degree,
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
