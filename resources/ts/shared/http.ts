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

function csrfToken(): string {
  return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
}

/** Requête JSON vers le même domaine : cookies de session et jeton CSRF inclus. */
export async function requestJson<T>(method: string, url: string, body?: unknown, extraHeaders: Record<string, string> = {}, keepalive = false): Promise<T> {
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
