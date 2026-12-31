import { HttpError } from '../shared/http';
import { getDrafts, newSecret, patchDraft, type Draft } from './drafts';
import { anonymousApi, isPending, type Tasting, type TastingInput } from './notebook';

/** Ce que l'invité lit avant d'enregistrer (décision 0094). */
const VISIBLE = 'Ton évaluation sera visible par les hôtes, jamais par les autres invités.';

/** Portée de l'enregistrement qui va suivre ; `device` : sans compte. Un avis gardé privé jusque-là le reste. */
export function visibility(t: Pick<Tasting, 'rating' | 'comment' | 'flavors' | 'perceptions' | 'isPrivate' | 'sharedAnonymously' | 'device'> | null, device: boolean): string {
  if (t?.sharedAnonymously) return 'Avis déjà transmis sans ton nom : tes hôtes voient tes changements, toujours sans savoir qu’ils viennent de toi.';
  if (t && !isPending(t) && (t.isPrivate || t.device === 'kept')) return 'Évaluation gardée privée : tes hôtes ne la voient pas.';
  return device ? `${VISIBLE} Sans compte, elle part sans ton nom.` : VISIBLE;
}

const values = ({ tasted_on, rating, comment, flavors, perceptions }: TastingInput): TastingInput => ({ tasted_on, rating, comment, flavors, perceptions });

/**
 * Envoi d'une évaluation aux hôtes, sans compte ni nom (décisions 0056 et 0094). La preuve est gardée avant l'envoi : une
 * réponse perdue se rejoue sans doublon, avec l'avis tel qu'il est maintenant.
 */
export async function sendReview(key: string): Promise<void> {
  const draft = getDrafts().tastings.find((t) => t.key === key);
  if (!draft || draft.sent) return;
  const secret = draft.secret ?? newSecret();
  if (!draft.secret && !patchDraft(key, { secret })) throw new Error('stockage');
  try {
    await anonymousApi.send(key, secret, draft.bottle, values(draft));
    if (draft.secret) await anonymousApi.update(key, secret, values(draft));
    patchDraft(key, { sent: true });
  } catch (e) {
    // Refus net (4xx) d'un premier envoi : rien n'a été transmis.
    if (!draft.secret && refused(e)) patchDraft(key, { secret: undefined });
    throw e;
  }
}

/** Le serveur a répondu non : réessayer tel quel ne changerait rien. */
const refused = (e: unknown): boolean => e instanceof HttpError && e.status >= 400 && e.status < 500;

/** Retire l'avis chez les hôtes ; déjà absent (404) = retiré. */
export async function withdrawReview(draft: Draft): Promise<void> {
  if (!draft.secret) return;
  try {
    await anonymousApi.withdraw(draft.key, draft.secret);
  } catch (e) {
    if (!(e instanceof HttpError && e.status === 404)) throw e;
  }
}

/** Évaluation gardée sur l'appareil, puis envoyée. L'échec de l'envoi n'est pas une perte : il reste à l'écran, à réessayer. */
export async function shareDraft(key: string): Promise<boolean> {
  patchDraft(key, { told: true });
  try {
    await sendReview(key);
    return true;
  } catch {
    return false;
  }
}

/** Avant le rattachement à un carnet : les évaluations annoncées visibles mais pas encore parties. Refusées, elles restent privées. */
export async function sendWaiting(): Promise<void> {
  for (const draft of getDrafts().tastings.filter((t) => t.told && !t.sent && !isPending(t))) {
    try {
      await sendReview(draft.key);
    } catch (e) {
      if (!refused(e)) throw e;
    }
  }
}
