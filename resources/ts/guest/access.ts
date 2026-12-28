export const FRAGMENT_KEY = 'acces';

/**
 * Lit le jeton d'accès dans le fragment d'URL (« #acces=… »).
 * Le fragment n'est jamais envoyé au serveur par le navigateur : le jeton
 * n'apparaît ni dans les journaux ni dans l'en-tête Referer.
 */
export function extractAccessToken(hash: string): string | null {
  const raw = hash.startsWith('#') ? hash.slice(1) : hash;
  if (!raw) return null;
  const token = new URLSearchParams(raw).get(FRAGMENT_KEY);
  if (!token || !/^[A-Za-z0-9_-]{43}$/.test(token)) return null;
  return token;
}

/** Jeton d'accès d'un lien collé, seulement s'il vise ce site ; null sinon. */
export function tokenFromLink(link: string, origin = window.location.origin): string | null {
  try {
    const url = new URL(link.trim());
    return url.origin === origin ? extractAccessToken(url.hash) : null;
  } catch {
    return null;
  }
}

/** Clé du fragment du lien personnel Mon carnet (« #carnet=… »), reçu par e-mail. */
export const NOTEBOOK_FRAGMENT_KEY = 'carnet';

/** Lit le jeton du lien Mon carnet dans le fragment d'URL ; null s'il est absent ou mal formé. */
export function extractNotebookToken(hash: string): string | null {
  const raw = hash.startsWith('#') ? hash.slice(1) : hash;
  if (!raw) return null;
  const token = new URLSearchParams(raw).get(NOTEBOOK_FRAGMENT_KEY);
  if (!token || !/^[A-Za-z0-9_-]{43}$/.test(token)) return null;
  return token;
}
