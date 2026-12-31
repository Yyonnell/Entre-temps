import { useMemo, useState } from 'react';
import { isGuestChanged, isPending, notebookApi, notebookData, notebookError, opinionLabel, type Identity, type NotebookData, type TastingInput } from './notebook';
import { putDraft, setDraftFavorite, useDrafts } from './drafts';
import { localOps, remoteOps } from './notebookOps';
import { shareDraft, visibility } from './reviews';
import { ShareReview } from './ShareReview';
import { TastingForm } from './TastingForm';
import type { PublicBottle, RefItem } from './types';
import { unfinished } from './unfinished';

const formatDate = (iso: string) => new Date(`${iso}T12:00:00`).toLocaleDateString('fr-CH', { day: 'numeric', month: 'long', year: 'numeric' });

/**
 * Zone « Mon carnet » en bas de la fiche (CDC §3.2) : favori et « J'ai dégusté ». Sans compte, tout est gardé sur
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
  onHistory,
}: {
  /** « Mes évaluations » de cette bouteille, par-dessus la fiche. */
  onHistory: () => void;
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
  const [lastKey, setLastKey] = useState<string | null>(null);
  const drafts = useDrafts();
  const signedIn = identity?.identified === true;

  const mine = useMemo(
    () => [
      ...drafts.tastings.filter((t) => t.bottle === bottle.id).map((t) => ({ ...t, id: t.key, tastedOn: t.tasted_on, event: null, local: true })),
      ...(data?.tastings ?? []).filter((t) => t.bottle.id === bottle.id).map((t) => ({ ...t, local: false })),
    ],
    [drafts, data, bottle.id],
  );
  const tasted = mine.filter((t) => !('planned' in t && t.planned)).length;
  const waiting = mine.filter(isPending);
  const target = mine.find((t) => t.id === completing);
  const favorite = drafts.favorites.some((f) => f.id === bottle.id) || (data?.favorites ?? []).some((f) => f.bottle.id === bottle.id);
  const last = drafts.tastings.find((t) => t.key === lastKey);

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
        setLastKey(key);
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
      if (target.local) setLastKey(target.id);
      unfinished.forget(`carnet:${target.id}`);
      setCompleting(null);
      setMessage('Avis enregistré.');
      await ops.reload();
    });

  return (
    <section className="fiche-section notebook-zone" aria-labelledby="carnet-fiche" data-section="carnet">
      <h2 id="carnet-fiche">Mon carnet</h2>
      {mine.length > 0 && (
        <ul className="notebook-mine">
          {mine.slice(0, 3).map((t) => (
            <li key={t.id}>
              {formatDate(t.tastedOn)} · {opinionLabel(t)}
              {t.event ? ` · ${t.event}` : ''}
            </li>
          ))}
        </ul>
      )}
      {tasted > 0 && (
        <button type="button" className="btn" onClick={onHistory}>
          Mes évaluations ({tasted})
        </button>
      )}
      {!editing && !target && (
        <div className="notebook-actions">
          <button className="btn" type="button" aria-pressed={favorite} disabled={busy} onClick={() => void toggleFavorite()}>
            {favorite ? '♥ Favori' : '♡ Ajouter aux favoris'}
          </button>
          {waiting.slice(0, 2).map((t) => (
            <button key={t.id} className="btn btn-primary" type="button" disabled={busy} onClick={() => setCompleting(t.id)}>
              Évaluer · {t.event ?? formatDate(t.tastedOn)}
            </button>
          ))}
          <button className={waiting.length > 0 ? 'btn' : 'btn btn-primary'} type="button" disabled={busy} onClick={() => setEditing(true)}>
            {waiting.length > 0 ? 'Autre dégustation' : 'J’ai dégusté'}
          </button>
        </div>
      )}
      {target && (
        <TastingForm
          key={target.id}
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
      {message && (
        <p className="notebook-message" role="status">
          {message}
        </p>
      )}
      {!signedIn && last && <ShareReview key={last.key} draft={last} />}
      {!signedIn && (drafts.tastings.length > 0 || drafts.favorites.length > 0) && (
        <p className="muted notebook-local">
          Ton carnet reste dans ce navigateur : effacer ses données les supprime.{' '}
          <button type="button" className="link" onClick={onSave}>
            Sauvegarder mes dégustations
          </button>
        </p>
      )}
    </section>
  );
}
