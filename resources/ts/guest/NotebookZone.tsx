import { useMemo, useState, type FormEvent } from 'react';
import { webauthnSupported } from '../shared/webauthn';
import { isGuestChanged, notebookApi, notebookData, notebookError, RATING_LABELS, type Identity, type NotebookData, type TastingInput } from './notebook';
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
  const [email, setEmail] = useState('');
  const [sent, setSent] = useState(false);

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

  const sendLink = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setMessage(null);
    try {
      await notebookApi.requestLink(email.trim());
      setSent(true);
    } catch (err) {
      setMessage(notebookError(err));
    } finally {
      setBusy(false);
    }
  };

  const withDevice = async () => {
    setBusy(true);
    setMessage(null);
    try {
      const me = await notebookApi.loginWithDevice();
      onIdentity(me);
      if (pending && me.identified) await perform(pending, me.ref);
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
          {sent ? (
            <p role="status">
              Si l’adresse est valide, un lien vient d’y être envoyé. Ouvrez-le dans ce navigateur, puis revenez ici et touchez « Enregistrer
              maintenant ».
            </p>
          ) : (
            <form className="carnet-form" onSubmit={(e) => void sendLink(e)}>
              <div className="field">
                <label htmlFor="zone-email">Votre adresse e-mail</label>
                <input id="zone-email" type="email" autoComplete="email" required maxLength={254} value={email} onChange={(e) => setEmail(e.target.value)} />
              </div>
              <button className="btn" type="submit" disabled={busy}>
                Recevoir mon lien
              </button>
            </form>
          )}
          <div className="notebook-actions">
            {webauthnSupported() && (
              <button className="btn" type="button" disabled={busy} onClick={() => void withDevice()}>
                Utiliser l’empreinte ou Face ID
              </button>
            )}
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
