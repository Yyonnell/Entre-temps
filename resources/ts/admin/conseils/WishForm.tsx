import { useEffect, useRef, useState } from 'react';
import { CHARLES } from '../../shared/charles';
import { HttpError, httpMessage, requestJson } from '../../shared/http';
import { Icon } from '../../shared/Icon';
import { LiveAiNote, useLiveAi } from '../ia/live';
import { readLabels } from '../collection/labels';
import { offerUrl } from './offer';
import { bottlePrice, number } from './offerForm';
import { exploitable } from './offerResult';
import { type Asked, type Enriched, type Idea, base, body, enrich, fromLabel, sendPhoto } from './wish';

const EMPTY = { name: '', bottle: '', category: '', price: '', note: '' };
/** Deux demandes à l'IA au plus par envie, photo comprise. */
const CALLS = 2;

interface Shot {
  file: File;
  url: string;
  /** Bouteille détourée sur cet appareil ; `null` tant que ce n'est pas fait ou si le détourage est douteux. */
  cut: string | null;
  mask: Blob | null;
  state: 'encours' | 'fait' | 'sans';
}

/** Bouteille proposée au choix : celles d'une page (avec leur prix) ou d'une réponse de l'IA, alors déjà décrite (`found`). */
interface Choice {
  name: string;
  price?: number | null;
  volume?: number | null;
  found?: Enriched;
}

/**
 * Ajout d'une envie (décision 0098) : photo, nom ou lien marchand. « Ajouter avec Charles » cherche la bouteille comme dans
 * « Conseils d'achat » ; « Ajouter sans IA » ne demande que le nom. Une recherche sans résultat garde toute la saisie.
 */
export function WishForm({ categories, onAdded }: { categories: { slug: string; name: string }[]; onAdded: (id: string | null, message: string) => void }) {
  const live = useLiveAi();
  const [f, setF] = useState(EMPTY);
  const [shot, setShot] = useState<Shot | null>(null);
  const [back, setBack] = useState<File | null>(null);
  const [step, setStep] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [duplicate, setDuplicate] = useState<{ text: string; retry: () => void } | null>(null);
  const [choices, setChoices] = useState<Choice[] | null>(null);
  /** Demandes encore permises pour cette envie : jamais réarmé par un choix, un échec ou un nom corrigé. */
  const calls = useRef(CALLS);
  /** Dernier geste de l'hôte : un choix le prolonge, il ne change jamais « sans IA » en « avec ». */
  const withAi = useRef(false);
  /** Recherche aboutie dont l'enregistrement a échoué : reprise telle quelle. */
  const kept = useRef<{ of: string; found: Enriched } | null>(null);
  /** Étiquette déjà lue pour ces photos. */
  const label = useRef<Pick<Asked, 'label' | 'abv' | 'category'> | null>(null);
  const alive = useRef(true);
  useEffect(() => {
    alive.current = true;
    return () => void (alive.current = false);
  }, []);
  useEffect(() => () => void (shot && URL.revokeObjectURL(shot.url)), [shot?.url]); // eslint-disable-line react-hooks/exhaustive-deps

  const url = offerUrl(f.name);
  const name = (url ? f.bottle : f.name).trim();
  const busy = step !== null;
  const set = (patch: Partial<typeof EMPTY>) => {
    setF({ ...f, ...patch });
    setDuplicate(null);
    setChoices(null);
    setError(null);
  };
  const restart = () => {
    calls.current = CALLS;
    label.current = null;
    kept.current = null;
    setChoices(null);
  };
  /** Champ vidé, ou passage à un autre lien : une autre envie commence. Un nom corrigé reste la même. */
  const rename = (next: string) => {
    if (next.trim() === '' || offerUrl(next) !== url) restart();
    set({ name: next, bottle: '' });
  };

  const choose = (file: File) => {
    restart();
    setDuplicate(null);
    setError(null);
    const at = URL.createObjectURL(file);
    setShot({ file, url: at, cut: null, mask: null, state: 'encours' });
    // Détourage sur cet appareil : la photo entière reste s'il n'aboutit pas.
    void (async () => {
      try {
        const { previewCutout } = await import('../detourage/preview');
        const made = await previewCutout(file, at);
        if (!alive.current) return;
        setShot((s) => (s?.url === at ? { ...s, cut: URL.createObjectURL(made.blob), mask: made.mask, state: 'fait' } : s));
      } catch {
        if (alive.current) setShot((s) => (s?.url === at ? { ...s, state: 'sans' } : s));
      }
    })();
  };
  const files = (e: React.ChangeEvent<HTMLInputElement>, take: (f: File) => void) => {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (file) take(file);
  };

  const price = () => {
    const p = number(f.price);
    if (p !== null && !(p >= 0)) throw new Error('Prix illisible : indiquez un montant en francs, par exemple 80.');
    return p;
  };
  const save = async (found: Enriched | null, known: { name: string; price: number | null; volume: number | null }, check: boolean) => {
    setStep('Enregistrement…');
    const seen = price() ?? known.price;
    let idea: Idea;
    try {
      ({ idea } = await requestJson<{ idea: Idea }>('POST', base, {
        ...(found ? body(found) : { name: known.name, category: f.category || null }),
        price_chf: seen,
        price_volume_cl: seen !== null && f.price.trim() === '' ? known.volume : null,
        reference_url: url,
        note: f.note.trim() || null,
        verifier: check,
      }));
    } catch (e) {
      if (!(e instanceof HttpError && e.status === 409)) throw e;
      // Ce qui a été trouvé est gardé : « Ajouter quand même » ne refait aucune recherche.
      setDuplicate({ text: String(e.body.message), retry: () => void run(() => save(found, known, false)) });
      return;
    }
    let text = `« ${idea.name} » ajoutée à votre liste.`;
    if (shot) {
      try {
        await sendPhoto(idea.id, shot.file, shot.mask);
      } catch (e) {
        text = `« ${idea.name} » ajoutée, mais sa photo n’a pas pu être envoyée (${httpMessage(e, 'réessayez depuis son détail')}).`;
      }
    }
    onAdded(found ? idea.id : null, text);
  };
  const run = async (task: () => Promise<void>) => {
    setError(null);
    setDuplicate(null);
    setStep('Un instant…');
    try {
      await task();
    } catch (e) {
      setError(e instanceof HttpError ? httpMessage(e, 'Ajout impossible. Réessayez.') : e instanceof Error && !(e instanceof TypeError) ? e.message : 'Ajout impossible. Réessayez.');
    } finally {
      if (alive.current) setStep(null);
      live.refresh();
    }
  };

  /** Page du marchand, sans IA : le nom et le prix qu'elle écrit. */
  const readLink = async (address: string): Promise<{ name: string | null; price: number | null; volume: number | null }> => {
    setStep('Lecture de l’offre…');
    type Item = { name: string; bottle?: string; price_chf: number | null; volume_cl: number | null; abv: number | null; bundle: boolean };
    const r = await requestJson<{ offer: { sure?: boolean; items: Item[] } | null; message?: string; guess?: string | null }>('POST', '/gestion/api/conseils/offre/lien', { url: address }).catch(() => ({ offer: null, guess: null }));
    const only = r.offer?.items.length === 1 ? r.offer.items[0]! : null;
    if (r.offer && !only) {
      setChoices(r.offer.items.map((i) => ({ name: i.bottle ?? i.name, price: bottlePrice(i), volume: i.volume_cl })));
      throw new Error('Cette page présente plusieurs bouteilles : choisissez la vôtre.');
    }
    const title = only ? (only.bottle ?? only.name) : null;
    if (title && (r.offer?.sure !== false || exploitable(title))) return { name: title, price: bottlePrice(only!), volume: only!.volume_cl };
    setF((v) => ({ ...v, bottle: title ?? r.guess ?? '' }));
    throw new Error('Cette page ne nomme pas la bouteille avec certitude : vérifiez son nom, puis recommencez.');
  };
  const read = async () => (url && !name ? readLink(url) : { name: name || null, price: null, volume: null });

  const simple = (picked?: Choice) =>
    run(async () => {
      withAi.current = false;
      price();
      const known = picked ? { name: picked.name, price: picked.price ?? null, volume: picked.volume ?? null } : await read();
      if (!known.name) throw new Error('Sans IA, indiquez le nom de la bouteille.');
      await save(null, { ...known, name: known.name }, true);
    });
  const withCharles = (picked?: Choice) =>
    run(async () => {
      withAi.current = true;
      price();
      const known = picked ? { name: picked.name, price: picked.price ?? null, volume: picked.volume ?? null } : await read();
      if (picked?.found) {
        kept.current = { of: picked.name, found: picked.found };
        await save(picked.found, { ...known, name: picked.name }, true);
        return;
      }
      let of = known.name;
      if (shot && !label.current && calls.current > 0) {
        setStep('Lecture de l’étiquette…');
        calls.current--;
        const seen = fromLabel(await readLabels(shot.file, back, ''));
        label.current = { label: seen.label, abv: seen.abv, category: seen.category };
        if (!of && seen.choose.length > 0) {
          setChoices(seen.choose.map((c) => ({ name: c })));
          throw new Error('Plusieurs bouteilles possibles : choisissez la vôtre.');
        }
        of ??= seen.name;
      }
      if (!of) throw new Error('Étiquette illisible : indiquez le nom de la bouteille, ou reprenez la photo de plus près.');
      if (kept.current?.of === of) {
        await save(kept.current.found, { ...known, name: kept.current.found.name }, true);
        return;
      }
      if (calls.current <= 0) throw new Error('Les deux demandes de cette envie sont utilisées. Votre saisie est gardée : vous pouvez l’ajouter sans IA.');
      setStep('Recherche de la bouteille, de son goût et de son histoire…');
      const before = calls.current;
      calls.current = 0;
      const r = await enrich({ name: of, category: f.category || label.current?.category || null, link: url, abv: label.current?.abv, label: label.current?.label }, Boolean(live.state?.web), before);
      calls.current = r.left;
      if ('failed' in r) {
        if (!name) setF((v) => (offerUrl(v.name) ? { ...v, bottle: of } : { ...v, name: of }));
        throw new Error(`${r.failed} Votre saisie est gardée : vous pouvez l’ajouter sans IA.`);
      }
      if ('choose' in r) {
        setChoices(r.choose.map((found) => ({ name: found.name, found })));
        throw new Error('Plusieurs bouteilles possibles : choisissez la vôtre.');
      }
      kept.current = { of, found: r.done };
      await save(r.done, { ...known, name: r.done.name }, true);
    });

  const ready = name !== '' || url !== null || shot !== null;
  return (
    <form
      className="wish-form"
      aria-labelledby="envies-titre"
      onSubmit={(e) => {
        e.preventDefault();
        void (live.active ? withCharles() : simple());
      }}
    >
      <label className="field">
        <span>Nom de la bouteille ou lien marchand</span>
        <input value={f.name} maxLength={500} placeholder="Nom ou adresse du site" autoCapitalize="none" autoComplete="off" onChange={(e) => rename(e.target.value)} />
      </label>
      {url && (f.bottle !== '' || error) && (
        <label className="field">
          <span>Nom de la bouteille</span>
          <input value={f.bottle} maxLength={200} onChange={(e) => set({ bottle: e.target.value })} />
        </label>
      )}
      {shot ? (
        <div className="offer-card wish-photo" data-testid="envie-photo">
          <span className="offer-photo">
            <img src={shot.cut ?? shot.url} alt={shot.cut ? 'Bouteille détourée' : 'Photo choisie'} />
          </span>
          <div>
            <strong>Photo de la bouteille</strong>
            <p className="origin" role="status">
              {shot.state === 'encours' ? 'Détourage sur cet appareil…' : shot.state === 'fait' ? 'Photo ajoutée, bouteille détourée' : 'Photo ajoutée, entière'}
            </p>
            <p className="wish-photo-actions">
              <label className="link-button">
                Remplacer
                <input type="file" className="sr-only" accept="image/jpeg,image/png,image/webp" disabled={busy} onChange={(e) => files(e, choose)} />
              </label>
              <button type="button" className="link-button muted" disabled={busy} onClick={() => ((label.current = null), setChoices(null), setShot(null), setBack(null))}>
                Retirer
              </button>
            </p>
            <label className="link-button">
              {back ? 'Contre-étiquette ajoutée · remplacer' : '+ Contre-étiquette (facultatif)'}
              <input type="file" className="sr-only" accept="image/jpeg,image/png,image/webp" disabled={busy} onChange={(e) => files(e, (file) => ((label.current = null), setChoices(null), setBack(file)))} />
            </label>
          </div>
        </div>
      ) : (
        <label className="btn btn-primary fiche-wide">
          <Icon name="camera" className="btn-icon" /> Prendre ou choisir une photo
          <input type="file" className="sr-only" accept="image/jpeg,image/png,image/webp" disabled={busy} onChange={(e) => files(e, choose)} />
        </label>
      )}
      <label className="field">
        <span>Prix vu (CHF, facultatif)</span>
        <input inputMode="decimal" placeholder="Automatique si disponible" value={f.price} onChange={(e) => set({ price: e.target.value })} />
      </label>
      <details className="offer-card advice-more">
        <summary>Type et autres précisions</summary>
        <label className="field">
          <span>Type (facultatif)</span>
          <select value={f.category} onChange={(e) => set({ category: e.target.value })}>
            <option value="">Non précisé</option>
            {categories.map((c) => (
              <option key={c.slug} value={c.slug}>
                {c.name}
              </option>
            ))}
          </select>
        </label>
      </details>
      <label className="field">
        <span>Commentaire (facultatif)</span>
        <textarea rows={3} maxLength={2000} value={f.note} onChange={(e) => set({ note: e.target.value })} />
      </label>
      {choices && (
        <div className="offer-card" data-testid="envie-choix">
          <p>Laquelle est-ce ?</p>
          <ul className="plain-list">
            {choices.map((c) => (
              <li key={c.name}>
                <button
                  type="button"
                  className="btn"
                  disabled={busy}
                  onClick={() => {
                    setChoices(null);
                    setError(null);
                    setF((v) => (offerUrl(v.name) ? { ...v, bottle: c.name } : { ...v, name: c.name }));
                    void (withAi.current && live.active ? withCharles(c) : simple(c));
                  }}
                >
                  {c.name}
                </button>
              </li>
            ))}
          </ul>
          <p className="muted small">Aucune de celles-ci : écrivez son nom plus haut.</p>
        </div>
      )}
      {error && <p className="notice" role="alert">{error}</p>}
      {duplicate && (
        <p className="notice" role="alert">
          {duplicate.text}{' '}
          <button type="button" className="btn-link" disabled={busy} onClick={duplicate.retry}>
            Ajouter quand même
          </button>
        </p>
      )}
      {busy && (
        <p className="muted small" role="status" data-testid="envie-etape">
          {step}
        </p>
      )}
      {live.active && (
        <>
          <section className="offer-card offer-verdict" aria-label={`Enrichir avec ${CHARLES}`}>
            <h2 className="with-bow">
              <Icon name="bow" className="charles-bow" />
              Enrichir avec {CHARLES}
            </h2>
            <p>Identification, profil gustatif, sources et avis selon vos goûts.</p>
            <p className="muted small">Avec IA · selon les limites du budget, deux demandes au plus</p>
          </section>
          <button type="submit" className="btn btn-primary fiche-wide" disabled={busy || !ready || shot?.state === 'encours'}>
            Ajouter avec {CHARLES}
          </button>
        </>
      )}
      <button type="button" className={live.active ? 'btn fiche-wide' : 'btn btn-primary fiche-wide'} disabled={busy || !ready || shot?.state === 'encours'} onClick={() => void simple()}>
        Ajouter sans IA
      </button>
      <p className="muted small">Sans IA, indiquez le nom de la bouteille.</p>
      <LiveAiNote state={live.state} />
    </form>
  );
}
