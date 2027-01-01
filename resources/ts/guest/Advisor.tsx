import { useCallback, useDeferredValue, useEffect, useMemo, useRef, useState } from 'react';
import { EMPTY_PREFS, LEVEL_LABELS, MAIN_AXES, MAX_RESULTS, recommend, recommendPicks, typeInText, typesInText, type Advice, type AdviceKind, type AdvisorPrefs, type AdvisorProfile, type Level } from './advisor';
import { isGuestChanged, notebookApi, notebookData, notebookError, RATING_LABELS, type Identity } from './notebook';
import { CHARLES } from '../shared/charles';
import { Icon } from '../shared/Icon';
import { photoLoaded } from './photo';
import { useSommelier } from './sommelier';
import { buildAssociations, buildSynonyms } from './search';
import type { Catalog } from './types';

export type AdvisorGate = 'checking' | 'ok' | 'failed';

interface Props {
  catalog: Catalog;
  prefs: AdvisorPrefs;
  onChange: (prefs: AdvisorPrefs) => void;
  onOpen: (id: string, ids: string[]) => void;
  /**
   * Vérification de la pause (dégustation à l'aveugle en cours) : aucune suggestion tant qu'elle n'a pas abouti ;
   * en cas d'échec, suggestions indisponibles et « Réessayer » (revues ChatGPT des PR 59 et 60).
   */
  gate?: AdvisorGate;
  onRetryGate?: () => void;
  /** Mon carnet activé sur cette carte : propose, à la demande, de tenir compte du profil gustatif. */
  notebook?: {
    identityRef: string | null;
    /** Change à chaque sortie ou changement d'invité. */
    identityEpoch: number;
    /** Change à chaque activation, désactivation ou correction du profil dans cet onglet. */
    profileEpoch: number;
    /** « Me conseiller » affiché. */
    visible: boolean;
    /** Change à chaque demande de conseil faite depuis le profil gustatif. */
    adviseEpoch: number;
    onIdentity: (i: Identity) => void;
    onCarnet: () => void;
  };
  /** Comparateur : même sélection que sur la carte (2 à 4 références). */
  compare?: { selected: string[]; onToggle: (id: string) => void; onCompare: () => void };
}

type ProfileUse =
  | { status: 'off' }
  | { status: 'loading' }
  | { status: 'on'; owner: string; at: { identity: number; profile: number }; profile: AdvisorProfile; axes: number; shared: boolean }
  | { status: 'withdrawn' }
  | { status: 'login' }
  | { status: 'inactive' }
  /** Aucun goût encore déduit : le profil n'est pas choisi d'office. */
  | { status: 'empty' }
  | { status: 'error'; message: string };

/** Place du profil dans cette recherche (décision 0082) : un choix parmi trois, qui ne change aucun réglage de Mon carnet. */
const MODES = {
  profile: ['Rester dans mon profil', 'Ce que tu aimes déjà'],
  explore: ['Découvrir d’autres horizons', 'Ce qui change de tes habitudes'],
  none: ['Sans préférence de profil', null],
} as const;
type ProfileMode = keyof typeof MODES;

/** Recommandations montrées d'office ; les autres, déjà reçues, s'affichent à la demande. */
const MAIN_RESULTS = 3;

const KIND_LABELS: Record<AdviceKind, string> = { close: 'Dans mes goûts', discovery: 'À découvrir' };

/**
 * Envie d'intensité pour un axe (mandat du 27.12) : cinq pastilles et « Peu importe », compactes et tactiles.
 * Un groupe de boutons radio natifs : clavier (flèches), lecteurs d'écran et état « sans préférence » conservés.
 */
function AxisPicker({
  id,
  label,
  value,
  source,
  onChange,
}: {
  id: string;
  label: string;
  value: Level | undefined;
  /** Profil pris en compte : le niveau vient de lui, ou l'invité l'a changé pour cette recherche. */
  source?: 'profile' | 'manual';
  onChange: (v: Level | undefined) => void;
}) {
  const text = `${value ? LEVEL_LABELS[value] : 'Sans préférence'}${source === 'profile' ? ' · ton profil' : source === 'manual' ? ' · ajusté' : ''}`;
  return (
    <div className={`axis-pick${source === 'profile' ? ' from-profile' : ''}`} role="radiogroup" aria-labelledby={`${id}-nom`} data-axis={id}>
      <span className="axis-pick-label" id={`${id}-nom`}>
        <span className="axis-pick-name">{label}</span> <span className="muted axis-pick-level">{text}</span>
      </span>
      <div className="axis-pick-options">
        <label className="axis-pick-none" title="Peu importe">
          <input type="radio" name={id} checked={value === undefined} onChange={() => onChange(undefined)} />
          <span aria-hidden="true">–</span>
          <span className="sr-only">Peu importe</span>
        </label>
        {LEVELS.map((n) => (
          <label key={n} className={`axis-pip${value !== undefined && n <= value ? ' on' : ''}`} title={LEVEL_LABELS[n]}>
            <input type="radio" name={id} checked={value === n} onChange={() => onChange(n)} />
            <span className="sr-only">{LEVEL_LABELS[n]}</span>
          </label>
        ))}
      </div>
    </div>
  );
}

const LEVELS: Level[] = [1, 2, 3, 4, 5];
/** Réglages faits pendant l'usage du profil ; `null` = « Peu importe ». */
type Adjusted = Readonly<Record<string, Level | null>>;
const NONE: Adjusted = {};

/** Une ou deux phrases : les raisons de l'IA, sinon les correspondances du calcul local et son premier compromis. */
function Why({ advice: a }: { advice: Advice }) {
  if (a.ai) return a.ai.length > 0 ? <p className="advisor-why" data-testid="raison-ia">{a.ai.slice(0, 2).join(' ')}</p> : null;
  return (
    <>
      {a.matches.length > 0 && <p className="advisor-why">Pourquoi : {a.matches.slice(0, 3).join(', ')}.</p>}
      {a.compromises.length > 0 && <p className="advisor-tradeoff">{a.compromises[0]}.</p>}
    </>
  );
}

function AdviceList({ list, ids, onOpen, compare, limit = MAIN_RESULTS }: { list: Advice[]; ids: string[]; onOpen: Props['onOpen']; compare?: Props['compare']; limit?: number }) {
  const [all, setAll] = useState(false);
  const rest = list.length - limit;
  // Une exclusion que la fiche ne permet pas de vérifier reste toujours dite.
  const doubts = (a: Advice) => a.unknown.filter((u) => /absence|âge/.test(u));
  return (
    <>
      <ol className="advisor-list">
        {(all ? list : list.slice(0, limit)).map((r) => {
          const chosen = compare?.selected.includes(r.bottle.id) ?? false;
          return (
            <li key={r.bottle.id} className="advisor-item">
              <button type="button" className="advisor-open" onClick={() => onOpen(r.bottle.id, ids)}>
                <span className={`bottle-photo${r.bottle.photo.thumb ? ' loading-photo' : ''}${r.bottle.photo.transparent ? ' cutout' : ''}`}>
                  {r.bottle.photo.thumb ? <img src={r.bottle.photo.thumb} alt="" loading="lazy" decoding="async" onLoad={photoLoaded} onError={photoLoaded} /> : <span aria-hidden="true">◈</span>}
                </span>
                <span className="advisor-name">
                  <strong>{r.bottle.name}</strong>
                  <span className="muted">{[r.bottle.category, r.bottle.country].filter(Boolean).join(' · ')}</span>
                </span>
              </button>
              <Why advice={r} />
              {doubts(r).length > 0 && <p className="advisor-unknown muted">À savoir : {doubts(r).join(' ; ')}.</p>}
              {r.tasted !== undefined && (
                <p className="advisor-tasted muted" data-testid="advisor-tasted">
                  Déjà goûtée{r.tasted && ` : ${r.tasted.toLowerCase()}`}
                </p>
              )}
              {(r.kind || compare) && (
                <div className="advisor-foot">
                  {r.kind && (
                    <span className={`advisor-kind advisor-kind-${r.kind}`} data-testid="advisor-kind">
                      {KIND_LABELS[r.kind]}
                    </span>
                  )}
                  {compare && (
                    <button type="button" className="link-button advisor-compare" aria-pressed={chosen} aria-label={`Comparer ${r.bottle.name}`} onClick={() => compare.onToggle(r.bottle.id)}>
                      {chosen ? '✓ À comparer' : 'Comparer'}
                    </button>
                  )}
                </div>
              )}
            </li>
          );
        })}
      </ol>
      {!all && rest > 0 && (
        <button type="button" className="btn advisor-more" onClick={() => setAll(true)}>
          Voir {rest > 1 ? `${rest} autres suggestions` : 'une autre suggestion'}
        </button>
      )}
    </>
  );
}

/** « Me conseiller » : classement local instantané, actualisé à chaque changement (CDC §3.3). */
export function Advisor({ catalog, prefs, onChange, onOpen, notebook, compare, gate = 'ok', onRetryGate }: Props) {
  const [use, setUse] = useState<ProfileUse>({ status: 'off' });
  // Profil appliqué seulement s'il appartient à l'invité connecté maintenant et que rien n'a changé depuis
  // sa lecture (sortie puis retour, autre onglet, désactivation ou correction) : sinon conseils sans profil.
  const active =
    use.status === 'on' &&
    notebook &&
    use.owner === notebook.identityRef &&
    use.at.identity === notebook.identityEpoch &&
    use.at.profile === notebook.profileEpoch
      ? use.profile
      : null;
  // Réglages de cette recherche avec le profil, gardés à part : ni le profil enregistré ni les préférences d'avant
  // ne sont modifiés, et celles-ci reviennent telles quelles quand le profil n'est plus utilisé.
  const [adjusted, setAdjusted] = useState<Adjusted>(NONE);
  /** « Réinitialiser » avec le profil : ses niveaux seuls sont repris, les préférences d'avant attendent son retrait. */
  const [profileOnly, setProfileOnly] = useState(false);
  /** Rester dans son profil, ou s'en écarter volontairement (décision 0066). */
  const [explore, setExplore] = useState(false);
  const applied = useMemo<AdvisorProfile | null>(
    () => {
      if (!active) return null;
      const kept = (levels: AdvisorProfile['axes']) => Object.fromEntries(Object.entries(levels).filter(([key]) => adjusted[key] === undefined));
      return { ...active, explore, axes: kept(active.axes), byType: Object.fromEntries(Object.entries(active.byType ?? {}).map(([type, levels]) => [type, kept(levels)])) };
    },
    [active, adjusted, explore],
  );
  /** Type en jeu, choisi ou nommé dans l'envie : les échelles montrent ses goûts pour ce type (décision 0083). */
  const type = prefs.category ?? typeInText(prefs.text, catalog.categories);
  const ownType = type !== null && active?.byType?.[type] !== undefined;
  const shownAxes = (applied && type !== null && applied.byType?.[type]) || applied?.axes;
  const activeAxes = (active && type !== null && active.byType?.[type]) || active?.axes || {};
  /** Profil écarté par l'invité pour cette connexion : il ne revient pas de lui-même. */
  const [declined, setDeclined] = useState<number | null>(null);
  const wanted = useMemo<AdvisorPrefs>(() => {
    const types = prefs.category ? [] : typesInText(prefs.text, catalog.categories);
    if (!active) return { ...prefs, types };
    const axes = profileOnly ? {} : { ...prefs.axes };
    for (const [key, level] of Object.entries(adjusted)) {
      if (level === null) delete axes[key];
      else axes[key] = level;
    }
    return { ...prefs, axes, types };
  }, [active, adjusted, profileOnly, prefs, catalog.categories]);
  const deferred = useDeferredValue(wanted);
  const synonyms = useMemo(() => buildSynonyms(catalog.synonyms), [catalog.synonyms]);
  // Lot 6e-2 : les références d'une dégustation en cours ne sont pas suggérées (liste du serveur).
  const suggestable = useMemo(() => {
    const out = new Set(catalog.suggestion_exclusions ?? []);
    return out.size ? catalog.bottles.filter((b) => !out.has(b.id)) : catalog.bottles;
  }, [catalog.bottles, catalog.suggestion_exclusions]);
  // Associations aromatiques (lot 6d) : rapprochements pour les préférences positives seulement, jamais pour les exclusions.
  const associations = useMemo(() => buildAssociations(catalog.associations ?? []), [catalog.associations]);
  const familyLabels = useMemo(() => Object.fromEntries(catalog.families.map((f) => [f.key, f.label])), [catalog.families]);
  const result = useMemo(
    () => recommend(suggestable, deferred, catalog.axes, synonyms, familyLabels, applied, associations),
    [suggestable, catalog.axes, deferred, synonyms, familyLabels, applied, associations],
  );
  // Sommelier IA (décisions 0075 et 0081) : partent les critères saisis ici et, si la personne se sert de son profil, ses
  // goûts par axe. Le carnet reste sur l'appareil, où il filtre et ordonne la réponse ; tout changement de critère, d'invité ou de droits efface celle-ci.
  const aiKey = JSON.stringify([wanted, explore, active !== null, active?.axes ?? null, active?.byType ?? null, use.status === 'on' && use.shared, notebook?.identityRef ?? null, notebook?.identityEpoch ?? 0, notebook?.profileEpoch ?? 0, catalog.ai_advisor ?? false, suggestable.map((b) => b.id)]);
  const [asked, setAsked] = useState(false);
  const sommelier = useSommelier(aiKey);
  const answer = catalog.ai_advisor && gate === 'ok' ? sommelier.answer : null;
  const picks = useMemo(
    () => (answer?.live ? recommendPicks(answer.recommendations, suggestable, wanted, catalog.axes, synonyms, familyLabels, applied, associations) : null),
    [answer, suggestable, wanted, catalog.axes, synonyms, familyLabels, applied, associations],
  );
  const latest = useRef(0);
  const empty = useRef(false);
  const epochs = useRef({ identity: 0, profile: 0 });
  const identityEpoch = notebook?.identityEpoch ?? 0;
  const profileEpochNow = notebook?.profileEpoch ?? 0;
  // Rappels de la page lus au moment de l'appel (l'objet `notebook` est recréé à chaque rendu).
  const hooks = useRef(notebook);
  useEffect(() => {
    epochs.current = { identity: identityEpoch, profile: profileEpochNow };
    hooks.current = notebook;
  }, [identityEpoch, profileEpochNow, notebook]);
  /**
   * Charge le profil à la demande de l'invité. Une réponse arrivée après une demande plus récente, un
   * changement d'invité ou un changement de consentement (activation, correction) n'est jamais appliquée.
   */
  const loadProfile = useCallback(async (how: 'ask' | 'refresh' | 'auto') => {
    const silent = how !== 'ask';
    const notebook = hooks.current;
    if (!notebook) return;
    const id = ++latest.current;
    if (!silent) {
      setUse({ status: 'loading' });
      setAdjusted(NONE);
      setProfileOnly(false);
    }
    // Si l'identité ou le consentement change pendant la lecture (par ex. activation encore en cours),
    // la réponse est écartée et la lecture recommence ; une demande plus récente l'emporte toujours.
    for (let attempt = 0; attempt < 3; attempt++) {
      if (id !== latest.current) return;
      const at = { ...epochs.current };
      const fresh = () => at.identity === epochs.current.identity && at.profile === epochs.current.profile;
      try {
        const me = await notebookApi.me();
        if (id !== latest.current) return;
        if (me === null || !fresh()) continue;
        notebook.onIdentity(me);
        if (!me.identified) {
          setUse({ status: silent ? 'off' : 'login' });
          return;
        }
        const [p, data] = await Promise.all([notebookData.profile(me.ref), notebookData.load(me.ref)]);
        if (id !== latest.current) return;
        if (!fresh()) continue;
        if (!p.enabled) {
          // Consentement retiré (ici ou dans un autre onglet) : retour aux conseils sans profil.
          setUse((u) => ({ status: how === 'refresh' || (how === 'auto' && u.status === 'withdrawn') ? 'withdrawn' : 'inactive' }));
          return;
        }
        const axes: AdvisorProfile['axes'] = {};
        for (const a of p.axes) if (a.effective) axes[a.key] = a.effective as Level;
        const byType = (p.by_type ?? {}) as NonNullable<AdvisorProfile['byType']>;
        if (how === 'auto' && Object.keys(axes).length === 0 && Object.keys(byType).length === 0) {
          empty.current = true;
          setUse({ status: 'empty' });
          return;
        }
        empty.current = false;
        const tasted = new Set(data.tastings.filter((t) => !t.planned).map((t) => t.bottle.id).filter((tid): tid is string => tid !== null));
        const opinions = new Map(
          [...data.tastings]
            .filter((t) => !t.planned && t.bottle.id !== null && t.rating)
            .sort((a, b) => a.tastedOn.localeCompare(b.tastedOn))
            .map((t) => [t.bottle.id!, RATING_LABELS[t.rating!]!]),
        );
        setUse({ status: 'on', owner: me.ref, at, profile: { axes, byType, tasted, opinions }, axes: Object.keys(axes).length + Object.keys(byType).length, shared: p.shared });
        return;
      } catch (e) {
        if (id !== latest.current) return;
        if (!fresh()) continue;
        setUse({ status: 'error', message: notebookError(e) });
        if (isGuestChanged(e)) notebook.onIdentity({ identified: false });
        return;
      }
    }
    if (id === latest.current) setUse({ status: 'error', message: 'Réessaie dans un instant.' });
  }, []);
  // Lu pour l'invité connecté maintenant : une sortie ou un changement d'invité l'écarte aussitôt.
  const using = use.status === 'on' && use.at.identity === identityEpoch;
  const visible = notebook?.visible ?? false;
  const profileEpoch = notebook?.profileEpoch ?? 0;
  // Profil modifié ou désactivé dans Mon carnet, retour sur « Me conseiller » ou au premier plan : relu.
  useEffect(() => {
    // Relecture asynchrone (jamais d'état modifié pendant l'effet lui-même).
    if (using && visible) void Promise.resolve().then(() => loadProfile('refresh'));
  }, [using, visible, profileEpoch, loadProfile]);
  useEffect(() => {
    if (!using) return;
    const onVisible = () => {
      if (document.visibilityState === 'visible') void loadProfile('refresh');
    };
    document.addEventListener('visibilitychange', onVisible);
    return () => document.removeEventListener('visibilitychange', onVisible);
  }, [using, loadProfile]);
  // Profil activé par défaut s'il est disponible (décision 0066) : lu une fois par invité et par état du profil, jamais
  // sans carnet ouvert ici, ni après « Sans préférence de profil ». Encore vide, il est relu en revenant ici.
  const holder = notebook?.identityRef ?? null;
  const tried = useRef<string | null>(null);
  useEffect(() => {
    if (!visible || holder === null || using || declined === identityEpoch) return;
    const key = `${holder}:${identityEpoch}:${profileEpoch}`;
    if (tried.current === key && !empty.current) return;
    tried.current = key;
    void Promise.resolve().then(() => {
      setAdjusted(NONE);
      setProfileOnly(false);
      setExplore(false);
      void loadProfile('auto');
    });
  }, [visible, holder, using, declined, identityEpoch, profileEpoch, loadProfile]);
  // « Me conseiller selon mes goûts » : le geste vaut choix du profil, même écarté plus tôt. L'IA n'est jamais lancée d'ici.
  const advise = notebook?.adviseEpoch ?? 0;
  const advised = useRef(0);
  useEffect(() => {
    if (!visible || advise === advised.current) return;
    advised.current = advise;
    void Promise.resolve().then(() => {
      setAsked(false);
      setDeclined(null);
      setExplore(false);
      void loadProfile('ask');
    });
  }, [visible, advise, loadProfile]);
  const mode: ProfileMode = active || use.status === 'loading' ? (explore ? 'explore' : 'profile') : 'none';
  const chooseMode = (next: ProfileMode) => {
    setExplore(next === 'explore');
    if (next === 'none') {
      setDeclined(identityEpoch);
      latest.current++; // une relecture encore en cours ne doit pas réactiver le profil
      setUse({ status: 'off' });
    } else if (!active) {
      setDeclined(null);
      void loadProfile('ask');
    }
  };
  const setAxis = (key: string, v: Level | undefined) => {
    if (active) return setAdjusted({ ...adjusted, [key]: v ?? null });
    const axes = { ...prefs.axes };
    if (v === undefined) delete axes[key];
    else axes[key] = v;
    onChange({ ...prefs, axes });
  };
  const sourceOf = (key: string): 'profile' | 'manual' | undefined => {
    if (!active) return undefined;
    if (wanted.axes[key] !== undefined || (!explore && adjusted[key] === null && activeAxes[key] !== undefined)) return 'manual';
    return !explore && activeAxes[key] !== undefined ? 'profile' : undefined;
  };
  // Tous les axes visibles d'office (mandat du 27.12), les principaux en tête.
  const ordered = [...catalog.axes.filter((a) => MAIN_AXES.includes(a.key)), ...catalog.axes.filter((a) => !MAIN_AXES.includes(a.key))];
  const touched = prefs.text !== '' || prefs.category !== null || Object.keys(wanted.axes).length > 0 || (active !== null && Object.keys(adjusted).length > 0);

  // Partage du profil coupé : il sert toujours ici, mais ses goûts ne partent pas (décision 0081). Le serveur revérifie.
  const tastes = use.status === 'on' && use.shared ? [applied?.axes ?? {}, ...Object.values(applied?.byType ?? {})] : [];
  const withTastes = tastes.some((l) => Object.keys(l).length > 0);
  const askable = prefs.text.trim().length >= 3 || prefs.category !== null || Object.keys(wanted.axes).length > 0 || withTastes;
  // Formulaire, puis résultats (décision 0097) : un seul bouton. Rien n'est proposé, ni demandé à l'IA, avant ce geste.
  const top = useRef<HTMLElement>(null);
  useEffect(() => {
    if (!asked) return;
    top.current?.focus({ preventScroll: true });
    window.scrollTo({ top: 0 });
  }, [asked]);
  /** Sélection locale d'abord, puis affinée par le moteur s'il est déjà autorisé : même geste, une seule liste. */
  const submit = () => {
    setAsked(true);
    if (!catalog.ai_advisor || gate !== 'ok' || !askable || answer !== null) return;
    void sommelier.ask({ text: prefs.text, category: prefs.category, axes: wanted.axes, ...(withTastes ? { profile: true, skip: Object.keys(adjusted), explore } : {}) }, withTastes ? (notebook?.identityRef ?? null) : null);
  };
  const refined = Object.keys(wanted.axes).length;
  const summary = [
    prefs.text.trim() && `« ${prefs.text.trim()} »`,
    catalog.categories.find((c) => c.key === prefs.category)?.label,
    active && MODES[mode][0],
    refined > 0 && `${refined} arôme${refined > 1 ? 's' : ''} précisé${refined > 1 ? 's' : ''}`,
  ].filter(Boolean);
  const unavailable = (
            <div className="notice" role="status" data-testid="conseil-indisponible">
              <p>Je n’arrive pas à vérifier la carte pour l’instant : mes suggestions reviennent dès que la connexion le permet.</p>
              <button type="button" className="btn" onClick={onRetryGate}>
                Réessayer
              </button>
            </div>
  );
  const listOf = (list: Advice[]) => <AdviceList key={list.map((a) => a.bottle.id).join()} list={list} ids={list.map((a) => a.bottle.id)} onOpen={onOpen} compare={compare} />;

  // Dégustation à l'aveugle en cours (lot 6e-2) : aucune suggestion, pour ne rien dévoiler ni gâcher la surprise.
  if (catalog.advisor_paused) {
    return (
      <div className="advisor">
        <div className="hero">
          <h1 className="card-title">
            Me <span>conseiller</span>
          </h1>
        </div>
        <p className="notice" role="status" data-testid="conseil-en-pause">
          Une dégustation à l’aveugle est en cours : je reviens te conseiller juste après. Bonne découverte !
        </p>
      </div>
    );
  }

  return (
    <div className="advisor">
      <div className="hero">
        <h1 className="card-title">
          Me <span>conseiller</span>
        </h1>
        {!asked && <p className="muted">Trouve une bouteille selon tes envies et tes goûts.</p>}
      </div>

      {asked && (
        <div className="advisor-asked" data-testid="demande-resumee">
          <p>
            <span className="kicker">Ta demande</span>
            {summary.join(' · ') || 'Sans préférence particulière'}
          </p>
          <button type="button" className="link-button" onClick={() => setAsked(false)}>
            Modifier ma demande
          </button>
        </div>
      )}
      <div>
        <form
          hidden={asked}
          className="advisor-prefs"
          role="search"
          aria-label="Mes préférences"
          onSubmit={(e) => {
            e.preventDefault();
            submit();
          }}
        >
          <label className="field">
            <span>Ton envie</span>
            <input
              type="search"
              value={prefs.text}
              onChange={(e) => onChange({ ...prefs, text: e.target.value })}
              placeholder="Ex. fruité, sans tourbe"
              autoComplete="off"
            />
          </label>
          <label className="field">
            <span>Type de spiritueux</span>
            <select className={prefs.category ? 'chosen' : undefined} value={prefs.category ?? ''} onChange={(e) => onChange({ ...prefs, category: e.target.value || null })}>
              <option value="">Tous</option>
              {catalog.categories.map((c) => (
                <option key={c.key} value={c.key}>
                  {c.label}
                </option>
              ))}
            </select>
          </label>
          {notebook && (
            <div className="advisor-profile" data-testid="advisor-profile">
              <fieldset className="advisor-modes" disabled={use.status === 'loading'}>
                <legend>Selon tes goûts</legend>
                {(Object.keys(MODES) as ProfileMode[]).map((key) => (
                  <label key={key} className={`advisor-mode${key === 'none' ? ' advisor-mode-none' : ''}${mode === key ? ' on' : ''}`}>
                    <input type="radio" name="profil-usage" value={key} checked={mode === key} onChange={() => chooseMode(key)} />
                    <span>
                      <span className="advisor-mode-name">{MODES[key][0]}</span>
                      {MODES[key][1] && <span className="muted small">{MODES[key][1]}</span>}
                    </span>
                  </label>
                ))}
              </fieldset>
              {(use.status === 'empty' || (use.status === 'on' && active !== null && use.axes === 0)) && (
                <p className="muted small">Ton profil gustatif est encore vide : note quelques bouteilles pour l’étoffer.</p>
              )}
              {active && use.status === 'on' && use.axes > 0 && (type !== null ? !ownType : Object.keys(active.byType ?? {}).length > 0) && (
                <p className="muted small" data-testid="profil-portee">
                  {type !== null
                    ? `Encore trop peu d’avis en ${catalog.categories.find((c) => c.key === type)?.label ?? 'ce type'} : ton profil général sert d’indication.`
                    : 'Chaque bouteille est comparée à tes goûts pour son type, si tu as assez d’avis.'}
                </p>
              )}
              {use.status === 'login' && (
                <p className="muted" role="status">
                  Ouvre d’abord{' '}
                  <button type="button" className="link-button" onClick={notebook.onCarnet}>
                    Mon carnet
                  </button>{' '}
                  sur cet appareil.
                </p>
              )}
              {use.status === 'withdrawn' && (
                <p className="muted" role="status">
                  Ton profil gustatif n’est plus activé : les suggestions ne s’en servent plus.
                </p>
              )}
              {use.status === 'inactive' && (
                <p className="muted" role="status">
                  Ton profil gustatif n’est pas activé : tu peux l’activer dans{' '}
                  <button type="button" className="link-button" onClick={notebook.onCarnet}>
                    Mon carnet
                  </button>
                  .
                </p>
              )}
              {use.status === 'error' && (
                <p className="muted" role="alert">
                  {use.message}
                </p>
              )}
            </div>
          )}
          {/* Un seul ensemble aromatique, replié (mandat du 31.12) : ses réglages comptent aussi une fois refermé. */}
          <details className="advisor-aromas">
            <summary>
              <Icon name="settings" />
              Plus de critères{refined > 0 && <span className="muted small"> · {refined} précisé{refined > 1 ? 's' : ''}</span>}
            </summary>
            <p className="muted small">Choisis les intensités recherchées. Laisse les autres sur « Peu importe ».</p>
            <div role="group" aria-label="Préférences aromatiques" className="axis-grid">
              {ordered.map((a) => (
                <AxisPicker key={a.key} id={`axe-${a.key}`} label={a.label} value={wanted.axes[a.key] ?? (explore ? undefined : shownAxes?.[a.key])} source={sourceOf(a.key)} onChange={(v) => setAxis(a.key, v)} />
              ))}
            </div>
          </details>
          {touched && (
            <button
              type="button"
              className="link-button advisor-reset"
              onClick={() => {
                onChange(active ? { ...EMPTY_PREFS, axes: prefs.axes } : EMPTY_PREFS);
                setAdjusted(NONE);
                setProfileOnly(active !== null);
              }}
            >
              Réinitialiser
            </button>
          )}
          <button type="submit" className="btn btn-primary advisor-go" data-testid="me-conseiller" disabled={gate === 'checking' || sommelier.busy}>
            Me conseiller
          </button>
          <p className="muted advisor-hint">
            Ton envie peut nommer une saveur, une origine, une bouteille, ou écarter : « sans tourbe ».
          </p>
          <Icon name="bow" className="charles-bow advisor-bow" />
        </form>

        {gate === 'failed' && !asked && unavailable}
        {asked && <section ref={top} tabIndex={-1} className="advisor-results" aria-live="polite" aria-label="Suggestions" aria-busy={gate === 'checking' || sommelier.busy}>
          {compare && compare.selected.length > 1 && gate === 'ok' && (
            <button type="button" className="btn advisor-compare-go" onClick={compare.onCompare}>
              Comparer les {compare.selected.length} bouteilles choisies
            </button>
          )}
          {gate === 'ok' && sommelier.busy ? (
            <p className="muted advisor-wait" role="status">
              <Icon name="bow" className="charles-bow" />
              {CHARLES} choisit parmi les bouteilles de la carte…
            </p>
          ) : gate === 'checking' ? (
            <p className="muted" data-testid="conseil-verification">
              Un instant…
            </p>
          ) : gate === 'failed' ? (
            unavailable
          ) : (
            <>
          {sommelier.error && catalog.ai_advisor && (
            <p className="notice" role="status" data-testid="repli-ia">
              {sommelier.error} Voici les suggestions calculées sur la carte, sans IA.
            </p>
          )}
          {answer && !answer.live && (
            <p className="notice" role="status" data-testid="repli-ia">
              {CHARLES} n’a pas pu répondre : voici les suggestions calculées sur la carte, sans IA.{answer.engine_note ? ` ${answer.engine_note}` : ''}
            </p>
          )}
          {picks && picks.length === 0 && (
            <p className="notice" role="status" data-testid="repli-ia">
              {CHARLES} n’a rien trouvé qui respecte tous tes critères : voici les suggestions calculées sur la carte, sans IA.
            </p>
          )}
          {picks && picks.length > 0 ? (
            <div data-testid="conseils-ia">
              <div className="advisor-by">
                <Icon name="bow" className="charles-bow" />
                <div>
                  <h2>{CHARLES} te recommande</h2>
                  <p className="muted small" role="status">
                    Conseil affiné. {answer?.source}
                  </p>
                </div>
              </div>
              {listOf(picks)}
            </div>
          ) : (
            <>
          <div className="advisor-by" data-testid="conseil-local">
            <div>
              <h2>Suggestions de la carte</h2>
              <p className="muted small">Conseil sans IA{catalog.ai_advisor_paused ? ` : ${CHARLES} est en pause` : ''}.</p>
            </div>
          </div>
          {result.ignoredWords.length > 0 && (
            <p className="muted" role="note">
              Non pris en compte : {result.ignoredWords.map((w) => `« ${w} »`).join(', ')} (aucune bouteille de la carte n’y correspond).
            </p>
          )}
          {result.unusableExclusions.length > 0 && (
            <p className="muted" role="note">
              Exclusion non vérifiable : {result.unusableExclusions.map((w) => `« ${w} »`).join(', ')} n’apparaît dans aucune fiche ; les suggestions ne
              garantissent pas son absence.
            </p>
          )}
          {!result.neutral &&
            result.results.length > 0 && (
              <p className="muted">
                {result.results.length} suggestion{result.results.length > 1 ? 's' : ''} sur {result.considered} bouteille{result.considered > 1 ? 's' : ''}
                {result.excluded ? `, dont ${result.excluded} écartée${result.excluded > 1 ? 's' : ''} par tes exclusions` : ''}
                {result.results.length === MAX_RESULTS ? ' (les plus proches)' : ''}.
              </p>
            )}
          {result.results.length === 0 ? (
            <div className="notice advisor-empty" role="status">
              <p>Aucune bouteille de la carte ne correspond vraiment à ces préférences.</p>
              <p className="muted">
                {result.nearby.length > 0
                  ? 'Voici les plus proches, juste en dessous.'
                  : 'Essaie d’assouplir une préférence, de retirer une exclusion ou de choisir « Tous » les types.'}
              </p>
            </div>
          ) : (
            listOf(result.results)
          )}
          {result.nearby.length > 0 && (
            <details className="advisor-nearby" open={result.results.length === 0} data-testid="conseil-proches">
              <summary className="advisor-nearby-title">Proches aussi de ton envie ({result.nearby.length})</summary>
              <p className="muted">À un niveau près sur tes préférences d’arômes.</p>
              {listOf(result.nearby)}
            </details>
          )}
            </>
          )}
            </>
          )}
          {compare && compare.selected.length < 2 && gate === 'ok' && !sommelier.busy && <p className="muted small">Sélectionne deux bouteilles ou plus pour les comparer.</p>}
        </section>}
      </div>
    </div>
  );
}
