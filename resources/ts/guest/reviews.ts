import { HttpError } from '../shared/http';
import { getDrafts, newSecret, patchDraft, type Draft } from './drafts';
import { anonymousApi, isPending, opinion, type Tasting } from './notebook';

/** Ce que l'invité lit avant d'enregistrer (décision 0094). */
const VISIBLE = 'Ton évaluation sera visible par les hôtes, jamais par les autres invités.';

/** Portée de l'enregistrement qui va suivre ; `device` : sans compte. Un avis gardé privé jusque-là le reste. */
export function visibility(t: Pick<Tasting, 'rating' | 'comment' | 'flavors' | 'perceptions' | 'isPrivate' | 'sharedAnonymously' | 'device'> | null, device: boolean): string {
  if (t?.sharedAnonymously) return 'Avis déjà transmis sans ton nom : tes hôtes voient tes changements, toujours sans savoir qu’ils viennent de toi.';
  if (t && !isPending(t) && (t.isPrivate || t.device === 'kept')) return 'Évaluation gardée privée : tes hôtes ne la voient pas.';
  return device ? `${VISIBLE} Sans compte, elle part sans ton nom.` : VISIBLE;
}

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
    await anonymousApi.send(key, secret, draft.bottle, opinion(draft));
  } catch (e) {
    // Bouteille retirée de la carte, ou premier envoi invalide : le serveur n'a rien gardé, la preuve est sans objet. Dans tout
    // autre cas (réseau, limite atteinte, accès expiré), elle reste : l'avis est peut-être arrivé.
    if (refused(e) && (!draft.secret || e.status === 404)) patchDraft(key, { secret: undefined });
    throw e;
  }
  if (draft.secret) await anonymousApi.update(key, secret, opinion(draft));
  patchDraft(key, { sent: true });
}

/** Refus définitif : réessayer tel quel ne changerait rien. Une limite (429) ou un accès expiré est temporaire. */
const refused = (e: unknown): e is HttpError => e instanceof HttpError && (e.status === 404 || e.status === 422);

/** Annoncée aux hôtes (ou déjà tentée) et pas encore confirmée. */
export const unsent = (t: Draft): boolean => Boolean(t.told || t.secret) && !t.sent && !isPending(t);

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

/**
 * Avant le rattachement à un carnet : les évaluations annoncées aux hôtes partent d'abord, sans nom. Rend celles que le serveur
 * refuse définitivement ; elles entrent au carnet, privées. Les autres échecs laissent l'évaluation sur l'appareil, à réessayer.
 */
export async function sendWaiting(): Promise<Set<string>> {
  const never = new Set<string>();
  for (const draft of getDrafts().tastings.filter(unsent)) {
    try {
      await sendReview(draft.key);
    } catch (e) {
      if (refused(e)) never.add(draft.key);
    }
  }
  return never;
}
