import { HttpError, httpMessage, requestJson } from '../../shared/http';
import type { Reading } from '../collection/labels';
import type { Analysis } from './AnalysisView';
import { type Enrichment, type Kept, type Opinion, type WebOffer, compatible, evident, foundSomething, fromPages, toKeep } from './offerResult';
import type { Prices } from './PricePanel';

export interface Idea {
  id: string;
  name: string;
  criteria: { category: string | null; price_chf: number | null; price_volume_cl?: number | null; abv?: number | null; axes: Record<string, number>; families: string[] };
  analysis: Analysis;
  analysedAt: string;
  /** Ce qu'une recherche a appris, gardé et daté ; `null` : ajout simple. */
  enrichment: Partial<Enrichment> | null;
  enrichedAt: string | null;
  /** Photo personnelle de l'hôte, privée. */
  photo: string | null;
  note: string | null;
  referenceUrl: string | null;
  status: 'envie' | 'achetee' | 'abandonnee';
  bottle: { id: string; name: string; thumb: string | null } | null;
  prices: Prices;
}

export const WISHES = '/gestion/sommelier/envies';
export const base = '/gestion/api/conseils/envies';
export const STATUS: Record<Idea['status'], string> = { envie: 'Envie en cours', achetee: 'Achetée', abandonnee: 'Abandonnée' };
export const when = (iso: string) => new Date(iso).toLocaleDateString('fr-CH');

/** Le goût en quelques mots : ce que l'analyse locale établit, ou l'aveu qu'elle n'établit rien. */
export function verdict(a: Analysis): string {
  if (a.verdict === 'Informations insuffisantes') return 'Analyse à préciser';
  if (a.verdict === 'Très pertinent') return 'Dans vos goûts';
  return a.verdict.startsWith('À découvrir') ? 'À découvrir' : a.verdict;
}

const headers = () => ({ Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '' });

/** Photo personnelle, avec le détourage fait sur cet appareil s'il a réussi. Le serveur retire les métadonnées. */
export async function sendPhoto(id: string, photo: File, mask: Blob | null): Promise<Idea> {
  const body = new FormData();
  body.append('photo', photo);
  if (mask) body.append('masque', mask, 'masque.png');
  const response = await fetch(`${base}/${id}/photo`, { method: 'POST', credentials: 'same-origin', headers: headers(), body });
  const data = (await response.json().catch(() => ({}))) as Record<string, unknown>;
  if (!response.ok) throw new HttpError(response.status, null, data);
  return data.idea as Idea;
}

/** Ce que l'hôte a saisi : rien de tout cela n'est remplacé par une recherche. */
export interface Asked {
  name: string;
  category: string | null;
  link: string | null;
  abv?: number | null;
  /** Étiquette déjà lue : pas de seconde lecture. */
  label?: Kept['fields'];
}
interface Candidate {
  name: string;
  category: { slug: string } | null;
  country: string | null;
  abv: number | null;
  families: string[];
  axes: Record<string, number>;
  confidence: string;
  about?: string | null;
  qualities?: string[];
  cautions?: string[];
}
export interface Enriched {
  name: string;
  category: string | null;
  abv: number | null;
  axes: Record<string, number>;
  families: string[];
  enrichment: Omit<Enrichment, 'advice'>;
}
/** `choose` : bouteilles plausibles, déjà décrites par la réponse. En retenir une ne demande aucun nouvel appel. `left` : appels encore permis. */
export type Outcome = { left: number } & ({ done: Enriched } | { choose: Enriched[]; why: string | null } | { failed: string });

/** Lecture d'étiquettes : le nom certain, ou ceux entre lesquels l'hôte choisit. */
export function fromLabel(r: Reading): { name: string | null; choose: string[]; category: string | null; abv: number | null; label: Kept['fields'] } {
  const value = (k: string) => r.fields.find((f) => f.field === k)?.value;
  return {
    name: r.candidates.length > 0 || r.unsure ? null : ((value('name') as string | undefined) ?? null),
    choose: r.candidates,
    category: r.category,
    abv: typeof value('abv') === 'number' ? (value('abv') as number) : null,
    label: Object.fromEntries(r.fields.filter((f) => f.origin === 'etiquette').map((f) => [f.field, { value: f.value, origin: 'etiquette' as const }])),
  };
}

/**
 * Recherche d'une bouteille nommée, comme dans « Conseils d'achat » : les pages d'abord, une reconnaissance seulement si elles ne
 * disent rien. `calls` : appels d'IA encore permis pour cette envie. Rien n'est enregistré ici.
 */
export async function enrich(asked: Asked, web: boolean, calls: number): Promise<Outcome> {
  let why: string | null = null;
  const own = (o: Opinion): Opinion => ({ ...o, kept: { profile: o.kept?.profile ?? [], fields: { ...o.kept?.fields, ...asked.label } } });
  if (web && calls > 0) {
    try {
      const r = await requestJson<WebOffer>('POST', '/gestion/api/ia-directe/offre', { name: asked.name, category: asked.category, abv: asked.abv ?? null, lien: asked.link?.startsWith('https:') ? asked.link : null });
      if (foundSomething(r)) {
        const { opinion, values } = fromPages(asked.name, r);
        return { left: calls - 1, done: { name: asked.name, category: asked.category ?? values.category ?? null, abv: asked.abv ?? values.abv ?? null, axes: values.axes, families: values.families, enrichment: toKeep(own(opinion)) } };
      }
      why = r.message;
      if (r.billed !== false) calls--;
    } catch (e) {
      why = httpMessage(e, 'La recherche sur Internet n’a pas abouti.');
      calls--;
    }
  }
  if (calls <= 0) return { left: 0, failed: why ?? 'Aucune information trouvée sur cette bouteille.' };
  calls--;
  try {
    const r = await requestJson<{ source: string; candidates: Candidate[]; message: string | null }>('POST', '/gestion/api/ia-directe/identification', { name: asked.name });
    const c = evident(asked.name, r.candidates);
    const point = (text: string) => ({ text });
    const described = (c: Candidate, name: string): Enriched => ({
      name,
      category: asked.category ?? c.category?.slug ?? null,
      abv: asked.abv ?? c.abv,
      axes: c.axes,
      families: c.families,
      enrichment: toKeep(
        own({ name: c.name, read: false, auto: true, source: `${r.source} · certitude ${c.confidence}`, about: c.about ?? null, qualities: (c.qualities ?? []).map(point), cautions: (c.cautions ?? []).map(point), facts: c.country ? [{ label: 'Origine', value: c.country }] : [], sources: [], passages: [] }),
      ),
    });
    if (!c) return r.candidates.length > 0 ? { left: calls, choose: r.candidates.map((x) => described(x, x.name)), why } : { left: calls, failed: r.message ?? why ?? 'Bouteille non reconnue.' };
    // Le nom donné reste s'il est déjà complet ; sinon, le nom exact.
    return { left: calls, done: described(c, compatible(c.name, asked.name) ? asked.name : c.name) };
  } catch (e) {
    return { left: calls, failed: httpMessage(e, why ?? 'L’IA n’a pas pu reconnaître la bouteille.') };
  }
}
/** Corps de l'enregistrement d'une envie enrichie. */
export const body = (e: Enriched) => ({ name: e.name, category: e.category, abv: e.abv, axes: e.axes, families: e.families, estimated: true, enrichment: e.enrichment });
