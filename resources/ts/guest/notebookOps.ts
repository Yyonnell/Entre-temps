import { useState } from 'react';
import { dropDraft, getDrafts, patchDraft, putDraft, setDraftFavorite } from './drafts';
import { anonymousApi, isGuestChanged, isPending, notebookData, notebookError, type NotebookData, type TastingInput } from './notebook';
import { shareDraft, withdrawReview } from './reviews';
import { unfinished } from './unfinished';

export const formatDate = (iso: string) => new Date(`${iso}T12:00:00`).toLocaleDateString('fr-CH', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });

export const STATE_LABEL = { finished: 'Terminée', removed: 'Plus à la carte' } as const;

/** Écritures d'un carnet : sur le serveur (invité identifié) ou sur l'appareil (sans compte). */
export interface NotebookOps {
  /** `key` : la même jusqu'au succès, donc aucun doublon ; `separate` : une autre entrée du jour attend déjà son avis. */
  add: (bottle: { id: string; name: string }, input: TastingInput, key: string, separate: boolean) => Promise<unknown>;
  update: (id: string, input: TastingInput) => Promise<unknown>;
  remove: (id: string) => Promise<unknown>;
  removeFavorite: (id: string) => Promise<unknown>;
  reload: () => Promise<void>;
}

export const remoteOps = (ref: string, onData: (d: NotebookData) => void): NotebookOps => ({
  add: (bottle, input, key, separate) => notebookData.add(ref, bottle.id, input, key, separate),
  update: (id, input) => notebookData.update(ref, id, input),
  remove: (id) => notebookData.remove(ref, id),
  removeFavorite: (id) => notebookData.removeFavorite(ref, id),
  reload: async () => onData(await notebookData.load(ref)),
});

/**
 * Sur l'appareil : un avis déjà transmis est d'abord mis à jour ou retiré chez les hôtes ; en cas d'échec, rien ne change.
 * Une évaluation nouvelle part aux hôtes sans nom ; un avis gardé pour soi avant cette règle ne part pas d'une correction.
 */
export const localOps: NotebookOps = {
  add: async (bottle, input, key) => {
    if (!putDraft({ ...input, key, bottle: bottle.id, name: bottle.name })) throw new Error('stockage');
    // Gardée ici, elle n'est plus inachevée, même si l'envoi aux hôtes traîne.
    unfinished.forget(`fiche:${bottle.id}`);
    if (!isPending(input)) await shareDraft(key);
  },
  update: async (id, input) => {
    const draft = getDrafts().tastings.find((t) => t.key === id);
    if (!draft) return;
    const empty = isPending(input);
    if (draft.sent && draft.secret && !empty) await anonymousApi.update(id, draft.secret, input);
    // Avis effacé, dégustation gardée : il n'y a plus rien à montrer.
    if (draft.secret && empty) await withdrawReview(draft);
    patchDraft(id, empty ? { ...input, sent: undefined, secret: undefined, told: undefined } : input);
    if (!empty && !draft.sent && (draft.told || isPending(draft))) await shareDraft(id);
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
