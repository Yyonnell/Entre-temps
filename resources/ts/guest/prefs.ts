/**
 * Préférences de l'appareil. Seules des valeurs non sensibles sont gardées :
 * le mode d'affichage et les identifiants des dernières fiches consultées
 * (jamais leur contenu). Tout est effacé quand l'accès expire.
 */
export type ViewMode = 'gallery' | 'list';

const VIEW_KEY = 'et.carte.vue';
const RECENT_KEY = 'et.carte.recentes';
const RECENT_MAX = 6;
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

function storage(): Storage | null {
  try {
    return window.localStorage;
  } catch {
    return null;
  }
}

export function loadView(): ViewMode {
  return storage()?.getItem(VIEW_KEY) === 'list' ? 'list' : 'gallery';
}

export function saveView(mode: ViewMode): void {
  storage()?.setItem(VIEW_KEY, mode);
}

export function loadRecent(): string[] {
  try {
    const raw: unknown = JSON.parse(storage()?.getItem(RECENT_KEY) ?? '[]');
    return Array.isArray(raw) ? raw.filter((v): v is string => typeof v === 'string' && UUID.test(v)).slice(0, RECENT_MAX) : [];
  } catch {
    return [];
  }
}

export function pushRecent(id: string): string[] {
  if (!UUID.test(id)) return loadRecent();
  const next = [id, ...loadRecent().filter((v) => v !== id)].slice(0, RECENT_MAX);
  storage()?.setItem(RECENT_KEY, JSON.stringify(next));
  return next;
}

export function clearDeviceData(): void {
  storage()?.removeItem(RECENT_KEY);
}

/** Propositions discrètes de la carte (compte, installation) : fermées une fois, elles ne reviennent pas. */
export type Proposal = 'compte' | 'installation';

export const isDismissed = (p: Proposal) => storage()?.getItem(`et.carte.${p}.plus-tard`) === '1';

export function dismissProposal(p: Proposal): void {
  try {
    storage()?.setItem(`et.carte.${p}.plus-tard`, '1');
  } catch {
    // Stockage refusé : la proposition est masquée pour cette visite seulement.
  }
}
