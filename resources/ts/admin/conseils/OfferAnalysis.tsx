import { CHARLES } from '../../shared/charles';
import { useRef, useState } from 'react';
import { HttpError, httpMessage, requestJson } from '../../shared/http';
import { chf } from '../../shared/money';
import { Icon } from '../../shared/Icon';
import { LiveAiNote, useLiveAi } from '../ia/live';
import { navigate } from '../router';
import type { Analysis } from './AnalysisView';
import type { Prefill } from './IdeaCard';
import { OfferResult } from './OfferResult';
import { offerUrl } from './offer';
import { EMPTY, type Field, type Form, type Origin, type Pack, bottlePrice, fill, guess, hasOwn, number, otherBottle, readItem, sameBottle, takeBack, withoutEstimate } from './offerForm';
import { type Market, type Opinion, type WebOffer, billed, compatible, evident, exploitable, foundSomething, fromPages, otherPrice, toKeep } from './offerResult';

interface Ref {
  key: string;
  label: string;
}
interface Criteria {
  name: string;
  category: string | null;
  axes: Record<string, number>;
  families: string[];
  abv: number | null;
  price_chf: number | null;
  price_volume_cl: number | null;
  estimated: boolean;
}
interface Reference {
  id: string;
  name: string;
  same: boolean;
  score: number | null;
  category: { slug: string; name: string } | null;
  abv: number | null;
  axes: Record<string, number>;
  families: string[];
}
interface Identity {
  name: string;
  category: { slug: string; name: string; origin: Origin } | null;
  abv: number | null;
  volume_cl: number | null;
  typos: { from: string; to: string; name: string }[];
  references: Reference[];
}
const LIMIT = 'Deux demandes à l’IA ont déjà servi pour cette offre : cet avis n’en fait pas d’autre. Pour une nouvelle recherche, analysez le nom seul.';

interface Item {
  name: string;
  price_chf: number | null;
  volume_cl: number | null;
  abv: number | null;
  bundle: boolean;
  /** Le même produit en plusieurs quantités : options, jamais un choix imposé. */
  packs?: Pack[];
  /** Nom sans la quantité. */
  bottle?: string;
  /** Plusieurs offres au même prix, aux conditions différentes. */
  mixed?: boolean;
}
interface Offer {
  seller: string;
  url: string;
  title: string | null;
  status: string | null;
  read_at: string;
  items: Item[];
  more: number;
  /** Présentation publique du vendeur, si la page ne parle que d'une bouteille. */
  about?: string | null;
  /** Faux : nom repris du seul titre de la page, à confirmer avant l'analyse. */
  sure?: boolean;
  image?: string | null;
}
interface Candidate {
  name: string;
  category: { slug: string; name: string } | null;
  country: string | null;
  abv: number | null;
  families: string[];
  axes: Record<string, number>;
  confidence: 'forte' | 'moyenne' | 'faible';
  about?: string | null;
  qualities?: string[];
  cautions?: string[];
}

const base = '/gestion/api/conseils';
/** Seule une adresse sûre sert au serveur ; une autre reste un simple lien de référence. */
const secure = (address: string | null) => (address?.startsWith('https:') && address.length <= 500 ? address : null);
const ORIGINS: Partial<Record<Origin, string>> = {
  nom: 'écrit dans le nom',
  maison: 'd’après vos fiches de cette maison, à confirmer',
  fiche: 'repris de votre fiche du même nom',
  offre: 'lu sur l’offre',
  capture: 'lu sur la capture, à vérifier',
  pages: 'd’après les sites lus, à vérifier',
  estime: 'estimé, à confirmer',
};

/** Suggestion reprise (décision 0087) : référence exacte, prix et format vus ; rien n'est lancé. */
const taken = (p: Prefill | null): Form => {
  if (!p) return EMPTY;
  const link = p.offer && offerUrl(p.offer.source_url) ? p.offer.source_url : null;
  const f = fill({ ...EMPTY, ...(link ? { offer: link, name: p.name } : { offer: p.name }) }, { category: p.category }, 'nom');
  return p.offer ? fill(f, { price: p.offer.amount_chf, volume: p.offer.volume_cl, abv: p.offer.abv }, 'offre') : f;
};

/**
 * « Analyser une offre » (décisions 0071 et 0074) : un nom, l'adresse d'une page publique, ou une capture. Le même geste
 * reconnaît la bouteille, la cherche sur des sites (0085, deux appels d'IA au plus), relève des prix et donne l'avis complet. Ce qui est lu, estimé ou inconnu est distingué ; tout reste modifiable, et rien d'estimé n'est présenté
 * comme vérifié. Une orthographe douteuse est proposée, jamais corrigée d'office.
 */
export function OfferAnalysis({ axes, families, categories, prefill = null }: { axes: Ref[]; families: Ref[]; categories: { slug: string; name: string }[]; prefill?: Prefill | null }) {
  const [form, setForm] = useState<Form>(() => taken(prefill));
  const [identity, setIdentity] = useState<Identity | null>(null);
  const [offer, setOffer] = useState<Offer | null>(null);
  const [linkProblem, setLinkProblem] = useState<string | null>(null);
  const [candidates, setCandidates] = useState<{ source: string; list: Candidate[]; message: string | null } | null>(null);
  const [captured, setCaptured] = useState<{ source: string; seller: string | null } | null>(null);
  // Bouteille à laquelle se rapportent les valeurs affichées, et valeurs de la précédente, reprises seulement à la demande.
  const [subject, setSubject] = useState<string | null>(null);
  const [previous, setPrevious] = useState<{ name: string; form: Form } | null>(null);
  // Résultat et critères réellement analysés, figés ensemble : toute modification du formulaire les invalide.
  const [analysis, setAnalysis] = useState<{ criteria: Criteria; result: Analysis } | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [note, setNote] = useState('');
  const [link, setLink] = useState('');
  const [saved, setSaved] = useState<string | null>(null);
  const [opinion, setOpinion] = useState<Opinion | null>(null);
  /** Ce que la recherche ou la reconnaissance n'a pas pu donner. */
  const [notice, setNotice] = useState<string | null>(null);
  const [market, setMarket] = useState<Market | 'loading' | null>(null);
  /** Prix lu sur l'offre ou la capture, montré à côté d'un prix saisi différent. */
  const [readPrice, setReadPrice] = useState<number | null>(null);
  /** Dernière bouteille cherchée sur des sites, avec son degré : un prix modifié ne relance rien, un degré précisé si. */
  const researched = useRef<{ key: string; message: string | null } | null>(null);
  /** Nom tiré d'une adresse illisible ou d'un simple titre de page : l'hôte le confirme en lançant l'analyse. */
  const [toConfirm, setToConfirm] = useState<string | null>(null);
  /** Nom pour lequel l'hôte n'a retenu aucune proposition : pas de nouvelle demande. */
  const declined = useRef<string | null>(null);
  /** Travail réellement en cours, dit tel quel. */
  const [step, setStep] = useState<string | null>(null);
  const seq = useRef(0);
  /** Demandes à l'IA déjà faites pour cette offre : deux au plus, choix et corrections compris. Un autre nom ou lien repart de zéro. */
  const spent = useRef(0);
  const CALLS = 2;
  const live = useLiveAi();
  /** Résultat affiché : le formulaire n'est plus qu'un résumé, rouvert à la demande avec toutes ses valeurs. */
  const [editing, setEditing] = useState(false);
  const folded = analysis !== null && !editing;
  const top = useRef<HTMLDivElement>(null);
  const modify = () => {
    setEditing(true);
    top.current?.scrollIntoView({ block: 'start' });
  };

  const url = offerUrl(form.offer);
  const name = (url ? form.name : form.offer).trim();

  const invalidate = () => {
    seq.current++;
    setAnalysis(null);
    setSaved(null);
    setError(null);
  };
  const edit = (next: Form) => {
    invalidate();
    setForm(next);
  };
  const typed = (k: Field, patch: Partial<Form>, empty: boolean) => {
    const origin = { ...form.origin };
    if (empty) delete origin[k];
    // Corriger un seul axe d'un profil estimé ne vérifie pas les autres.
    else if (!(k === 'profile' && origin[k] === 'estime')) origin[k] = 'saisi';
    edit({ ...form, ...patch, origin });
  };
  /** Autre nom, donc autre bouteille jusqu'à preuve du contraire : tout ce qui décrivait la précédente s'efface. */
  const rename = (patch: Partial<Form>) => {
    setOpinion(null);
    setNotice(null);
    setReadPrice(null);
    setToConfirm(null);
    setIdentity(null);
    setCandidates(null);
    setCaptured(null);
    if (patch.offer !== undefined) {
      spent.current = 0;
      setOffer(null);
      setLinkProblem(null);
    }
    const before = subject === null ? previous : { name: subject, form };
    const next = { ...otherBottle(form, subject !== null), ...patch };
    const label = (offerUrl(next.offer) ? next.name : next.offer).trim();
    if (before && before.name === label) {
      // Le même nom rétabli est la même bouteille.
      setPrevious(null);
      edit({ ...takeBack(next, before.form) });
    } else {
      setPrevious(before);
      edit(next);
    }
    setSubject(null);
  };

  const run = async (task: (mine: () => boolean) => Promise<void>, failure: string) => {
    const turn = ++seq.current;
    setBusy(true);
    setError(null);
    setAnalysis(null);
    setSaved(null);
    try {
      await task(() => turn === seq.current);
    } catch (e) {
      if (turn === seq.current) setError(httpMessage(e, failure));
    } finally {
      setBusy(false);
      setStep(null);
    }
  };

  const analyse = async (f: Form, mine: () => boolean) => {
    const address = offerUrl(f.offer);
    const price = number(f.price);
    const criteria: Criteria = {
      name: (address ? f.name : f.offer).trim(),
      category: f.category || null,
      axes: f.axes,
      families: f.families,
      abv: number(f.abv),
      price_chf: price,
      price_volume_cl: price === null ? null : number(f.volume),
      estimated: guess.includes(f.origin.profile),
    };
    setStep('Comparaison avec vos goûts et votre collection…');
    const r = await requestJson<{ analysis: Analysis }>('POST', `${base}/analyse`, criteria);
    if (!mine()) return;
    setAnalysis({ criteria, result: r.analysis });
    setEditing(false);
    setLink(address ?? '');
    // Les prix des marchands arrivent ensuite, sans IA et sans retenir l'avis.
    setMarket('loading');
    const body = { name: criteria.name, category: criteria.category, abv: known(f), price_chf: price, price_volume_cl: criteria.price_volume_cl, url: secure(address) };
    void requestJson<Market>('POST', `${base}/offre/prix`, body)
      .catch((e: unknown): Market => ({ observations: [], range: null, position: null, comparison: null, searched: false, message: httpMessage(e, 'Les prix des marchands n’ont pas pu être relevés.') }))
      .then((m) => mine() && setMarket(m));
  };
  /** Un degré deviné de mémoire n'écarte aucune page. */
  const known = (f: Form) => (f.origin.abv === 'estime' ? null : number(f.abv));

  /** Ce que dit le nom, sans IA ni site : type, degré, format, coquilles, fiches de la même maison. */
  const describe = async (f: Form, mine: () => boolean): Promise<Form> => {
    const label = (offerUrl(f.offer) ? f.name : f.offer).trim();
    setSubject(label);
    if (identity?.name === label) return f;
    const id = await requestJson<Identity>('POST', `${base}/offre/nom`, { name: label });
    if (!mine()) return f;
    setIdentity(id);
    const same = id.references.find((r) => r.same);
    let next = fill(f, { category: f.category ? null : id.category?.slug, abv: f.abv ? null : id.abv, volume: f.volume ? null : id.volume_cl }, 'nom', id.category?.origin ?? 'nom');
    if (same && !f.origin.profile) next = fill(next, { axes: same.axes, families: same.families }, 'fiche');
    setForm(next);
    return next;
  };
  const labelOf = (f: Form) => (offerUrl(f.offer) ? f.name : f.offer).trim();
  const keyOf = (label: string, f: Form) => `${label}|${known(f) ?? ''}`;
  /** Pages lues sur cette bouteille ; `null` si elles n'apprennent rien. */
  const research = async (label: string, f: Form, mine: () => boolean): Promise<{ data: WebOffer | null; plain: Form; message: string | null }> => {
    const seen = { key: keyOf(label, f), message: null as string | null };
    researched.current = seen;
    setStep('Recherche de la bouteille sur plusieurs sites…');
    try {
      const r = await requestJson<WebOffer>('POST', '/gestion/api/ia-directe/offre', { name: label, category: f.category || null, abv: known(f), volume_cl: number(f.volume), lien: secure(offerUrl(f.offer)) });
      seen.message = r.message;
      if (billed(r)) spent.current++;
      // Sans réponse exploitable de l'IA, le type et le degré que les pages disent toutes restent acquis.
      return { data: foundSomething(r) ? r : null, plain: fill(f, { category: r.read?.category?.slug, abv: r.read?.abv?.value }, 'pages'), message: r.message };
    } catch (e) {
      // Sans réponse, rien ne dit que la demande n'a pas été comptée.
      spent.current++;
      seen.message = httpMessage(e, 'La recherche sur Internet n’a pas abouti.');
      return { data: null, plain: f, message: seen.message };
    } finally {
      if (mine()) live.refresh();
    }
  };
  /** Ce que les pages disent complète la bouteille sans changer son nom ni une saisie. */
  const learn = async (label: string, r: WebOffer, auto: boolean, f: Form, mine: () => boolean) => {
    const found = fromPages(label, r);
    let next = fill(withoutEstimate(f), found.values, 'pages');
    // Le type donné par la reconnaissance reste, si les pages n'en disent rien.
    if (!next.category && f.category) next = fill(next, { category: f.category }, 'estime');
    setCandidates(null);
    setNotice(null);
    setOpinion({ ...found.opinion, auto });
    setForm(next);
    await analyse(next, mine);
  };
  /**
   * Recherche, reconnaissance puis avis, d'un seul geste. Sans IA, en cas d'échec ou de refus, l'analyse locale continue et
   * l'écran dit ce qui a manqué.
   */
  const conclude = async (f: Form, mine: () => boolean, ask = true, about: string | null = offer?.about ?? null, named = false) => {
    let full = await describe(f, mine);
    if (!mine()) return;
    const label = labelOf(full);
    /** Recherche encore possible : sites ouverts, jamais faite pour ce nom et ce degré, et deux demandes non atteintes. */
    const searchable = Boolean(live.state?.web) && researched.current?.key !== keyOf(label, full) && spent.current < CALLS;
    // Avis donné de mémoire, puis degré précisé par l'hôte : les pages peuvent maintenant être départagées.
    if (ask && live.active && searchable && opinion?.name === label && !opinion.read && full.origin.abv === 'saisi') {
      const web = await research(label, full, mine);
      if (!mine()) return;
      if (web.data) return learn(label, web.data, false, full, mine);
      setNotice(web.message);
    } else if (ask && live.active && full.origin.profile === 'saisi' && searchable && label.length >= 3 && opinion?.name !== label) {
      // Goût déjà décrit par l'hôte : il reste ; les pages apportent le reste (origine, âge, fût, format).
      const web = await research(label, full, mine);
      if (!mine()) return;
      if (web.data) return learn(label, web.data, false, full, mine);
      setNotice(web.message);
      full = web.plain;
      setForm(full);
    } else if (ask && live.active && !full.origin.profile && label.length >= 3 && declined.current !== label && opinion?.name !== label) {
      let why: string | null = live.state?.web ? (researched.current?.key === keyOf(label, full) ? researched.current.message : null) : (live.state?.web_message ?? null);
      if (searchable) {
        const web = await research(label, full, mine);
        if (!mine()) return;
        if (web.data) return learn(label, web.data, false, full, mine);
        why = web.message;
        full = web.plain;
        researched.current = { key: keyOf(label, full), message: web.message };
        setForm(full);
      }
      if (spent.current >= CALLS) {
        setNotice(LIMIT);
        return analyse(full, mine);
      }
      let r: { source: string; candidates: Candidate[]; message: string | null };
      spent.current++;
      setStep('Reconnaissance de la bouteille…');
      try {
        r = await requestJson('POST', '/gestion/api/ia-directe/identification', { name: label, about });
      } catch (e) {
        r = { source: '', candidates: [], message: httpMessage(e, 'L’IA n’a pas pu reconnaître la bouteille.') };
      }
      live.refresh();
      if (!mine()) return;
      setNotice(why);
      // L'offre nomme déjà sa bouteille : une autre édition de la même maison n'est ni adoptée, ni proposée (décision 0097).
      const list = named ? r.candidates.filter((c) => compatible(label, c.name)) : r.candidates;
      const only = evident(label, list);
      if (only) return adopt(only, r.source, true, full, mine, named);
      setCandidates(named && list.length === 0 ? null : { source: r.source, list, message: r.message });
      // Plusieurs bouteilles possibles : l'hôte choisit avant l'avis. L'offre nomme déjà la sienne : l'avis n'attend pas.
      if (list.length > 0 && !named) return;
    }
    await analyse(full, mine);
  };
  /** Bouteille reconnue : son prix reste, une estimation précédente non. Son nom exact est cherché s'il ne l'a pas encore été. */
  const adopt = async (found: Candidate, source: string, auto: boolean, f: Form, mine: () => boolean, keep = false) => {
    // Nom attesté par l'offre : il reste, la reconnaissance n'apporte que le reste.
    const c = keep ? { ...found, name: labelOf(f) } : found;
    const named = { ...withoutEstimate(f), ...(offerUrl(f.offer) ? { name: c.name } : { offer: c.name }) };
    const next = fill(named, { category: c.category?.slug, abv: c.abv, axes: c.axes, families: c.families }, 'estime');
    setCandidates(null);
    if (live.state?.web && spent.current < CALLS && researched.current?.key !== keyOf(c.name, named)) {
      const web = await research(c.name, fill(named, { category: c.category?.slug }, 'estime'), mine);
      if (!mine()) return;
      if (web.data) return learn(c.name, web.data, auto, await describe(next, mine), mine);
      setNotice(web.message);
    }
    setOpinion({
      name: c.name,
      read: false,
      auto,
      source: `${source} · certitude ${c.confidence}`,
      about: c.about ?? null,
      qualities: (c.qualities ?? []).map((text) => ({ text })),
      cautions: (c.cautions ?? []).map((text) => ({ text })),
      facts: c.country ? [{ label: 'Origine', value: c.country }] : [],
      sources: [],
      passages: [],
    });
    setForm(next);
    await conclude(next, mine, false);
  };

  const choose = (item: Item, origin: 'offre' | 'capture', from: Form, mine: () => boolean, about: string | null = null) => {
    setOpinion(null);
    setNotice(null);
    setCandidates(null);
    setReadPrice(bottlePrice(item));
    // Le même article choisi deux fois garde sa saisie ; un autre repart de zéro.
    const bottle = item.bottle ?? item.name;
    // Une autre bouteille de la même page, choisie par l'hôte, est une autre offre.
    if (origin === 'offre' && subject !== null && subject !== bottle && (offer?.items.length ?? 0) > 1) spent.current = 0;
    const kept = subject === bottle ? from : otherBottle(from, subject !== null);
    const next = readItem({ ...kept, offer: from.offer, name: bottle }, item, origin);
    setForm(next);
    return conclude(next, mine, true, about, origin === 'offre');
  };

  const submit = () =>
    run(async (mine) => {
      if (url && name === '') {
        let r: { offer: Offer | null; message?: string; guess?: string | null };
        setStep('Lecture de l’offre…');
        try {
          r = await requestJson('POST', `${base}/offre/lien`, { url });
        } catch (e) {
          r = { offer: null, message: httpMessage(e, 'Lecture impossible.') };
        }
        if (!mine()) return;
        setOffer(r.offer);
        setLinkProblem(r.offer ? null : (r.message ?? 'Lecture impossible.'));
        setPrevious(null);
        // Un titre de page précis suffit, et se corrige après coup ; celui d'un rayon ne nomme aucune bouteille.
        const first = r.offer?.items[0];
        const title = first ? (first.bottle ?? first.name) : '';
        const unsure = r.offer ? (r.offer.sure === false && !exploitable(title) ? title : null) : (r.guess ?? null);
        if (unsure) {
          setToConfirm(unsure);
          setForm({ ...form, name: unsure });
          return;
        }
        if (r.offer?.items.length === 1) await choose(r.offer.items[0]!, 'offre', form, mine, r.offer.about ?? null);
        return;
      }
      setPrevious(null);
      setToConfirm(null);
      // Titre de page confirmé tel quel : prix et format lus avec lui.
      const read = offer?.sure === false ? offer.items.find((i) => (i.bottle ?? i.name) === name) : undefined;
      if (read && subject === null) return choose(read, 'offre', form, mine, offer?.about ?? null);
      await conclude(form, mine);
    }, 'Analyse impossible.');

  const confirm = (c: Candidate) => run((mine) => adopt(c, candidates?.source ?? '', false, form, mine), 'Analyse impossible.');
  const none = () => {
    declined.current = name;
    setCandidates(null);
    void run((mine) => conclude(form, mine, false), 'Analyse impossible.');
  };

  const readCapture = (file: File) =>
    run(async (mine) => {
      const body = new FormData();
      body.append('image', file);
      const response = await fetch('/gestion/api/ia-directe/capture', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '' },
        body,
      });
      const data = (await response.json().catch(() => ({}))) as { source: string; item: Item | null; seller: string | null; message: string | null } & Record<string, unknown>;
      live.refresh();
      if (!response.ok) throw new HttpError(response.status, null, data);
      if (!mine()) return;
      if (!data.item) {
        setError(data.message ?? 'Capture illisible.');
        return;
      }
      spent.current = 0;
      setCaptured({ source: data.source, seller: data.seller });
      if (subject !== null && subject !== data.item.name) setPrevious({ name: subject, form });
      setIdentity(null);
      setCandidates(null);
      await choose(data.item, 'capture', url ? form : { ...form, offer: data.item.name }, mine);
    }, 'Lecture de la capture impossible.');

  // Conserve l'analyse affichée : mêmes critères que ceux analysés ; le serveur la refait et renvoie ce qu'il a enregistré.
  const keep = async () => {
    if (!analysis) return;
    const mine = seq.current;
    setBusy(true);
    setError(null);
    try {
      const r = await requestJson<{ idea: { name: string; analysis: Analysis } }>('POST', `${base}/envies`, { ...analysis.criteria, note: note.trim() || null, reference_url: link.trim() || null, ...(opinion?.name === analysis.criteria.name ? { enrichment: toKeep(opinion) } : {}) });
      if (mine === seq.current) {
        setAnalysis({ criteria: analysis.criteria, result: r.idea.analysis });
        setSaved(r.idea.name);
        setNote('');
        setLink('');
      }
    } catch (e) {
      setError(httpMessage(e, 'Conservation impossible.'));
    } finally {
      setBusy(false);
    }
  };

  /** La bouteille en quelques lignes : ce que disent le nom, l'offre et les pages, puis ses arômes. */
  const facts = (c: Criteria) => {
    const mine = opinion?.name === c.name ? opinion.facts : [];
    const labels = (keys: string[], of: Ref[]) => keys.map((k) => of.find((r) => r.key === k)?.label).filter(Boolean);
    return [
      { label: 'Type', value: categories.find((x) => x.slug === c.category)?.name ?? '' },
      ...mine,
      { label: 'Degré', value: c.abv === null ? '' : `${c.abv} %${form.origin.abv === 'estime' ? ' (estimé)' : ''}` },
      { label: 'Arômes', value: labels(c.families, families).join(', ') },
      { label: 'Style', value: labels(Object.keys(c.axes).filter((k) => c.axes[k]! >= 3 && !c.families.includes(k)), axes).join(', ') },
    ].filter((x) => x.value !== '');
  };
  const origin = (k: Field) => {
    const text = form.origin[k] && ORIGINS[form.origin[k]];
    return text ? <small className={guess.includes(form.origin[k]) || form.origin[k] === 'maison' ? 'origin guessed' : 'origin'}>{text}</small> : null;
  };
  const capture = live.active && (
    <label className="btn offer-capture">
      Lire une capture ou une photo
      <input
        type="file"
        className="sr-only"
        accept="image/jpeg,image/png,image/webp"
        disabled={busy}
        onChange={(e) => {
          const file = e.target.files?.[0];
          e.target.value = '';
          if (file) void readCapture(file);
        }}
      />
    </label>
  );
  /** Photo de l'offre exacte : celle de la page analysée, de la suggestion reprise, ou d'un prix comparable. */
  const picture = (shown: string) =>
    (offer?.items.length === 1 && [offer.items[0]!.name, offer.items[0]!.bottle].includes(shown) ? offer.image : null) ??
    (prefill?.name === shown ? prefill.offer?.image : null) ??
    (market && market !== 'loading' ? market.observations.find((o) => o.comparable && o.image)?.image : null) ??
    null;
  const advanced = (
        <details className="advice-more" data-testid="offre-avancee" hidden={folded}>
          <summary>Préciser la bouteille (facultatif)</summary>
          <label className="field">
            <span>Catégorie</span>
            <select value={form.category} onChange={(e) => typed('category', { category: e.target.value }, e.target.value === '')}>
              <option value="">Non précisée</option>
              {categories.map((c) => (
                <option key={c.slug} value={c.slug}>
                  {c.name}
                </option>
              ))}
            </select>
            {origin('category')}
          </label>
          <label className="field">
            <span>Degré (% vol., facultatif)</span>
            <input inputMode="decimal" value={form.abv} onChange={(e) => typed('abv', { abv: e.target.value }, e.target.value === '')} />
            {origin('abv')}
          </label>
          <label className="field">
            <span>Format de ce prix (cl, facultatif)</span>
            <input inputMode="numeric" value={form.volume} onChange={(e) => typed('volume', { volume: e.target.value }, e.target.value === '')} />
            {origin('volume')}
          </label>
          <fieldset className="advice-profile">
            <legend>Profil gustatif connu (facultatif, 0 = absent)</legend>
            {origin('profile')}
            {axes.map((a) => (
              <label key={a.key} className="field">
                <span>{a.label}</span>
                <select
                  value={form.axes[a.key] ?? ''}
                  onChange={(e) => {
                    const next = { ...form.axes };
                    if (e.target.value === '') delete next[a.key];
                    else next[a.key] = Number(e.target.value);
                    typed('profile', { axes: next }, Object.keys(next).length === 0 && form.families.length === 0);
                  }}
                >
                  <option value="">Inconnu</option>
                  {[0, 1, 2, 3, 4, 5].map((n) => (
                    <option key={n} value={n}>
                      {n}
                    </option>
                  ))}
                </select>
              </label>
            ))}
          </fieldset>
          <fieldset>
            <legend>Familles aromatiques (facultatif)</legend>
            <div className="advice-families">
              {families.map((f) => (
                <label key={f.key}>
                  <input
                    type="checkbox"
                    checked={form.families.includes(f.key)}
                    onChange={() => {
                      const next = form.families.includes(f.key) ? form.families.filter((x) => x !== f.key) : [...form.families, f.key];
                      typed('profile', { families: next }, next.length === 0 && Object.keys(form.axes).length === 0);
                    }}
                  />{' '}
                  {f.label}
                </label>
              ))}
            </div>
          </fieldset>
        </details>
  );
  const others = identity?.references.filter((r) => !r.same) ?? [];

  return (
    <div className="offer-flow" ref={top}>
      {folded ? (
        <div className="offer-card offer-asked" data-testid="offre-resume">
          <p>
            <strong>Offre analysée</strong>
            <span className="muted small">
              {[url ? new URL(url).hostname.replace(/^www\./, '') : (captured?.seller ?? null), analysis.criteria.price_chf !== null && chf(analysis.criteria.price_chf), new Date().toLocaleDateString('fr-CH')].filter(Boolean).join(' · ')}
            </span>
          </p>
          <button type="button" className="link-button" onClick={modify}>
            Modifier
          </button>
        </div>
      ) : (
        <h2 className="with-bow">
          <Icon name="bow" className="charles-bow" />
          Analyser une offre avec {CHARLES}
        </h2>
      )}
      <form
        onSubmit={(e) => {
          e.preventDefault();
          void submit();
        }}
      >
        <label className="field" hidden={folded}>
          <span>Nom de la bouteille ou lien marchand</span>
          <input value={form.offer} onChange={(e) => rename({ offer: e.target.value, name: '' })} required maxLength={500} autoCapitalize="none" autoComplete="off" />
        </label>
        {linkProblem && (
          <div className="advice-url" data-testid="offre-adresse">
            <p className="warning small" role="alert">
              {linkProblem} {toConfirm === null ? 'Saisissez' : 'Vérifiez'} le nom de la bouteille{live.active ? ', ou choisissez une capture de la page' : ''} ; l’adresse sera gardée comme lien de référence.
            </p>
          </div>
        )}
        {offer && (
          <div className="offer-read" data-testid="offre-lue">
            <p className="small">
              <strong>Lu sur {offer.seller}</strong> le {new Date(offer.read_at).toLocaleString('fr-CH', { dateStyle: 'short', timeStyle: 'short' })}
              {offer.status && ` · offre ${offer.status}`}
            </p>
            {offer.items.some((i) => i.mixed) && <p className="small">Cette page publie plusieurs offres aux conditions différentes : vérifiez-y l’état, la disponibilité et la livraison.</p>}
            {offer.items.length === 1 && (offer.items[0]!.packs?.length ?? 0) > 1 && (
              <p className="muted small" data-testid="offre-lots">
                Aussi proposé :{' '}
                {offer.items[0]!.packs!.filter((p) => p.quantity > 1).map((p, n) => (
                  <span key={p.quantity}>
                    {n > 0 && ', '}
                    {p.quantity} bouteilles
                    {p.price_chf !== null && <> à <span className="amount">{chf(p.price_chf)}</span></>}
                    {p.unit_chf !== null && <> (<span className="amount">{chf(p.unit_chf)}</span> la bouteille)</>}
                  </span>
                ))}
                . L’avis porte sur une bouteille.
              </p>
            )}
            {offer.items.length > 1 && (
              <>
                <p className="muted small">Cette offre contient plusieurs bouteilles : choisissez celle à analyser.</p>
                <ul className="plain-list">
                  {offer.items.map((i, n) => (
                    <li key={`${i.name}-${n}`}>
                      <button type="button" className="btn" aria-pressed={form.name === (i.bottle ?? i.name)} disabled={busy} onClick={() => void run((mine) => choose(i, 'offre', form, mine), 'Analyse impossible.')}>
                        {i.name}
                        {i.price_chf !== null && <> · <span className="amount">{chf(i.price_chf)}</span></>}
                      </button>
                    </li>
                  ))}
                </ul>
                {offer.more > 0 && <p className="muted small">{offer.more} autre(s) non affichée(s).</p>}
              </>
            )}
          </div>
        )}
        {prefill && !identity && !analysis && (
          <p className="notice small" role="note" data-testid="offre-reprise">
            Suggestion reprise : vérifiez, puis touchez « Analyser ».
          </p>
        )}
        {url && (linkProblem || offer || prefill) && (
          <label className="field" hidden={folded}>
            <span>Nom de la bouteille</span>
            <input value={form.name} onChange={(e) => rename({ name: e.target.value })} required maxLength={200} />
          </label>
        )}
        {captured && (
          <p className="muted small" role="note">
            {captured.source}
            {captured.seller && ` · vendeur : ${captured.seller}`}
          </p>
        )}
        {toConfirm !== null && toConfirm === form.name && (
          <p className="notice small" role="status" data-testid="offre-a-confirmer">
            Nom {offer ? 'repris du titre de la page' : 'écrit dans l’adresse'}, à vérifier : corrigez-le si besoin, puis touchez « Analyser ».
          </p>
        )}
        {previous && hasOwn(previous.form) && (
          <p className="muted small" data-testid="offre-precedente">
            Prix et précisions de « {previous.name} » retirés.{' '}
            <button type="button" className="btn-link" disabled={busy} onClick={() => (edit(takeBack(form, previous.form)), setPrevious(null))}>
              C’est la même bouteille : les reprendre
            </button>
          </p>
        )}
        {!folded && capture}
        <label className="field" hidden={folded}>
          <span>Prix proposé (CHF, facultatif)</span>
          <input inputMode="decimal" placeholder="Automatique si disponible" value={form.price} onChange={(e) => typed('price', { price: e.target.value }, e.target.value === '')} />
          {origin('price')}
        </label>
        {form.lot && (
          <p className="warning small" role="note" data-testid="offre-lot">
            Cette offre semble être un lot{form.lot.price !== null && <> à <span className="amount">{chf(form.lot.price)}</span></>}{form.lot.quantity !== undefined && form.lot.quantity > 1 && ` pour ${form.lot.quantity} bouteilles`}.{' '}
            {form.lot.used && form.origin.price === 'offre' ? <>L’avis porte sur une bouteille, à <span className="amount">{chf(form.lot.unit!)}</span>.</> : 'Ce montant n’est pas utilisé : indiquez le prix d’une seule bouteille pour l’analyser.'}
            {form.lot.unit != null && !(form.lot.used && form.origin.price === 'offre') && (
              <>
                {' '}
                <button type="button" className="btn-link" disabled={busy} onClick={() => void run(async (mine) => {
                  const next: Form = { ...form, price: String(form.lot!.unit), origin: { ...form.origin, price: 'offre' } };
                  setForm(next);
                  await analyse(next, mine);
                }, 'Analyse impossible.')}>
                  Comparer à <span className="amount">{chf(form.lot.unit)}</span> par bouteille
                </button>
              </>
            )}
          </p>
        )}
        {advanced}
        <div className="offer-actions" hidden={folded}>
          <button className="btn btn-primary" type="submit" disabled={busy || (name === '' && !(url && !linkProblem && !offer))}>
            Analyser
          </button>
          {live.active && <p className="muted small">{live.state?.web ? 'Un seul geste : recherche de la bouteille, avis et prix. Deux appels d’IA au plus.' : 'L’IA est demandée une fois au plus, à ce geste.'}</p>}
        </div>

        {identity && (
          <div className="offer-identity" data-testid="offre-identite">
            {identity.typos.map((t) => (
              <p key={t.from} className="small">
                « {t.from} » : vouliez-vous dire « {t.to} » ?{' '}
                <button type="button" className="btn-link" disabled={busy} onClick={() => void run(async (mine) => {
                  const next = { ...sameBottle(form), ...(url ? { name: t.name } : { offer: t.name }) };
                  setForm(next);
                  setCandidates(null);
                  await conclude(next, mine);
                }, 'Analyse impossible.')}>
                  Utiliser « {t.to} »
                </button>
              </p>
            ))}
            <LiveAiNote state={live.state} />
            {candidates && (
              <div data-testid="offre-candidats">
                {candidates.message ? (
                  <p className="muted small">{candidates.message}</p>
                ) : (
                  <>
                    <p className="muted small">{candidates.source}. Est-ce l’une de ces bouteilles ?</p>
                    <ul className="plain-list">
                      {candidates.list.map((c) => (
                        <li key={c.name}>
                          <strong>{c.name}</strong>
                          <span className="muted small">
                            {' '}
                            {[c.category?.name, c.country, c.abv !== null && `${c.abv} %`, `certitude ${c.confidence}`].filter(Boolean).join(' · ')}
                          </span>{' '}
                          <button type="button" className="btn" disabled={busy} aria-label={`C’est ${c.name}`} onClick={() => void confirm(c)}>
                            C’est celle-ci
                          </button>
                        </li>
                      ))}
                    </ul>
                    <button type="button" className="btn-link" onClick={none}>
                      Aucune de celles-ci
                    </button>
                  </>
                )}
              </div>
            )}
            {others.length > 0 && (
              <details>
                <summary>De la même maison dans vos fiches ({others.length})</summary>
                <ul className="plain-list">
                  {others.map((r) => (
                    <li key={r.id}>
                      <a href={`/gestion/collection?fiche=${r.id}`}>{r.name}</a>
                      {r.score !== null && <span className="muted"> · {r.score}/100</span>}{' '}
                      {Object.keys(r.axes).length > 0 && (
                        <button type="button" className="btn-link" disabled={busy} onClick={() => void run(async (mine) => {
                          const next = fill({ ...form, origin: { ...form.origin, profile: undefined } }, { category: form.category ? null : r.category?.slug, axes: r.axes, families: r.families }, 'estime');
                          setForm(next);
                          await analyse(next, mine);
                        }, 'Analyse impossible.')}>
                          Partir de son profil (estimation)
                        </button>
                      )}
                    </li>
                  ))}
                </ul>
              </details>
            )}
          </div>
        )}

      </form>
      {busy && (
        <p className="muted small" role="status" data-testid="offre-etape">
          {step ?? 'Un instant…'}
        </p>
      )}
      {error && <p role="alert">{error}</p>}
      {analysis && (
        <OfferResult
          analysis={analysis.result}
          opinion={opinion?.name === analysis.result.name ? opinion : null}
          notice={notice}
          facts={facts(analysis.criteria)}
          price={analysis.criteria.price_chf}
          volume={analysis.criteria.price_volume_cl}
          picture={picture(analysis.result.name)}
          otherPrice={otherPrice(analysis.criteria.price_chf, form.origin.price, readPrice)}
          market={market}
          busy={busy}
          onEdit={modify}
          onStandardFormat={() => {
            const next: Form = { ...form, volume: '70', origin: { ...form.origin, volume: 'saisi' } };
            setForm(next);
            void run((mine) => analyse(next, mine), 'Analyse impossible.');
          }}
        >
          <details className="offer-card advice-more">
            <summary>Note et lien de référence</summary>
            <label className="field">
              <span>Note pour la liste d’envies (facultatif)</span>
              <input value={note} maxLength={2000} onChange={(e) => setNote(e.target.value)} />
            </label>
            <label className="field">
              <span>Lien de référence (facultatif)</span>
              <input type="url" inputMode="url" value={link} maxLength={500} placeholder="https://" onChange={(e) => setLink(e.target.value)} />
            </label>
          </details>
          <div className="advice-keep">
            <button type="button" className="btn btn-primary fiche-wide" disabled={busy || saved !== null} onClick={() => void keep()}>
              {saved !== null ? 'Gardée dans ma liste d’envies' : 'Garder dans ma liste d’envies'}
            </button>
          </div>
        </OfferResult>
      )}
      {saved !== null && (
        <p className="muted small">
          <a href="/gestion/sommelier/envies" onClick={(e) => (e.preventDefault(), navigate('/gestion/sommelier/envies'))}>
            Voir ma liste d’envies
          </a>
        </p>
      )}
    </div>
  );
}
