import { useEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Icon } from '../shared/Icon';
import { EvaluationSummary } from './Evaluations';
import { isGuestChanged, isPending, notebookApi, notebookData, notebookError, type Identity, type NotebookData, type Tasting, type TastingInput } from './notebook';
import { draftsAsNotebook, putDraft, setDraftFavorite, useDrafts, type Draft } from './drafts';
import { localOps, remoteOps, useNotebookRun } from './notebookOps';
import { shareDraft, visibility } from './reviews';
import { ShareReview } from './ShareReview';
import { TastingCard } from './TastingCard';
import { TastingForm } from './TastingForm';
import type { PublicBottle, RefItem } from './types';
import { unfinished } from './unfinished';

/** Évaluations montrées d'emblée ; les plus anciennes se déplient. */
const SHOWN = 3;

type Mine = Tasting & { local: boolean };

/**
 * « Mon carnet » dans la fiche (CDC §3.2, décision 0097) : favori et « J'ai dégusté » près du nom, puis ses évaluations. Sans compte, tout est gardé sur
 * l'appareil, sans écran d'identification (décision 0056) ; identifié, tout va dans le carnet.
 */
export function NotebookZone({
  bottle,
  families,
  axes,
  identity,
  data,
  onIdentity,
  onData,
  onStale,
  onSave,
  onNotice,
  slot,
  jump,
}: {
  onNotice: (text: string) => void;
  /** Emplacement des actions, près du nom. */
  slot: HTMLElement | null;
  /** Ouverte sur ses évaluations. */
  jump: boolean;
  onStale: () => void;
  /** Ouvre Mon carnet pour s'inscrire ou se connecter. */
  onSave: () => void;
  bottle: PublicBottle;
  families: RefItem[];
  axes: RefItem[];
  identity: Identity | null;
  data: NotebookData | null;
  onIdentity: (i: Identity) => void;
  onData: (d: NotebookData) => void;
}) {
  // Saisie laissée en cours sur cette bouteille : retrouvée telle quelle, avec sa clé d'enregistrement.
  // La clé est la même pour toutes les relances (réponse perdue, identification), jusqu'au succès confirmé ou à
  // l'annulation. Aucun doublon possible.
  const draftKey = `fiche:${bottle.id}`;
  const [editing, setEditing] = useState(() => unfinished.has(draftKey));
  /** Dégustation encore à évaluer, complétée d'ici ; sinon la saisie en crée une nouvelle. */
  const [completing, setCompleting] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<string | null>(null);
  const drafts = useDrafts();
  const signedIn = identity?.identified === true;

  const ref = identity?.identified ? identity.ref : null;
  const changes = useNotebookRun(ref === null ? localOps : remoteOps(ref, onData), onStale, onNotice);
  const [correcting, setCorrecting] = useState<string | null>(null);
  const [all, setAll] = useState(false);
  const familyLabel = useMemo(() => new Map(families.map((f) => [f.key, f.label])), [families]);

  const mine = useMemo<Mine[]>(
    () =>
      [
        ...draftsAsNotebook(drafts, [bottle]).tastings.map((t) => ({ ...t, local: true })),
        ...(data?.tastings ?? []).map((t) => ({ ...t, local: false })),
      ]
        .filter((t) => t.bottle.id === bottle.id)
        .sort((a, b) => b.tastedOn.localeCompare(a.tastedOn)),
    [drafts, data, bottle],
  );
  const tasted = mine.filter((t) => !t.planned).length;
  const waiting = mine.filter(isPending);
  const target = mine.find((t) => t.id === completing);
  const favorite = drafts.favorites.some((f) => f.id === bottle.id) || (data?.favorites ?? []).some((f) => f.bottle.id === bottle.id);

  const keepHere = (kept: boolean, done: string) =>
    setMessage(kept ? done : 'Ton navigateur ne permet pas de garder tes dégustations. Crée ton carnet pour les enregistrer.');

  const fail = (e: unknown) => {
    if (isGuestChanged(e)) {
      // Un autre carnet a été ouvert ailleurs dans ce navigateur : rien n'a été écrit ; saisie abandonnée.
      unfinished.forget(draftKey);
      setEditing(false);
      onStale();
    }
    setMessage(notebookError(e));
  };

  /** Repère du carnet identifié ; null sans compte (ou sans réseau : l'appareil garde, le rattachement suivra). */
  const currentRef = async (): Promise<string | null> => {
    if (identity?.identified) return identity.ref;
    if (identity) return null;
    try {
      const me = await notebookApi.me();
      if (me) onIdentity(me);
      return me?.identified ? me.ref : null;
    } catch {
      return null;
    }
  };

  const run = async (action: () => Promise<void>) => {
    setBusy(true);
    setMessage(null);
    try {
      await action();
    } catch (e) {
      fail(e);
    } finally {
      setBusy(false);
    }
  };

  const toggleFavorite = () =>
    run(async () => {
      const ref = await currentRef();
      if (ref === null) {
        keepHere(setDraftFavorite(bottle.id, bottle.name, !favorite), favorite ? 'Retiré de tes favoris.' : 'Favori gardé sur cet appareil.');
        return;
      }
      await notebookData.favorite(ref, bottle.id, !favorite);
      setMessage(favorite ? 'Retiré de tes favoris.' : 'Ajouté à tes favoris.');
      onData(await notebookData.load(ref));
    });

  const saveTasting = (input: TastingInput, key: string) =>
    run(async () => {
      const ref = await currentRef();
      if (ref === null) {
        if (!putDraft({ ...input, key, bottle: bottle.id, name: bottle.name })) return keepHere(false, '');
        // Gardée ici, elle n'est plus inachevée : sinon « Mes évaluations », ouvert pendant l'envoi, la reproposait à saisir.
        unfinished.forget(draftKey);
        const sent = !isPending(input) && (await shareDraft(key));
        setMessage(sent || isPending(input) ? 'Dégustation gardée sur cet appareil.' : 'Dégustation gardée sur cet appareil. L’envoi à tes hôtes n’a pas abouti.');
      } else {
        await notebookData.add(ref, bottle.id, input, key, waiting.length > 0);
        setMessage('Dégustation ajoutée à ton carnet.');
      }
      unfinished.forget(draftKey);
      setEditing(false);
      if (ref !== null) onData(await notebookData.load(ref));
    });

  /** L'entrée d'origine reçoit l'avis : même dégustation, même date, aucun doublon. */
  const complete = (input: TastingInput) =>
    run(async () => {
      if (!target) return;
      const ops = target.local || !identity?.identified ? localOps : remoteOps(identity.ref, onData);
      await ops.update(target.id, input);
      unfinished.forget(`carnet:${target.id}`);
      setCompleting(null);
      setMessage('Avis enregistré.');
      await ops.reload();
    });

  const evaluations = useRef<HTMLElement>(null);
  const toEvaluations = () => evaluations.current?.scrollIntoView({ block: 'start', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
  // Venue du carnet : la fiche s'ouvre sur ses évaluations. Mesuré une fois la fiche en place.
  const [arriving] = useState(jump);
  useEffect(() => {
    if (!arriving) return;
    const t = window.setTimeout(() => evaluations.current?.scrollIntoView({ block: 'start' }), 60);
    return () => window.clearTimeout(t);
  }, [arriving]);

  const card = (t: Mine) => (
    <TastingCard
      key={t.id}
      tasting={t}
      live={bottle}
      within="bottle"
      families={familyLabel}
      axes={axes}
      ops={t.local ? localOps : remoteOps(ref ?? '', onData)}
      run={changes.run}
      busy={changes.busy}
      editing={correcting === t.id}
      onEdit={setCorrecting}
      back="Fiche bouteille"
      footer={t.local && !signedIn && <LocalReview draft={drafts.tastings.find((d) => d.key === t.id)} />}
    />
  );

  return (
    <div className="notebook-zone" data-section="carnet">
      {slot &&
        createPortal(
          <>
            <button className="btn btn-primary" type="button" disabled={busy} onClick={() => (waiting.length > 0 ? setCompleting(waiting[0]!.id) : setEditing(true))}>
              <Icon name="glass" />
              {waiting.length > 0 ? 'Évaluer' : 'J’ai dégusté'}
            </button>
            <button className={favorite ? 'btn on' : 'btn'} type="button" aria-pressed={favorite} disabled={busy} onClick={() => void toggleFavorite()}>
              <Icon name="heart" />
              Favori
            </button>
          </>,
          slot,
        )}
      {message && (
        <p className="notebook-message" role="status">
          {message}
        </p>
      )}
      {tasted > 0 && (
        <button type="button" className="link notebook-jump" onClick={toEvaluations}>
          Mes évaluations ({tasted})
        </button>
      )}
      {mine.length > 0 && (
        <section className="fiche-section" aria-labelledby="mes-evaluations" data-testid="mes-evaluations" ref={evaluations}>
          <h3 id="mes-evaluations">Mes évaluations</h3>
          <EvaluationSummary tastings={mine} />
          <button type="button" className="btn btn-primary notebook-add" disabled={busy} onClick={() => setEditing(true)}>
            Ajouter une dégustation
          </button>
          {changes.error && (
            <p className="carnet-error" role="alert">
              {changes.error}
            </p>
          )}
          <ul className="carnet-list">{mine.slice(0, SHOWN).map(card)}</ul>
          {mine.length > SHOWN && (
            <details className="fiche-more notebook-older" open={all} onToggle={(e) => setAll(e.currentTarget.open)}>
              <summary>Toutes mes dégustations ({mine.length})</summary>
              <ul className="carnet-list">{mine.slice(SHOWN).map(card)}</ul>
            </details>
          )}
        </section>
      )}
      {target && (
        <TastingForm
          key={target.id}
          bottle={bottle}
          name={bottle.name}
          back="Fiche bouteille"
          families={families}
          axes={axes}
          notice={visibility(null, target.local)}
          initial={{ tasted_on: target.tastedOn }}
          submitLabel="Enregistrer"
          busy={busy}
          draftKey={`carnet:${target.id}`}
          onCancel={() => setCompleting(null)}
          onSubmit={(input) => void complete(input)}
        />
      )}
      {editing && (
        <TastingForm
          bottle={bottle}
          name={bottle.name}
          back="Fiche bouteille"
          families={families}
          axes={axes}
          notice={visibility(null, !signedIn)}
          submitLabel={signedIn ? 'Enregistrer dans mon carnet' : 'Enregistrer'}
          busy={busy}
          draftKey={draftKey}
          onCancel={() => setEditing(false)}
          onSubmit={(input) => void saveTasting(input, unfinished.attempt(draftKey))}
        />
      )}
      {!signedIn && (drafts.tastings.length > 0 || drafts.favorites.length > 0) && (
        <p className="muted notebook-local">
          Ton carnet reste dans ce navigateur : effacer ses données les supprime.{' '}
          <button type="button" className="link" onClick={onSave}>
            Sauvegarder mes dégustations
          </button>
        </p>
      )}
    </div>
  );
}

const LocalReview = ({ draft }: { draft: Draft | undefined }) => (draft ? <ShareReview key={draft.key} draft={draft} /> : null);
