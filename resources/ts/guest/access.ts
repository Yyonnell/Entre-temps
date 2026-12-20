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
  if (!token || !/^[A-Za-z0-9_-]{32,128}$/.test(token)) return null;
  return token;
}
