import { useMemo, useState } from 'react';
import { isGuestChanged, notebookApi, notebookData, notebookError, RATING_LABELS, type Identity, type NotebookData, type TastingInput } from './notebook';
import { PasswordLogin } from './PasswordLogin';
import { TastingForm } from './TastingForm';
import type { PublicBottle, RefItem } from './types';

type Pending = { kind: 'tasting'; input: TastingInput; key: string } | { kind: 'favorite' };

const formatDate = (iso: string) => new Date(`${iso}T12:00:00`).toLocaleDateString('fr-CH', { day: 'numeric', month: 'long', year: 'numeric' });

/**
 * Zone « Mon carnet » en bas de la fiche (CDC §3.2) : favori et « J'ai dégusté ».
 * L'identification n'est proposée qu'à l'enregistrement ; la saisie est gardée pendant ce temps
 * (en mémoire seulement, jamais sur l'appareil).
 */
export function NotebookZone({
  bottle,
  families,
  identity,
  data,
  onIdentity,
  onData,
  onStale,
}: {
  onStale: () => void;
  bottle: PublicBottle;
  families: RefItem[];
  identity: Identity | null;
  data: NotebookData | null;
  onIdentity: (i: Identity) => void;
  onData: (d: NotebookData) => void;
}) {
  const [editing, setEditing] = useState(false);
  // Clé d'appareil de la saisie en cours : la même pour toutes les relances (réponse perdue,
  // identification), jusqu'au succès confirmé ou à l'annulation. Aucun doublon possible.
  const [attemptKey, setAttemptKey] = useState<string | null>(null);
  const [pending, setPending] = useState<Pending | null>(null);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<string | null>(null);

  const mine = useMemo(() => (data?.tastings ?? []).filter((t) => t.bottle.id === bottle.id), [data, bottle.id]);
  const favorite = (data?.favorites ?? []).some((f) => f.bottle.id === bottle.id);

  const perform = async (p: Pending, ref: string) => {
    if (p.kind === 'tasting') {
      await notebookData.add(ref, bottle.id, p.input, p.key);
      setEditing(false);
      setAttemptKey(null);
      setMessage('Dégustation ajoutée à votre carnet.');
    } else {
      await notebookData.favorite(ref, bottle.id, !favorite);
      setMessage(favorite ? 'Retiré de vos favoris.' : 'Ajouté à vos favoris.');
    }
    setPending(null);
    onData(await notebookData.load(ref));
  };

  const fail = (e: unknown) => {
    if (isGuestChanged(e)) {
      // Un autre carnet a été ouvert ailleurs dans ce navigateur : rien n'a été écrit ; saisie abandonnée.
      setEditing(false);
      setPending(null);
      setAttemptKey(null);
      onStale();
    }
    setMessage(notebookError(e));
  };

  const attempt = async (p: Pending) => {
    setBusy(true);
    setMessage(null);
    try {
      let ref = identity?.identified ? identity.ref : null;
      if (!ref) {
        // Le lien a peut-être été ouvert dans un autre onglet de ce navigateur : on revérifie.
        const me = await notebookApi.me();
        if (!me) return; // réponse dépassée par un changement d'invité : ignorée
        onIdentity(me);
        if (!me.identified) {
          setPending(p);
          return;
        }
        ref = me.ref;
      }
      await perform(p, ref);
    } catch (e) {
      fail(e);
    } finally {
      setBusy(false);
    }
  };

  // Connecté depuis la fiche : la saisie gardée en mémoire est enregistrée aussitôt.
  const identified = async (me: Identity) => {
    onIdentity(me);
    if (!pending || !me.identified) return;
    setBusy(true);
    try {
      await perform(pending, me.ref);
    } catch (e) {
      fail(e);
    } finally {
      setBusy(false);
    }
  };

  return (
    <section className="fiche-section notebook-zone" aria-labelledby="carnet-fiche" data-section="carnet">
      <h2 id="carnet-fiche">Mon carnet</h2>
      {mine.length > 0 && (
        <ul className="notebook-mine">
          {mine.map((t) => (
            <li key={t.id}>
              {formatDate(t.tastedOn)} · {t.rating ? RATING_LABELS[t.rating] : 'Dégusté · Sans évaluation'}
            </li>
          ))}
        </ul>
      )}
      {!editing && !pending && (
        <div className="notebook-actions">
          <button className="btn" type="button" aria-pressed={favorite} disabled={busy} onClick={() => void attempt({ kind: 'favorite' })}>
            {favorite ? '♥ Favori' : '♡ Ajouter aux favoris'}
          </button>
          <button
            className="btn btn-primary"
            type="button"
            disabled={busy}
            onClick={() => {
              setAttemptKey(crypto.randomUUID());
              setEditing(true);
            }}
          >
            J’ai dégusté
          </button>
        </div>
      )}
      {editing && !pending && (
        <TastingForm
          families={families}
          submitLabel="Enregistrer dans mon carnet"
          busy={busy}
          onCancel={() => {
            setEditing(false);
            setAttemptKey(null);
          }}
          onSubmit={(input) => attemptKey && void attempt({ kind: 'tasting', input, key: attemptKey })}
        />
      )}
      {pending && (
        <div className="notebook-identify" role="group" aria-label="Retrouver mon carnet">
          <p>Pour enregistrer, retrouvez votre carnet. {pending.kind === 'tasting' ? 'Votre saisie est conservée.' : ''}</p>
          <PasswordLogin idPrefix="zone" linkMinutes={15} onIdentity={(me) => void identified(me)} />
          <p className="muted">Lien reçu par e-mail ? Ouvrez-le dans ce navigateur, puis revenez ici et touchez « Enregistrer maintenant ».</p>
          <div className="notebook-actions">
            <button className="btn btn-primary" type="button" disabled={busy} onClick={() => void attempt(pending)}>
              Enregistrer maintenant
            </button>
            <button
              className="btn"
              type="button"
              disabled={busy}
              onClick={() => {
                setPending(null);
                setEditing(false);
                setAttemptKey(null);
              }}
            >
              Annuler
            </button>
          </div>
        </div>
      )}
      {message && (
        <p className="notebook-message" role="status">
          {message}
        </p>
      )}
    </section>
  );
}
