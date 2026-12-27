/**
 * Dernières fiches consultées dans la gestion (mandat du 27.12, lot 8a) : seuls les identifiants sont
 * gardés dans ce navigateur, jamais un nom, une note ou une donnée privée. Les noms sont relus par l'API
 * authentifiée à l'affichage ; une fiche supprimée disparaît d'elle-même.
 */
const KEY = 'et.gestion.recent';
export const RECENT_MAX = 6;
const UUID = /^[0-9a-f-]{36}$/i;

export function recentIds(): string[] {
  try {
    const raw: unknown = JSON.parse(localStorage.getItem(KEY) ?? '[]');
    return Array.isArray(raw) ? raw.filter((x): x is string => typeof x === 'string' && UUID.test(x)).slice(0, RECENT_MAX) : [];
  } catch {
    return [];
  }
}

export function rememberRecent(id: string): void {
  if (!UUID.test(id)) return;
  try {
    localStorage.setItem(KEY, JSON.stringify([id, ...recentIds().filter((x) => x !== id)].slice(0, RECENT_MAX)));
  } catch {
    // Stockage indisponible (navigation privée) : la liste reste simplement vide.
  }
}
