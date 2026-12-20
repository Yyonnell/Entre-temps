export class HttpError extends Error {
  constructor(
    public readonly status: number,
    public readonly code: string | null,
  ) {
    super(`HTTP ${status}${code ? ` (${code})` : ''}`);
  }
}

function csrfToken(): string {
  return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
}

/** Requête JSON vers le même domaine : cookies de session et jeton CSRF inclus. */
export async function requestJson<T>(method: string, url: string, body?: unknown): Promise<T> {
  const response = await fetch(url, {
    method,
    credentials: 'same-origin',
    cache: 'no-store',
    headers: {
      Accept: 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      'X-CSRF-TOKEN': csrfToken(),
      ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
    },
    body: body !== undefined ? JSON.stringify(body) : undefined,
  });

  if (!response.ok) {
    const code = await response
      .json()
      .then((body: { error?: string }) => body.error ?? null)
      .catch(() => null);
    throw new HttpError(response.status, code);
  }

  return (await response.json()) as T;
}
