/**
 * La liste des « dernières fiches consultées » (lot 8a) est retirée par le mandat ergonomie du 27.12 :
 * l'accueil n'en affiche plus. Ce nettoyage efface la liste qu'un navigateur a pu garder. Elle ne contenait
 * que des identifiants de fiches, et un navigateur partagé par deux hôtes n'a donc plus de liste commune.
 */
export const LEGACY_RECENT_KEY = 'et.gestion.recent';

export function forgetLegacyRecent(): void {
  try {
    localStorage.removeItem(LEGACY_RECENT_KEY);
  } catch {
    // Stockage indisponible (navigation privée) : rien à effacer.
  }
}
