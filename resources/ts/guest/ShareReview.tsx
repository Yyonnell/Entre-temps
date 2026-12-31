import { useState } from 'react';
import { patchDraft, type Draft } from './drafts';
import { isPending, notebookError } from './notebook';
import { sendReview, withdrawReview } from './reviews';

/**
 * État de l'envoi d'une évaluation donnée sans compte (décisions 0056 et 0094) : partie d'elle-même à l'enregistrement, à
 * réessayer après un échec, retirable. Un souvenir évalué avant cette règle n'est transmis que sur ce geste.
 */
export function ShareReview({ draft }: { draft: Draft }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const run = async (action: () => Promise<void>) => {
    setBusy(true);
    setError(null);
    try {
      await action();
    } catch (e) {
      setError(e instanceof Error && e.message === 'stockage' ? 'Ton navigateur ne garde pas les données : envoi impossible.' : notebookError(e));
    } finally {
      setBusy(false);
    }
  };

  const withdraw = () =>
    run(async () => {
      await withdrawReview(draft);
      patchDraft(draft.key, { sent: undefined, secret: undefined, told: undefined });
    });

  if (isPending(draft) && !draft.sent) return null;
  const tried = draft.told || draft.secret;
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
          <span className="muted">{tried ? 'Pas encore envoyé à tes hôtes.' : 'Personnel : tes hôtes ne le voient pas.'}</span>{' '}
          <button type="button" className="link" disabled={busy} onClick={() => void run(() => sendReview(draft.key))}>
            {tried ? 'Réessayer l’envoi' : 'Envoyer cet avis anonymement'}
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
