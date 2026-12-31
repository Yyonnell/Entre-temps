export class HttpError extends Error {
  constructor(
    public readonly status: number,
    public readonly code: string | null,
    /** Corps JSON de l'erreur (erreurs de validation, candidats doublons…). */
    public readonly body: Record<string, unknown> = {},
  ) {
    super(`HTTP ${status}${code ? ` (${code})` : ''}`);
  }
}

/** Message lisible d'un échec : jamais un code brut à l'écran. Le texte du serveur n'est repris que pour un refus motivé. */
export function httpMessage(e: unknown, fallback: string): string {
  if (!(e instanceof HttpError)) return `${fallback} Vérifiez la connexion, puis réessayez.`;
  if (e.status === 419 || e.status === 401) return 'Votre session a expiré : rechargez la page, puis reconnectez-vous.';
  if (e.status === 429) return 'Trop de demandes en peu de temps : réessayez dans une minute.';
  if (e.status >= 500) return `${fallback} Le serveur a rencontré un problème : votre saisie est gardée à l’écran, vous pouvez réessayer ou continuer sans.`;
  const errors = e.body.errors as Record<string, string[]> | undefined;
  const first = errors && Object.values(errors)[0]?.[0];
  return first ?? (typeof e.body.message === 'string' && e.body.message !== '' ? e.body.message : fallback);
}

function csrfToken(): string {
  return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
}

/**
 * Réponse 423 : le serveur a refusé la demande avant de l'exécuter, faute de confirmation récente. L'espace qui sait la
 * demander se déclare ici ; il rend `null` si elle est donnée, sinon le motif à montrer.
 */
type AskConfirmation = (code: string | null, write: boolean) => Promise<string | null>;
let askConfirmation: AskConfirmation | null = null;
export function onConfirmationRequired(ask: AskConfirmation | null): void {
  askConfirmation = ask;
}

/** Exécute une demande ; après une confirmation réussie, la même demande est rejouée une seule fois. */
export async function confirmed<T>(run: () => Promise<T>, write = true): Promise<T> {
  try {
    return await run();
  } catch (e) {
    if (!askConfirmation || !(e instanceof HttpError) || e.status !== 423) throw e;
    const refused = await askConfirmation(e.code, write);
    if (refused !== null) throw new HttpError(423, 'confirmation_absente', { message: refused });
    return run();
  }
}

/** Requête JSON vers le même domaine : cookies de session et jeton CSRF inclus. */
export function requestJson<T>(method: string, url: string, body?: unknown, extraHeaders: Record<string, string> = {}, keepalive = false): Promise<T> {
  return confirmed(() => send<T>(method, url, body, extraHeaders, keepalive), method !== 'GET');
}

async function send<T>(method: string, url: string, body: unknown, extraHeaders: Record<string, string>, keepalive: boolean): Promise<T> {
  const response = await fetch(url, {
    // Écriture courte qui doit aboutir même si la page se ferme.
    ...(keepalive ? { keepalive } : {}),
    method,
    credentials: 'same-origin',
    cache: 'no-store',
    headers: {
      Accept: 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      'X-CSRF-TOKEN': csrfToken(),
      ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
      ...extraHeaders,
    },
    body: body !== undefined ? JSON.stringify(body) : undefined,
  });

  if (!response.ok) {
    const data = (await response.json().catch(() => ({}))) as Record<string, unknown>;
    throw new HttpError(response.status, typeof data.error === 'string' ? data.error : null, data);
  }

  return (await response.json()) as T;
}
