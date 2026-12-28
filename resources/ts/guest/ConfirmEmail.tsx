import { useState } from 'react';
import { isGuestChanged, notebookApi, notebookError } from './notebook';

/** Adresse jamais confirmée (décision 0061) : rappel discret et facultatif ; la confirmer ici garde tout le carnet. */
export function ConfirmEmail({ ownerRef, minutes, onStale }: { ownerRef: string; minutes: number; onStale: () => void }) {
  const [state, setState] = useState<'idle' | 'busy' | 'sent'>('idle');
  const [error, setError] = useState<string | null>(null);

  const send = async () => {
    setState('busy');
    setError(null);
    try {
      await notebookApi.confirmEmail(ownerRef);
      setState('sent');
    } catch (e) {
      setState('idle');
      if (isGuestChanged(e)) onStale();
      setError(notebookError(e));
    }
  };

  return (
    <div className="muted" data-testid="confirmer-adresse">
      {state === 'sent' ? (
        <p role="status">Lien envoyé à ton adresse : ouvre-le dans ce navigateur, dans les {minutes} minutes.</p>
      ) : (
        <p>
          Confirme ton adresse quand tu veux : tu retrouveras tout ton carnet même si tu oublies ton mot de passe.{' '}
          <button type="button" className="link" disabled={state === 'busy'} onClick={() => void send()}>
            Recevoir le lien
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
