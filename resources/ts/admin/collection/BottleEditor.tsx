import { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { HttpError } from '../../shared/http';
import { LiveAiNote, useLiveAi } from '../ia/live';
import { PhotoBatch } from '../ia/PhotoBatch';
import { FicheQuality } from '../qualite/FicheQuality';
import { ActionMenu, type MenuAction } from './ActionMenu';
import { ClassificationPanel } from './ClassificationPanel';
import { NotionProposal } from './NotionProposal';
import { CHARLES } from '../../shared/charles';
import { LabelAssist, ShotCard, type Stage } from './LabelAssist';
import { asked as askedFor, choices, complete, confirmed, extras, origins, prefill, type Origin, type Proposal, proofs, sameBottle, searchPages, sources, withdraw, withdrawWeb, type Asked, type Filled, type Reading, type SearchOptions } from './labels';
import { ageConflicts, EXPLICIT, type Identity, type Provenance, withAge, withCode, withCountry, withStatement } from './identity';
import type { Preview } from '../detourage/preview';
import { api, explain, uploadBackLabel, uploadCutout, uploadPhoto, type AdminBottle, type BottleForm, type CertaintyLevel, type Duplicates, type Meta, type SourceInput } from './api';
import { PhotoTools } from './PhotoTools';
import { applyProductPhoto, ProductPhotoChoice, type PhotoOffer } from './ProductPhotoChoice';

const CERTAINTY: Record<CertaintyLevel, string> = {
  unknown: 'Inconnue',
  estimated: 'Estimée',
  sourced: 'Sourcée',
  verified_by_owner: 'Vérifiée par moi',
};
const SOURCE_TYPES: Record<string, string> = {
  official: 'Officielle',
  specialist: 'Spécialisée',
  merchant: 'Marchand',
  database: 'Base de données',
  label: 'Étiquette',
  owner: 'Moi',
  other: 'Autre',
};

export function emptyForm(category = 'whisky'): BottleForm {
  return {
    category,
    subcategory: null,
    name: '',
    brand: null,
    expression: null,
    producer: null,
    distillery: null,
    bottler: null,
    bottler_type: null,
    country: null,
    country_code: null,
    region: null,
    abv: null,
    age_years: null,
    age_statement: null,
    vintage: null,
    bottled_year: null,
    edition: null,
    batch: null,
    cask: null,
    volume_ml: 700,
    character: null,
    description: null,
    nose: null,
    palate: null,
    finish: null,
    story_title: null,
    story_text: null,
    story_validated: false,
    story_revalidated: false,
    // Lot 8a (accord de Lionel du 27.12) : à la création seulement, visible sur la carte par défaut, après un
    // enregistrement réussi (photo comprise). Une fiche existante garde toujours sa valeur.
    published: true,
    type_details: {},
    families: [],
    tags: [],
    axes: {},
    sources: [],
  };
}

interface Props {
  id: string | null;
  meta: Meta;
  /** Référentiel complété depuis le formulaire (notion proposée par Charles, validée par l'hôte). */
  onMeta: (meta: Meta) => void;
  onClose: (changed: boolean) => void;
  onSaved: (name: string, id: string, note?: string, detoured?: boolean) => void;
  /** Détourage local terminé par la Collection une fois la photo enregistrée ; `direct` : appliqué sans validation (ajout). */
  onCutout?: (bottle: AdminBottle, direct: boolean) => void;
}

const AUTO_CUTOUT = 'et.gestion.detourage-auto';

type TextKey = { [K in keyof BottleForm]: BottleForm[K] extends string | null ? K : never }[keyof BottleForm];
type NumKey = { [K in keyof BottleForm]: BottleForm[K] extends number | null ? K : never }[keyof BottleForm];

const splitTags = (text: string) => text.split(',').map((t) => t.trim()).filter(Boolean);
/** Fiche avec les mots-clés tels qu'ils sont saisis maintenant. */
const withTags = (form: BottleForm, tagText: string): BottleForm => ({ ...form, tags: splitTags(tagText) });

class PhotoFailed extends Error {
  constructor(
    message: string,
    readonly held: boolean,
    readonly replacing: boolean,
  ) {
    super(message);
  }
}

/** Provenance d'une valeur, dite en deux mots dans le résumé d'identité. */
const READ_FROM: Record<Origin, string> = { etiquette: 'Étiquette, à vérifier', page: 'Source lue', deduit: 'Estimé' };

/** Saisie manuelle complète, sans IA : photo d'abord, essentiel visible, le reste replié. */
export function BottleEditor({ id, meta, onMeta, onClose, onSaved, onCutout }: Props) {
  // Contrôle qualité de la bouteille tout juste enregistrée par « ajouter la suivante » (lot 5d).
  const [previous, setPrevious] = useState<{ id: string; name: string; at: number } | null>(null);
  // Mandat ergonomie du 27.12 : deux parcours simples, une bouteille ou une série (même formulaire).
  const [series, setSeries] = useState(false);
  const [added, setAdded] = useState(0);
  // Ajout guidé (décision 0088) : photo, recherche, fiche. Décidé une fois, au premier état connu de l'IA ; sans elle, saisie directe.
  const live = useLiveAi();
  const [guided, setGuided] = useState<boolean | null>(id ? false : null);
  if (guided === null && live.state !== null) setGuided(live.active);
  const [stage, setStage] = useState<Stage>(id ? 'fiche' : 'photo');
  const [manual, setManual] = useState(false);
  const steps = guided !== false && !manual;
  const sheet = !steps || stage === 'fiche';
  const ready = steps && stage === 'fiche';
  const [form, setForm] = useState<BottleForm | null>(id ? null : emptyForm(meta.categories[0]?.key));
  const [photo, setPhoto] = useState<File | null>(null);
  const [proposal, setProposal] = useState<Proposal | null>(null);
  // Aperçu local de la photo choisie (rien n'est envoyé avant l'enregistrement).
  const photoUrl = useMemo(() => (photo ? URL.createObjectURL(photo) : null), [photo]);
  useEffect(() => () => void (photoUrl && URL.revokeObjectURL(photoUrl)), [photoUrl]);
  // Choix mémorisé sur cet appareil (le modèle de 44 Mo n'est téléchargé qu'à la première utilisation).
  const [autoCutout, setAutoCutout] = useState(() => {
    try {
      // À l'ajout, détourée d'office sauf refus sur cet appareil (décision 0084) ; sur une fiche existante, à la demande.
      const choice = localStorage.getItem(AUTO_CUTOUT);
      return id ? choice === '1' : choice !== '0';
    } catch {
      return !id;
    }
  });
  const chooseAutoCutout = (on: boolean) => {
    setAutoCutout(on);
    try {
      localStorage.setItem(AUTO_CUTOUT, on ? '1' : '0');
    } catch {
      // Stockage indisponible : le choix vaut pour cette saisie seulement.
    }
  };
  // Détourage fait avant l'enregistrement (décision 0084) : montré à la place de la photo et enregistré avec la fiche.
  const [cut, setCut] = useState<{ for: string; url: string | null; failed: boolean; why?: string; frame?: Omit<Preview, 'blob'> } | null>(null);
  useEffect(() => {
    if (id || !photo || !photoUrl || !autoCutout) return;
    let alive = true;
    let made: string | null = null;
    import('../detourage/preview')
      .then(({ previewCutout }) => previewCutout(photo, photoUrl))
      .then(({ blob, ...frame }) => {
        if (!alive) return;
        made = URL.createObjectURL(blob);
        setCut({ for: photoUrl, url: made, failed: false, frame });
      })
      .catch((e: unknown) => alive && setCut({ for: photoUrl, url: null, failed: true, why: e instanceof Error && e.name === 'Doubtful' ? e.message : undefined }));
    return () => {
      alive = false;
      if (made) URL.revokeObjectURL(made);
    };
  }, [id, photo, photoUrl, autoCutout]);
  // Contre-étiquette gardée comme preuve, et photo de la même édition publiée par une page lue (décision 0105).
  const [back, setBack] = useState<File | null>(null);
  const [offers, setOffers] = useState<PhotoOffer[]>([]);
  const [theirs, setTheirs] = useState<boolean | null>(null);
  const preview = cut && cut.for === photoUrl && autoCutout ? cut : null;
  // Lecture des photos par l'IA (décision 0078) : valeurs posées, page lue, champs à valeur initiale déjà choisis par l'hôte.
  const [filled, setFilled] = useState<Filled>({});
  const [tagText, setTagText] = useState('');
  const [page, setPage] = useState<string | null>(null);
  // Fiche existante : sa catégorie et sa contenance sont déjà les siennes, jamais une valeur de départ à remplacer.
  const [chosen, setChosen] = useState({ category: id !== null, volume: id !== null });
  // Type reconnu sur les photos : sans lui, ni choix de l'hôte, ni page qui le dit, celui du formulaire n'est qu'une valeur de départ.
  const [typeRead, setTypeRead] = useState(false);
  // Catégorie d'avant la lecture, rendue si la photo change.
  const [priorCategory, setPriorCategory] = useState<string | null>(null);
  // Bouteille cherchée sur Internet (décision 0079), tant que la fiche la décrit encore.
  const [searched, setSearched] = useState<Asked | null>(null);
  // Une analyse dure plusieurs secondes : elle complète la saisie telle qu'elle est à sa réponse, pas à son départ.
  // La recherche sur Internet (décision 0079), qui la suit, part de cet état aussi.
  const latest = useRef({ form, filled, chosen, tagText, typeRead });
  // Avec l'affichage, pas après : une réponse arrivée entre les deux serait remplacée par l'état d'avant.
  useLayoutEffect(() => {
    latest.current = { form, filled, chosen, tagText, typeRead };
  }, [form, filled, chosen, tagText, typeRead]);
  // Provenance des champs d'identification : déduits (suivent leur source) ou explicites (jamais remplacés).
  const [provenance, setProvenance] = useState<Provenance>(EXPLICIT);
  const [duplicates, setDuplicates] = useState<Duplicates | null>(null);
  const [mustConfirm, setMustConfirm] = useState(false);
  // Mode d'enregistrement demandé (suite de série, brouillon) : conservé jusqu'à la confirmation d'un doublon.
  const [pending, setPending] = useState<{ next: boolean; asDraft: boolean }>({ next: false, asDraft: false });
  useEffect(() => {
    if (mustConfirm) document.querySelector('[data-testid="duplicates"]')?.scrollIntoView({ block: 'center' });
  }, [mustConfirm]);
  const [errors, setErrors] = useState<string[]>([]);
  const [busy, setBusy] = useState(false);
  const [changed, setChanged] = useState(false);
  // Fiche déjà créée lors d'une tentative précédente (photo en échec) : les essais suivants la mettent à jour.
  const [createdId, setCreatedId] = useState<string | null>(null);
  // Fiche déjà sur la carte à l'ouverture : un remplacement de photo ne la retire jamais de la carte.
  const [loadedPublished, setLoadedPublished] = useState(false);
  // Fiche existante telle qu'enregistrée : outils photo et classement (mandat du 28.12) agissent dessus tout de suite.
  const [stored, setStored] = useState<AdminBottle | null>(null);
  const [toolBusy, setToolBusy] = useState(false);
  // Classement en cours d'application, ou appliqué sans relecture : enregistrer renverrait l'ancien classement.
  const [classif, setClassif] = useState<'synced' | 'pending' | 'stale'>('synced');
  const [toolError, setToolError] = useState<string | null>(null);
  const [loadedStory, setLoadedStory] = useState<{ title: string | null; text: string | null } | null>(null);
  // Mandat ergonomie du 27.12 : quitter une saisie non enregistrée demande confirmation.
  const snap = (f: BottleForm | null, tags: string) => JSON.stringify([f, tags]);
  const [baseline, setBaseline] = useState<string | null>(() => (id ? null : snap(form, '')));
  const [confirmLeave, setConfirmLeave] = useState(false);
  const dirty = form !== null && baseline !== null && (photo !== null || snap(form, tagText) !== baseline);
  const requestClose = () => (dirty ? setConfirmLeave(true) : onClose(changed));
  useEffect(() => {
    if (!dirty) return;
    const warn = (e: BeforeUnloadEvent) => e.preventDefault();
    window.addEventListener('beforeunload', warn);
    return () => window.removeEventListener('beforeunload', warn);
  }, [dirty]);

  useEffect(() => {
    if (!id) return;
    let cancelled = false;
    api
      .get(id)
      .then((d) => {
        if (cancelled) return;
        setStored(d.bottle);
        const loadedForm = { ...emptyForm(), ...d.bottle.form, sources: d.bottle.form.sources ?? [] };
        setForm(loadedForm);
        setTagText(d.bottle.form.tags.join(', '));
        setBaseline(snap(loadedForm, d.bottle.form.tags.join(', ')));
        setLoadedPublished(d.bottle.form.published);
        setLoadedStory({ title: d.bottle.form.story_title, text: d.bottle.form.story_text });
      })
      .catch((e: unknown) => !cancelled && setErrors([explain(e)]));
    return () => {
      cancelled = true;
    };
  }, [id]);

  const subcategories = useMemo(() => meta.categories.filter((c) => c.parent === form?.category), [meta.categories, form?.category]);
  const typeFields = form ? (meta.typeFields[form.category] ?? {}) : {};

  if (!form) return null;

  // Nom, degré ou autre repère changé depuis la recherche : ce qu'elle avait apporté parlait peut-être d'une autre édition.
  if (searched && !sameBottle(searched, form, filled)) {
    const back = withdrawWeb(withTags(form, tagText), filled);
    setForm(back.form);
    setTagText(back.form.tags.join(', '));
    setFilled(back.filled);
    setSearched(null);
    setOffers([]);
    setTheirs(null);
  }

  const set = <K extends keyof BottleForm>(key: K, value: BottleForm[K]) => setForm((f) => (f ? { ...f, [key]: value } : f));
  const identity = (step: (i: Identity, p: Provenance) => { identity: Identity; provenance: Provenance }) => {
    const r = step(form, provenance);
    setForm((f) => (f ? { ...f, ...r.identity } : f));
    setProvenance(r.provenance);
  };
  const searchWeb = async (still: () => boolean, options: SearchOptions = {}) => {
    const start = latest.current;
    if (!start.form) throw new Error('Fiche fermée.');
    const typed = (at: typeof start) => at.chosen.category || at.typeRead || at.filled.category !== undefined;
    const asked = askedFor(start.form, start.filled, start.chosen.volume, typed(start));
    const found = await searchPages(asked, options);
    const now = latest.current;
    // Photo, nom ou repère d'édition changé pendant la recherche : le résultat parle peut-être d'une autre bouteille.
    if (!now.form || !still() || !sameBottle(asked, now.form, now.filled)) return { ...found, fields: [], story: null, classification: null, sources: [], conflicts: [], message: 'La bouteille a changé pendant la recherche : relancez-la.' };
    const r = complete(withTags(now.form, now.tagText), now.filled, found, now.chosen.volume, options.disputed, !typed(now));
    // La seconde recherche part aussitôt après, avant que l'écran soit redessiné.
    const tags = r.form.tags.join(', ');
    latest.current = { ...now, form: r.form, filled: r.filled, tagText: tags };
    setForm(r.form);
    setTagText(tags);
    setFilled(r.filled);
    setSearched(asked);
    // Une relance ajoute ses photos ; la plus sûre reste devant.
    setOffers((o) => [...(options.only ? o : []), ...(found.photos ?? [])].sort((a, b) => Number(b.sure) - Number(a.sure) || a.unsure.length - b.unsure.length));
    return { ...found, conflicts: [...(found.conflicts ?? []), ...r.conflicts], after: r.form, more: extras(r.form, r.filled, now.chosen.volume) };
  };
  const forgetReading = () => {
    setOffers([]);
    setTheirs(null);
    if (!form || (Object.keys(filled).length === 0 && priorCategory === null)) return;
    const back = withdraw(withTags(form, tagText), filled);
    setTagText(back.tags.join(', '));
    setForm(priorCategory !== null && !chosen.category && priorCategory !== back.category ? { ...back, category: priorCategory, subcategory: null, type_details: {} } : back);
    setFilled({});
    setTypeRead(false);
    setSearched(null);
    setPage(null);
    setProposal(null);
    setPriorCategory(null);
    setDuplicates(null);
  };
  const applyReading = (reading: Reading) => {
    const now = latest.current;
    if (!now.form) return [];
    const r = prefill(withTags(now.form, now.tagText), now.filled, reading, { category: !now.chosen.category, volume: !now.chosen.volume });
    // La recherche part aussitôt après, avant que l'écran soit redessiné.
    const tags = r.form.tags.join(', ');
    const typeRead = reading.category !== null;
    latest.current = { ...now, form: r.form, filled: r.filled, tagText: tags, typeRead };
    setTypeRead(typeRead);
    setForm(r.form);
    setTagText(tags);
    setFilled(r.filled);
    setSearched(null);
    setPage(reading.page?.url ?? null);
    setProposal(now.chosen.category ? null : (reading.proposal ?? null));
    setPriorCategory((c) => c ?? now.form?.category ?? null);
    void checkDuplicates(r.form);
    return r.kept;
  };
  const setCountry = (country: string | null) => identity((i, p) => withCountry(i, p, country));
  const setCode = (code: string | null) => identity((i, p) => withCode(i, p, code));
  const setAge = (age: number | null) => identity((i, p) => withAge(i, p, age));
  const setStatement = (statement: string | null) => identity((i, p) => withStatement(i, p, statement));
  const ageConflict = ageConflicts(form.age_years, form.age_statement);
  const text = (key: TextKey, label: string, opts: { max?: number; area?: boolean; required?: boolean } = {}) => (
    <div className="field">
      <label htmlFor={`f-${key}`}>
        {label}
        {opts.required && ' *'}
      </label>
      {opts.area ? (
        <textarea id={`f-${key}`} rows={3} maxLength={opts.max} value={form[key] ?? ''} onChange={(e) => set(key, e.target.value || null)} />
      ) : (
        <input
          id={`f-${key}`}
          maxLength={opts.max}
          required={opts.required}
          value={form[key] ?? ''}
          onChange={(e) => set(key, e.target.value || null)}
          onBlur={key === 'name' || key === 'brand' ? () => void checkDuplicates() : undefined}
        />
      )}
    </div>
  );
  const num = (key: NumKey, label: string, attrs: { min?: number; max?: number; step?: number } = {}) => (
    <div className="field">
      <label htmlFor={`f-${key}`}>{label}</label>
      <input
        id={`f-${key}`}
        type="number"
        inputMode="decimal"
        {...attrs}
        value={form[key] ?? ''}
        onChange={(e) => {
          if (key === 'volume_ml') setChosen((c) => ({ ...c, volume: true }));
          set(key, e.target.value === '' ? null : Number(e.target.value));
        }}
      />
    </div>
  );

  /** Geste immédiat sur la fiche enregistrée (photo, classement) : la saisie en cours n'est jamais perdue. */
  const runTool = async (fn: () => Promise<{ bottle: AdminBottle } | AdminBottle>) => {
    setToolError(null);
    setToolBusy(true);
    try {
      const r = await fn();
      setStored('bottle' in r ? r.bottle : r);
      setChanged(true);
      return true;
    } catch (e) {
      setToolError(explain(e));
      return false;
    } finally {
      setToolBusy(false);
    }
  };

  /** Classement appliqué par le serveur : repris dans la saisie, sinon « Enregistrer » l'effacerait. */
  const classificationApplied = async () => {
    if (!id || !stored) return;
    setClassif('pending');
    const before = stored.form;
    let after: BottleForm | null = null;
    if (!(await runTool(async () => {
      const r = await api.get(id);
      after = r.bottle.form;
      return r;
    }))) return setClassif('stale');
    const next = after as BottleForm | null;
    if (!next) return setClassif('stale');
    const merge = (f: BottleForm): BottleForm => ({
      ...f,
      ...(next.category !== before.category ? { category: next.category } : {}),
      ...(next.subcategory !== before.subcategory ? { subcategory: next.subcategory } : {}),
    });
    const added = next.tags.filter((t) => !before.tags.includes(t));
    const withTags = (text: string) => {
      const list = text.split(',').map((t) => t.trim()).filter(Boolean);
      return [...list, ...added.filter((t) => !list.includes(t))].join(', ');
    };
    setForm((f) => (f ? merge(f) : f));
    setTagText(withTags);
    setBaseline((b) => {
      if (b === null) return b;
      const [f, tags] = JSON.parse(b) as [BottleForm, string];
      return snap(merge(f), withTags(tags));
    });
    setClassif('synced');
  };

  async function checkDuplicates(of = form) {
    if (!of || !of.name.trim()) return;
    try {
      const d = await api.duplicates({ ...of, except: id ?? undefined });
      setDuplicates(d.same.length || d.possible.length || d.similar.length ? d : null);
    } catch {
      // Contrôle indicatif : la vérification définitive a lieu à l'enregistrement.
    }
  }

  const shownNow = stored?.photos.find((p) => p.kind === 'harmonized' && p.variant === 'thumb' && p.primary);
  // Détourage manqué : à l'ajout, d'après l'aperçu ; sur une fiche existante, si la photo montrée n'est pas détourée.
  const cutFailed = photo ? Boolean(preview?.failed) : shownNow?.processing === 'none';
  const offer = offers[0] ?? null;
  // D'elle-même seulement si tout concorde, si l'usage est permis et si le détourage a échoué ; sinon, sur confirmation.
  const borrowing = offer !== null && (theirs ?? (offer.sure && cutFailed));

  async function save(next: boolean, confirmDuplicate = false, asDraft = false) {
    if (!form || classif !== 'synced') return;
    setConfirmLeave(false);
    setPending({ next, asDraft });
    setBusy(true);
    setErrors([]);
    let note: string | undefined;
    let detoured = false;
    try {
      // « Garder en brouillon » : la fiche est enregistrée hors carte, retrouvable dans la Collection.
      const typed = withTags(form, tagText);
      const payload = { ...typed, published: asDraft ? false : form.published, ...(Object.keys(filled).length === 0 ? {} : { ai_origins: origins(typed, filled), ai_page: page, ai_sources: sources(typed, filled), ai_proofs: proofs(typed, filled), ai_choices: choices(typed, filled), ai_certain: confirmed(typed, filled) }) };
      const target = id ?? createdId;
      // Avec une photo, une fiche pas encore publiée le reste tant que la photo n'est pas enregistrée :
      // un échec d'envoi ne publie jamais une fiche incomplète. Une fiche déjà publiée reste publiée,
      // avec son ancienne photo (le serveur ne la remplace qu'une fois la nouvelle enregistrée).
      const replacing = id !== null && loadedPublished;
      const holdPublication = photo !== null && payload.published && !replacing;
      let { bottle } = await api.save(target, holdPublication ? { ...payload, published: false } : payload, confirmDuplicate || (!id && createdId !== null));
      if (!id) setCreatedId(bottle.id);
      if (photo) {
        try {
          bottle = await uploadPhoto(bottle.id, photo);
        } catch (e) {
          setChanged(true);
          throw new PhotoFailed(explain(e), holdPublication, replacing);
        }
        if (!id && preview?.url) {
          const original = bottle.photos.find((p) => p.kind === 'original');
          try {
            if (!original?.width || !original.height) throw new Error('Photo originale illisible.');
            const { computeMask, CUTOUT_MODEL } = await import('../detourage/cutout');
            const { assertBottle } = await import('../detourage/preview');
            const made = await computeMask(original.url, original.width, original.height);
            assertBottle(made, preview.frame);
            const { mask, sha256 } = made;
            bottle = await uploadCutout(bottle.id, mask, original.id, sha256, CUTOUT_MODEL);
            const ready = bottle.photos.find((p) => p.needsReview && p.cutout);
            if (!ready?.cutout) throw new Error('Détourage introuvable.');
            ({ bottle } = await api.approveCutout(bottle.id, ready.cutout.source));
            detoured = true;
          } catch (e) {
            // La photo d'origine reste la photo de la fiche ; le détourage se reprend dans « Modifier ».
            note = `Le détourage n’a pas abouti${e instanceof Error && e.name === 'Doubtful' ? ` (${e.message})` : ''} : la photo d’origine est utilisée, à reprendre dans « Modifier ».`;
          }
        }
        if (holdPublication) ({ bottle } = await api.save(bottle.id, payload, true));
        if (autoCutout && !preview && !borrowing && onCutout) onCutout(bottle, !id);
      }
      if (back) {
        try {
          bottle = await uploadBackLabel(bottle.id, back);
        } catch {
          note = [note, 'La contre-étiquette n’a pas pu être gardée.'].filter(Boolean).join(' ');
        }
      }
      if (borrowing && offer) {
        try {
          bottle = await applyProductPhoto(bottle.id, offer);
          note = `Photo de ${offer.site} utilisée ; la vôtre est gardée, en privé.`;
          detoured = true;
        } catch (e) {
          const why = e instanceof Error && e.name === 'Doubtful' ? e.message : e instanceof HttpError ? explain(e) : null;
          note = `La photo de ${offer.site} n’a pas pu être utilisée${why ? ` (${why})` : ''} : la vôtre reste en place.`;
        }
      }
      setChanged(true);
      onSaved(bottle.card.name, bottle.id, note, detoured);
      if (next) {
        setAdded((n) => n + 1);
        setPrevious({ id: bottle.id, name: bottle.card.name, at: Date.now() });
        setProposal(null);
        const fresh = emptyForm(form.category);
        setForm(fresh);
        setBaseline(snap(fresh, ''));
        setProvenance(EXPLICIT);
        setFilled({});
        setTypeRead(false);
        setSearched(null);
        setPage(null);
        setPriorCategory(null);
        setChosen({ category: true, volume: false });
        setPhoto(null);
        setBack(null);
        setOffers([]);
        setTheirs(null);
        setTagText('');
        setDuplicates(null);
        setMustConfirm(false);
        setCreatedId(null);
        setStage('photo');
        window.scrollTo({ top: 0 });
      } else {
        onClose(true);
      }
    } catch (e) {
      if (e instanceof PhotoFailed) {
        setErrors([
          e.replacing
            ? `Fiche enregistrée et toujours sur la carte, avec son ancienne photo : la nouvelle n'a pas pu être envoyée (${e.message}). Réessayez.`
            : `Fiche enregistrée${e.held ? ' sans publication' : ''}, mais la photo n'a pas pu être envoyée (${e.message}). ` +
              'Réessayez : la même fiche sera complétée, sans doublon. Si vous fermez, elle reste dans la collection, non publiée.',
        ]);
      } else if (e instanceof HttpError && e.status === 409) {
        setDuplicates(e.body.duplicates as Duplicates);
        setMustConfirm(true);
      } else if (e instanceof HttpError && e.status === 422 && e.body.errors) {
        setErrors(Object.values(e.body.errors as Record<string, string[]>).flat());
      } else {
        setErrors([explain(e)]);
      }
    } finally {
      setBusy(false);
    }
  }

  const secondary: MenuAction[] = [
    ...(id
      ? []
      : [
          series
            ? { label: 'Enregistrer et terminer', onClick: () => void save(false), disabled: busy || !form.name.trim() }
            : { label: 'Enregistrer et ajouter la suivante', onClick: () => void save(true), disabled: busy || !form.name.trim() },
          { label: 'Garder en brouillon', onClick: () => void save(false, false, true), disabled: busy || !form.name.trim() },
        ]),
    { label: 'Annuler', onClick: requestClose },
  ];

  const hasFor = (category: string) => ({
    subcategories: meta.categories.some((c) => c.parent === category),
    details: Object.fromEntries(Object.entries(meta.typeFields[category] ?? {}).map(([k, d]) => [k, d.label])),
  });
  const filledIn = (keys: (keyof BottleForm)[]) => {
    const n = keys.filter((k) => !(form[k] === null || form[k] === '' || (Array.isArray(form[k]) && (form[k] as unknown[]).length === 0))).length;
    return <span className="muted small fold-count">{`${n} sur ${keys.length}`}</span>;
  };
  const known = [
    meta.categories.find((c) => c.key === form.category)?.label,
    form.age_statement ?? (form.age_years === null ? null : `${form.age_years} ans`),
    form.abv === null ? null : `${String(form.abv).replace('.', ',')} %`,
    form.volume_ml === null ? null : `${form.volume_ml / 10} cl`.replace('.', ','),
  ].filter(Boolean);
  const photoState = !autoCutout
    ? 'Photo prête, gardée telle quelle.'
    : preview?.url
      ? 'Photo prête, bouteille détourée.'
      : preview?.failed
        ? `Photo entière gardée, sans détourage${preview.why ? ` : ${preview.why}` : ''}. Un fond plus uni aide ; à reprendre aussi dans « Modifier ».`
        : 'Détourage en cours… Vous pouvez continuer, ou enregistrer sans attendre : il s’appliquera ensuite.';
  const shot = preview?.url ?? photoUrl;

  const setSource = (i: number, patch: Partial<SourceInput>) =>
    set(
      'sources',
      form.sources.map((s, j) => (j === i ? { ...s, ...patch } : s)),
    );

  return (
    <div className="editor-backdrop" role="dialog" aria-modal="true" aria-label={id ? `Modifier « ${form.name} »` : 'Ajouter une bouteille'}>
      <form
        className="editor"
        // Un champ à corriger peut être dans une rubrique repliée.
        onInvalidCapture={(e) => (e.target as HTMLElement).closest('details')?.setAttribute('open', '')}
        onSubmit={(e) => {
          e.preventDefault();
          if (sheet) void save(series && !id);
        }}
      >
        <div className="editor-head">
          <h2 className="card-title">
            {id ? (
              <>
                Modifier <span>{form.name}</span>
              </>
            ) : stage === 'recherche' && steps ? (
              <>
                Recherche avec <span>{CHARLES}</span>
              </>
            ) : ready ? (
              <>
                Vérifier la <span>fiche</span>
              </>
            ) : series ? (
              <>
                Ajouter en <span>série</span>
              </>
            ) : manual ? (
              <>
                Saisir à la <span>main</span>
              </>
            ) : (
              <>
                Ajouter une <span>bouteille</span>
              </>
            )}
          </h2>
          <button className="round" type="button" aria-label="Fermer" onClick={requestClose}>
            ×
          </button>
        </div>

        {!id && (
          <div className="editor-mode">
            <div className="stats-scope" role="group" aria-label="Type d’ajout">
            <button type="button" aria-pressed={!series} onClick={() => setSeries(false)}>
              Une bouteille
            </button>
            <button type="button" aria-pressed={series} onClick={() => setSeries(true)}>
              En série
            </button>
            </div>
            {series && (
              <p className="editor-series" data-testid="serie-compteur">
                {added > 0 && <strong>{`${added} ajoutée${added > 1 ? 's' : ''} dans cette série`}</strong>}
                <span className="muted small">La catégorie est gardée d’une bouteille à l’autre.</span>
              </p>
            )}
          </div>
        )}

        {previous && (
          <FicheQuality id={previous.id} version={previous.at} heading={`Contrôle qualité de « ${previous.name} »`} />
        )}

        {errors.length > 0 && (
          <ul className="error" role="alert">
            {errors.map((m) => (
              <li key={m}>{m}</li>
            ))}
          </ul>
        )}

        {steps && (
          <ol className="editor-steps" aria-label="Étapes">
            {(['photo', 'recherche', 'fiche'] as const).map((k, i) => (
              <li key={k} aria-current={stage === k ? 'step' : undefined}>
                <span>{i < ['photo', 'recherche', 'fiche'].indexOf(stage) ? '✓' : i + 1}</span> {{ photo: 'Photo', recherche: 'Recherche', fiche: 'Fiche' }[k]}
              </li>
            ))}
          </ol>
        )}

        {!id && series && stage === 'photo' && <PhotoBatch category={form.category} onCreated={() => setChanged(true)} />}

        {/* Lot 8a : photo et identification en tête, le reste en sections repliables, sans doublon visuel. */}
        {steps && stage !== 'photo' && (
          <div className="sheet-head" data-testid="fiche-prete">
            <span className="offer-photo">{shot && <img src={shot} alt={preview?.url ? 'Bouteille détourée' : 'Photo choisie'} />}</span>
            <div>
              <h3>{form.name.trim() || (stage === 'recherche' ? 'Recherche en cours…' : 'Nom à compléter')}</h3>
              {ready && <p>{known.join(' · ')}</p>}
              {ready && (form.country || form.region) && <p className="muted small">{[form.region, form.country].filter(Boolean).join(', ')}</p>}
              {ready && photo && (
                <p className="muted small" data-testid="etat-photo">
                  {photoState}
                </p>
              )}
              {ready && (
                <button type="button" className="btn-link" onClick={() => setStage('photo')}>
                  Changer la photo ou relancer ›
                </button>
              )}
            </div>
          </div>
        )}
        {!steps && (
        <fieldset className="editor-block">
          <legend>Photo</legend>
          {preview?.url ? (
            <img className="editor-photo-preview cutout" src={preview.url} alt="Bouteille détourée" data-testid="apercu-detourage" />
          ) : (
            photoUrl && <img className="editor-photo-preview" src={photoUrl} alt="Aperçu de la photo choisie" />
          )}
          {photo && !id && (
            <p className="muted small" aria-live="polite" data-testid="etat-photo">
              {photoState}
            </p>
          )}
          <div className="link-actions">
            <label className="btn">
              {photo || id ? 'Remplacer la photo…' : 'Choisir une photo…'}
              <input
                className="sr-only"
                type="file"
                accept="image/jpeg,image/png,image/webp"
                onChange={(e) => {
                  const file = e.target.files?.[0];
                  // Même photo choisie de nouveau, ou choix abandonné : rien à perdre.
                  e.target.value = '';
                  if (!file) return;
                  setPhoto(file);
                  forgetReading();
                }}
              />
            </label>
            {photo && (
              <button className="btn" type="button" onClick={() => (setPhoto(null), forgetReading())}>
                Retirer
              </button>
            )}
          </div>
          {!id && !photo && <p className="muted small">Commencez par l’étiquette de face.</p>}
          <p className="muted small">L’original reste privé ; la carte affiche la bouteille entière, cadrée en 4:5 sans recadrage ni déformation.</p>
          {photo && id && <p className="muted small">La nouvelle photo remplacera l’actuelle à l’enregistrement ; le cadrage et le détourage se règlent ensuite ici.</p>}
          {stored && !photo && stored.photos.length > 0 && <PhotoTools bottle={stored} busy={busy || toolBusy || classif !== 'synced'} run={runTool} />}
          {toolError && (
            <p className="error" role="alert">
              {toolError}
            </p>
          )}
          {photo && (
            <label className="check">
              <input type="checkbox" checked={autoCutout} onChange={(e) => chooseAutoCutout(e.target.checked)} />
              Détourer automatiquement sur cet appareil (gratuit, sans envoi de la photo à un service)
            </label>
          )}
        </fieldset>
        )}

        {(id || steps) && (
          <LabelAssist
            key={added}
            shot={
              <ShotCard
                title="Face"
                url={preview?.url ?? photoUrl}
                alt={preview?.url ? 'Bouteille détourée' : 'Aperçu de la photo choisie'}
                testId={preview?.url ? 'apercu-detourage' : undefined}
                label={photo ? 'Remplacer la photo…' : 'Choisir une photo…'}
                onPick={(file) => {
                  setPhoto(file);
                  forgetReading();
                }}
                onRemove={photo ? () => (setPhoto(null), forgetReading()) : undefined}
                removeLabel="Retirer"
              />
            }
            cutout={
              photo && (
                <div className="assist-cutout">
                  <label className="check">
                    <input type="checkbox" checked={autoCutout} onChange={(e) => chooseAutoCutout(e.target.checked)} />
                    <span>
                      <b>Détourer automatiquement</b>
                      <small className="muted">Sur cet appareil · gratuit</small>
                    </span>
                  </label>
                  <p className="muted small" aria-live="polite" data-testid="etat-photo">
                    {photoState}
                  </p>
                </div>
              )
            }
            live={live.state}
            refresh={live.refresh}
            stage={stage}
            onStage={setStage}
            existing={id !== null}
            face={photo}
            photoStep={!photo || id || !autoCutout ? 'off' : preview?.url ? 'done' : preview?.failed ? 'none' : 'now'}
            form={withTags(form, tagText)}
            filled={filled}
            has={hasFor}
            onReading={applyReading}
            onStale={forgetReading}
            onBack={setBack}
            productPhoto={offer && <ProductPhotoChoice offer={offer} mine={shot ?? shownNow?.url ?? null} failed={cutFailed} chosen={borrowing} onChoose={setTheirs} />}
            onSearch={searchWeb}
            searched={searched !== null}
            typed={chosen.category || typeRead || filled.category !== undefined}
            onName={(name) => {
              const next = { ...form, name };
              latest.current = { ...latest.current, form: next };
              set('name', name);
              void checkDuplicates(next);
            }}
            onManual={() => setManual(true)}
          />
        )}
        {!id && !steps && <LiveAiNote state={live.state} />}

        {sheet && (
        <>
        {ready && (
          <dl className="editor-identity" data-testid="identite-lue">
            {(
              [
                ['Nom', form.name.trim() || null, filled.name],
                ['Type', meta.categories.find((c) => c.key === form.category)?.label ?? null, filled.category],
                ['Degré', form.abv === null ? null : `${String(form.abv).replace('.', ',')} %`, filled.abv],
                ['Âge', form.age_statement ?? (form.age_years === null ? null : `${form.age_years} ans`), filled.age_statement ?? filled.age_years],
                ['Pays', form.country, filled.country],
              ] as const
            ).map(([label, value, from]) => (
              <div key={label}>
                <dt>{label}</dt>
                <dd>{value ?? <span className="muted">à compléter</span>}</dd>
                <dd className="small">{value && from ? (from.certain ? 'Confirmé par l’étiquette' : READ_FROM[from.origin]) : ''}</dd>
              </div>
            ))}
          </dl>
        )}
        {proposal && !id && (
          <NotionProposal
            proposal={proposal}
            parent={meta.categories.find((c) => c.key === proposal.parent)?.label ?? null}
            busy={busy}
            onIgnore={() => setProposal(null)}
            onCreated={(next, key) => {
              onMeta(next);
              setChosen((c) => ({ ...c, category: true }));
              setForm((f) => (f ? (proposal.kind === 'category' ? { ...f, category: key, subcategory: null, type_details: {} } : { ...f, category: proposal.parent ?? f.category, subcategory: key }) : f));
              setProposal(null);
            }}
          />
        )}
        <details className="editor-block editor-fold" open={!ready || form.name.trim() === ''} key={ready ? 'identite-prete' : 'identite'}>
          <summary>{ready ? 'Modifier l’identité' : 'Identité'}{ready && filledIn(['name', 'brand', 'distillery', 'expression', 'country', 'region', 'abv', 'age_statement'])}</summary>
          <div className="form-grid">
            {text('name', 'Nom', { max: 200, required: true })}
            <div className="field">
              <label htmlFor="f-category">Catégorie *</label>
              <select
                id="f-category"
                value={form.category}
                onChange={(e) => {
                  setChosen((c) => ({ ...c, category: true }));
                  setForm({ ...form, category: e.target.value, subcategory: null, type_details: {} });
                }}
              >
                {meta.categories
                  .filter((c) => !c.parent)
                  .map((c) => (
                    <option key={c.key} value={c.key}>
                      {c.label}
                    </option>
                  ))}
              </select>
            </div>
            {text('brand', 'Marque', { max: 120 })}
            {text('distillery', 'Distillerie', { max: 160 })}
            {text('expression', 'Expression', { max: 160 })}
            <div className="field">
              <label htmlFor="f-country">Pays</label>
              <input id="f-country" maxLength={80} value={form.country ?? ''} onChange={(e) => setCountry(e.target.value || null)} />
            </div>
            {text('region', 'Région', { max: 120 })}
            {num('abv', 'Degré (% vol.)', { min: 0, max: 99.9, step: 0.1 })}
            <div className="field">
              <label htmlFor="f-age_years">Âge en années</label>
              <input
                id="f-age_years"
                type="number"
                inputMode="numeric"
                min={0}
                max={100}
                value={form.age_years ?? ''}
                onChange={(e) => setAge(e.target.value === '' ? null : Number(e.target.value))}
              />
            </div>
            <div className="field">
              <label htmlFor="f-age_statement">Mention d’âge (ex. 12 ans, XO, NAS)</label>
              <input id="f-age_statement" maxLength={60} value={form.age_statement ?? ''} onChange={(e) => setStatement(e.target.value || null)} />
            </div>
          </div>
          {ageConflict && (
            <p className="warning small" role="status" data-testid="age-incoherent">
              L’âge ({form.age_years} ans) et la mention « {form.age_statement} » ne concordent pas : vérifiez l’un des deux.
            </p>
          )}
        </details>

        {duplicates && (
          <div className={`dup-notice${mustConfirm ? ' warning' : ''}`} role="status" data-testid="duplicates">
            {duplicates.same.length > 0 && (
              <p>
                <strong>Référence identique déjà présente :</strong> {duplicates.same.map((d) => d.name).join(', ')}
              </p>
            )}
            {duplicates.possible.map((d) => (
              <p key={d.id}>
                <strong>Peut-être déjà présente :</strong> {d.name}. Votre saisie ne précise pas {d.unsaid.join(', ')}.
              </p>
            ))}
            {duplicates.similar.length > 0 && (
              <p>
                Références voisines (autre édition, âge, millésime, lot, degré ou contenance) : {duplicates.similar.map((d) => d.name).join(', ')}
              </p>
            )}
            {mustConfirm && (
              <button className="btn" type="button" disabled={busy || classif !== 'synced'} onClick={() => void save(pending.next, true, pending.asDraft)}>
                {pending.asDraft ? 'Garder quand même en brouillon' : 'Enregistrer quand même'}
              </button>
            )}
          </div>
        )}

        <details className="editor-block editor-fold" key={ready ? 'histoire-prete' : 'histoire'}>
          <summary>Description et histoire{form.story_text && !form.story_validated ? <span className="small fold-count">À valider</span> : ready && filledIn(['description', 'character', 'story_text'])}</summary>
          {text('description', 'Description courte', { max: 2000, area: true })}
          {text('character', 'Caractère en quelques mots', { max: 200 })}
          <div data-testid="editeur-histoire">
            <h4>Histoire ou anecdote</h4>
            {text('story_title', 'Titre', { max: 160 })}
            {text('story_text', 'Texte', { max: 2000, area: true })}
            {loadedStory && ((form.story_title ?? null) !== loadedStory.title || (form.story_text ?? null) !== loadedStory.text) ? (
              <label className="check" data-testid="story-revalidate">
                <input
                  type="checkbox"
                  checked={form.story_revalidated}
                  onChange={(e) => set('story_revalidated', e.target.checked)}
                />
                Histoire modifiée : je l’ai relue et elle peut être montrée aux invités (sinon, elle sera masquée)
              </label>
            ) : (
              <label className="check">
                <input type="checkbox" checked={form.story_validated} onChange={(e) => set('story_validated', e.target.checked)} />
                J’ai vérifié cette histoire : elle peut être montrée aux invités
              </label>
            )}
          </div>
        </details>

        <details className="editor-block editor-fold">
          <summary>Profil aromatique{ready && (Object.values(form.axes).some((a) => a && a.value !== null && a.certainty === 'estimated') ? <span className="small fold-count">Estimations</span> : filledIn(['families', 'nose', 'palate', 'finish']))}</summary>
          {text('nose', 'Nez', { max: 1000, area: true })}
          {text('palate', 'Bouche', { max: 1000, area: true })}
          {text('finish', 'Finale', { max: 1000, area: true })}
          <div className="editor-sub">
            <h4>Familles aromatiques</h4>
            <div className="chips">
                {meta.families.map((f) => (
                  <label key={f.key} className="chip">
                    <input
                      type="checkbox"
                      checked={form.families.includes(f.key)}
                      onChange={(e) => set('families', e.target.checked ? [...form.families, f.key] : form.families.filter((k) => k !== f.key))}
                    />
                    {f.label}
                  </label>
                ))}
              </div>
          </div>
          <div className="editor-sub">
            <h4>Profil (0 = absent, vide = inconnu)</h4>
            <div className="axes-grid">
              {meta.axes.map((a) => {
                const v = form.axes[a.key] ?? { value: null, certainty: null };
                const setAxis = (patch: Partial<typeof v>) => set('axes', { ...form.axes, [a.key]: { ...v, ...patch } });
                return (
                  <div className="axis-row" key={a.key}>
                    <label htmlFor={`ax-${a.key}`}>{a.label}</label>
                    <select
                      id={`ax-${a.key}`}
                      value={v.value ?? ''}
                      onChange={(e) =>
                        setAxis({ value: e.target.value === '' ? null : Number(e.target.value), certainty: v.certainty ?? 'estimated' })
                      }
                    >
                      <option value="">Inconnu</option>
                      {[0, 1, 2, 3, 4, 5].map((n) => (
                        <option key={n} value={n}>
                          {n === 0 ? '0 (absent)' : n}
                        </option>
                      ))}
                    </select>
                    <select
                      aria-label={`Certitude : ${a.label}`}
                      value={v.certainty ?? 'unknown'}
                      disabled={v.value === null}
                      onChange={(e) => setAxis({ certainty: e.target.value as CertaintyLevel })}
                    >
                      {Object.entries(CERTAINTY).map(([k, l]) => (
                        <option key={k} value={k}>
                          {l}
                        </option>
                      ))}
                    </select>
                  </div>
                );
              })}
            </div>
          </div>
        </details>

        <details className="editor-block editor-fold">
          <summary>Détails techniques{ready && filledIn(['producer', 'bottler', 'volume_ml', 'cask'])}</summary>
          <div className="form-grid">
            {text('producer', 'Producteur', { max: 160 })}
            {text('bottler', 'Embouteilleur', { max: 160 })}
            <div className="field">
              <label htmlFor="f-bottler_type">Type d’embouteillage</label>
              <select id="f-bottler_type" value={form.bottler_type ?? ''} onChange={(e) => set('bottler_type', e.target.value || null)}>
                <option value="">Inconnu</option>
                <option value="official">Officiel</option>
                <option value="independent">Indépendant</option>
              </select>
            </div>
            <div className="field">
              <label htmlFor="f-country_code">Code pays (ISO, ex. FR)</label>
              <input id="f-country_code" maxLength={2} value={form.country_code ?? ''} onChange={(e) => setCode(e.target.value || null)} />
            </div>
            {num('vintage', 'Millésime', { min: 1800, max: 2100 })}
            {num('volume_ml', 'Contenance (ml)', { min: 20, max: 6000 })}
            {text('edition', 'Édition', { max: 160 })}
            {text('batch', 'Lot (batch)', { max: 80 })}
            {num('bottled_year', 'Année de mise en bouteille', { min: 1800, max: 2100 })}
            {text('cask', 'Fût', { max: 200 })}
          </div>
          {Object.keys(typeFields).length > 0 && (
            <div className="editor-sub">
              <h4>Propres au type</h4>
              <div className="form-grid">
                {Object.entries(typeFields).map(([key, def]) => {
                  const value = form.type_details[key];
                  const setTd = (v: unknown) => {
                    const next = { ...form.type_details };
                    if (v === null || v === '' || (Array.isArray(v) && v.length === 0)) delete next[key];
                    else next[key] = v;
                    set('type_details', next);
                  };
                  return (
                    <div className="field" key={key}>
                      <label htmlFor={`td-${key}`}>{def.label}</label>
                      {def.type === 'enum' ? (
                        <select id={`td-${key}`} value={(value as string) ?? ''} onChange={(e) => setTd(e.target.value)}>
                          <option value="">Inconnu</option>
                          {Object.entries(def.options ?? {}).map(([k, l]) => (
                            <option key={k} value={k}>
                              {l}
                            </option>
                          ))}
                        </select>
                      ) : def.type === 'bool' ? (
                        <select
                          id={`td-${key}`}
                          value={value === true ? 'yes' : value === false ? 'no' : ''}
                          onChange={(e) => setTd(e.target.value === '' ? null : e.target.value === 'yes')}
                        >
                          <option value="">Inconnu</option>
                          <option value="yes">Oui</option>
                          <option value="no">Non</option>
                        </select>
                      ) : def.type === 'list' ? (
                        <input
                          id={`td-${key}`}
                          placeholder="Séparés par des virgules"
                          value={Array.isArray(value) ? (value as string[]).join(', ') : ''}
                          onChange={(e) => setTd(e.target.value.split(',').map((s) => s.trim()).filter(Boolean))}
                        />
                      ) : (
                        <input id={`td-${key}`} value={(value as string) ?? ''} onChange={(e) => setTd(e.target.value)} />
                      )}
                    </div>
                  );
                })}
              </div>
            </div>
          )}
        </details>

        <details className="editor-block editor-fold" data-testid="editeur-classement">
          <summary>Classement, mots-clés et sources{ready && filledIn([...(subcategories.length > 0 ? (['subcategory'] as const) : []), 'tags'])}</summary>
            {subcategories.length > 0 && (
              <div className="field">
                <label htmlFor="f-subcategory">Sous-catégorie</label>
                <select id="f-subcategory" value={form.subcategory ?? ''} onChange={(e) => set('subcategory', e.target.value || null)}>
                  <option value="">—</option>
                  {subcategories.map((c) => (
                    <option key={c.key} value={c.key}>
                      {c.label}
                    </option>
                  ))}
                </select>
              </div>
            )}
              <div className="field">
                <label htmlFor="f-tags">Descripteurs (mots-clés, séparés par des virgules)</label>
                <input id="f-tags" value={tagText} onChange={(e) => setTagText(e.target.value)} list="tag-suggestions" />
                <datalist id="tag-suggestions">
                  {meta.tags.map((t) => (
                    <option key={t.id} value={t.label} />
                  ))}
                </datalist>
              </div>
          {id && stored && (
            <ClassificationPanel bottleId={id} disabled={busy || toolBusy || classif !== 'synced'} onStart={() => setClassif('pending')} onRefused={() => setClassif('synced')} onApplied={classificationApplied} title="Propositions" />
          )}
          <h4>Sources et fiabilité</h4>
          <p className="muted small">La fiabilité de chaque axe du profil se règle à côté de sa valeur ; une valeur inconnue reste inconnue.</p>
            {form.sources.map((s, i) => (
              <div className="source-row" key={s.id ?? `nouvelle-${i}`}>
                <select aria-label="Type de source" value={s.type} onChange={(e) => setSource(i, { type: e.target.value })}>
                  {Object.entries(SOURCE_TYPES).map(([k, l]) => (
                    <option key={k} value={k}>
                      {l}
                    </option>
                  ))}
                </select>
                <input aria-label="Titre de la source" required placeholder="Titre" value={s.title} onChange={(e) => setSource(i, { title: e.target.value })} />
                <input aria-label="Adresse web" type="url" placeholder="https://…" value={s.url ?? ''} onChange={(e) => setSource(i, { url: e.target.value || null })} />
                <button className="link-button" type="button" onClick={() => set('sources', form.sources.filter((_, j) => j !== i))}>
                  Retirer
                </button>
                {s.notes && <span className="muted small">{s.notes}</span>}
              </div>
            ))}
            <button
              className="btn"
              type="button"
              onClick={() => set('sources', [...form.sources, { type: 'official', title: '', url: null, publisher: null, retrieved_at: null, notes: null }])}
            >
              Ajouter une source
            </button>
        </details>

          <label className="check editor-visible">
            <input type="checkbox" checked={form.published} onChange={(e) => set('published', e.target.checked)} />
            <span>
              <b>Visible sur la carte des invités</b>
              {!id && <small className="muted">Après enregistrement réussi, photo comprise</small>}
            </span>
          </label>
        </>
        )}

        {classif === 'stale' && (
          <div className="warning" role="alert" data-testid="classement-a-relire">
            <p>La fiche n’a pas pu être relue après le classement. Vos saisies sont conservées ; l’enregistrement attend cette relecture.</p>
            <button className="btn" type="button" disabled={toolBusy} onClick={() => void classificationApplied()}>
              Relire la fiche
            </button>
          </div>
        )}

        {/* Mandat du 28.12 (option A) : une seule ligne opaque, l'action principale selon le mode, le reste dans « … ». */}
        {!confirmLeave && sheet && (
          <div className="editor-actions" data-testid="editeur-actions">
            <button className="btn btn-primary" type="submit" disabled={busy || classif !== 'synced'}>
              {series && !id ? 'Enregistrer et ajouter la suivante' : ready ? 'Enregistrer la bouteille' : 'Enregistrer'}
            </button>
            <ActionMenu actions={secondary} />
          </div>
        )}
        {confirmLeave && (
          <div className="editor-leave" role="alertdialog" aria-labelledby="editor-leave-title" data-testid="quitter-sans-enregistrer">
            <p id="editor-leave-title">
              <strong>Modifications non enregistrées.</strong> Les quitter maintenant les perd.
              {!id && form.name.trim() !== '' && ' « Garder en brouillon » l’enregistre dans votre collection, invisible des invités, pour la reprendre plus tard.'}
            </p>
            <div className="link-actions">
              <button className="btn" type="button" autoFocus onClick={() => setConfirmLeave(false)}>
                Continuer la saisie
              </button>
              {!id && form.name.trim() !== '' && (
                <button className="btn" type="button" disabled={busy} onClick={() => void save(false, false, true)}>
                  Garder en brouillon
                </button>
              )}
              <button className="btn btn-danger" type="button" onClick={() => onClose(changed)}>
                Quitter sans enregistrer
              </button>
            </div>
          </div>
        )}
      </form>
    </div>
  );
}
