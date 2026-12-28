import { useState } from 'react';
import { dropDraft, getDrafts, patchDraft, setDraftFavorite } from './drafts';
import { anonymousApi, isGuestChanged, notebookData, notebookError, type NotebookData, type TastingInput } from './notebook';
import { withdrawReview } from './ShareReview';

export const formatDate = (iso: string) => new Date(`${iso}T12:00:00`).toLocaleDateString('fr-CH', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });

export const STATE_LABEL = { finished: 'Terminée', removed: 'Plus à la carte' } as const;

/** Écritures d'un carnet : sur le serveur (invité identifié) ou sur l'appareil (sans compte). */
export interface NotebookOps {
  update: (id: string, input: TastingInput) => Promise<unknown>;
  remove: (id: string) => Promise<unknown>;
  removeFavorite: (id: string) => Promise<unknown>;
  reload: () => Promise<void>;
}

export const remoteOps = (ref: string, onData: (d: NotebookData) => void): NotebookOps => ({
  update: (id, input) => notebookData.update(ref, id, input),
  remove: (id) => notebookData.remove(ref, id),
  removeFavorite: (id) => notebookData.removeFavorite(ref, id),
  reload: async () => onData(await notebookData.load(ref)),
});

/** Sur l'appareil : un avis déjà transmis est d'abord mis à jour ou retiré chez les hôtes ; en cas d'échec, rien ne change. */
export const localOps: NotebookOps = {
  update: async (id, input) => {
    const draft = getDrafts().tastings.find((t) => t.key === id);
    if (draft?.sent && draft.secret) await anonymousApi.update(id, draft.secret, input);
    patchDraft(id, input);
  },
  remove: async (id) => {
    const draft = getDrafts().tastings.find((t) => t.key === id);
    if (draft) await withdrawReview(draft);
    dropDraft(id);
  },
  removeFavorite: async (id) => void setDraftFavorite(id, '', false),
  reload: async () => undefined,
};

/** Une écriture du carnet : relecture ensuite, confirmation discrète, erreur gardée à l'écran. */
export function useNotebookRun(ops: NotebookOps, onStale: () => void, onNotice: (text: string) => void) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const run = async (action: () => Promise<string>) => {
    setBusy(true);
    setError(null);
    try {
      const done = await action();
      onNotice(done);
      await ops.reload();
    } catch (e) {
      setError(notebookError(e));
      if (isGuestChanged(e)) {
        // La page affichée se referme : l'explication la suit.
        onNotice(notebookError(e));
        onStale();
      }
    } finally {
      setBusy(false);
    }
  };
  return { busy, error, run };
}
