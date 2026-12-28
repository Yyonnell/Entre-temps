import { useState } from 'react';
import { HttpError } from '../shared/http';
import { newSecret, patchDraft, type Draft } from './drafts';
import { anonymousApi, notebookError } from './notebook';

/**
 * Transmission volontaire d'un avis aux hôtes, sans compte ni nom (option B, décision 0056). Sans ce geste, la
 * dégustation reste un souvenir personnel sur l'appareil.
 */
export function ShareReview({ draft }: { draft: Draft }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const empty = draft.rating === null && draft.comment.trim() === '' && draft.flavors.length === 0;

  const run = async (action: () => Promise<void>) => {
    setBusy(true);
    setError(null);
    try {
      await action();
    } catch (e) {
      setError(notebookError(e));
    } finally {
      setBusy(false);
    }
  };

  const send = () =>
    run(async () => {
      const secret = draft.secret ?? newSecret();
      // Gardé avant l'envoi : une réponse perdue se rejoue sans doublon.
      if (!draft.secret && !patchDraft(draft.key, { secret })) return setError('Ton navigateur ne garde pas les données : envoi impossible.');
      try {
        await anonymousApi.send(draft.key, secret, draft.bottle, { tasted_on: draft.tasted_on, rating: draft.rating, comment: draft.comment, flavors: draft.flavors });
        patchDraft(draft.key, { sent: true });
      } catch (e) {
        // Refus net (4xx) d'un premier envoi : rien n'a été transmis, la dégustation redevient un brouillon.
        if (!draft.secret && e instanceof HttpError && e.status >= 400 && e.status < 500) patchDraft(draft.key, { secret: undefined });
        throw e;
      }
    });

  const withdraw = () =>
    run(async () => {
      await withdrawReview(draft);
      patchDraft(draft.key, { sent: undefined, secret: undefined });
    });

  if (empty && !draft.sent) return null;
  return (
    <div className="share-review" data-testid="partage-avis">
      {draft.sent ? (
        <p>
          <span className="share-state">✓ Avis envoyé à tes hôtes, sans ton nom.</span>{' '}
          <button type="button" className="link" disabled={busy} onClick={() => void withdraw()}>
            Retirer l’envoi
          </button>
        </p>
      ) : (
        <p>
          <span className="muted">{draft.secret ? 'Envoi non confirmé.' : 'Personnel : tes hôtes ne le voient pas.'}</span>{' '}
          <button type="button" className="link" disabled={busy} onClick={() => void send()}>
            {draft.secret ? 'Réessayer l’envoi' : 'Envoyer cet avis anonymement'}
          </button>
        </p>
      )}
      {error && (
        <p className="carnet-error" role="alert">
          {error}
        </p>
      )}
    </div>
  );
}

/** Retire l'avis chez les hôtes ; déjà absent (404) = retiré. */
export async function withdrawReview(draft: Draft): Promise<void> {
  if (!draft.secret) return;
  try {
    await anonymousApi.withdraw(draft.key, draft.secret);
  } catch (e) {
    if (!(e instanceof HttpError && e.status === 404)) throw e;
  }
}
