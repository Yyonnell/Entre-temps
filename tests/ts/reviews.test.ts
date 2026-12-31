// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { getDrafts, patchDraft, putDraft, type Draft } from '../../resources/ts/guest/drafts';
import { anonymousApi, notebookData } from '../../resources/ts/guest/notebook';
import { sendReview, sendWaiting, unsent } from '../../resources/ts/guest/reviews';
import { HttpError } from '../../resources/ts/shared/http';

const id = (n: number) => `00000000-0000-4000-8000-${String(n).padStart(12, '0')}`;
const draft = (n: number, extra: Partial<Draft> = {}): Draft => ({ key: id(n), bottle: id(900), name: 'Exemple', tasted_on: '2026-12-24', rating: 4, comment: '', flavors: [], perceptions: {}, told: true, ...extra });
const mine = (n: number) => getDrafts().tastings.find((t) => t.key === id(n))!;

afterEach(() => {
  localStorage.clear();
  vi.restoreAllMocks();
});

describe('envoi d’une évaluation sans compte', () => {
  it.each([429, 401, 419, 503])('garde l’avis et sa preuve après un refus temporaire (%i)', async (status) => {
    putDraft(draft(1));
    vi.spyOn(anonymousApi, 'send').mockRejectedValue(new HttpError(status, null));
    expect((await sendWaiting()).size).toBe(0);
    expect(mine(1).secret).toMatch(/^[\w-]{43}$/);
    expect(unsent(mine(1))).toBe(true);
  });

  it('rejoue une réponse perdue avec la même preuve, et ne se dit envoyé qu’une fois l’avis à jour', async () => {
    putDraft(draft(1));
    const send = vi.spyOn(anonymousApi, 'send').mockRejectedValueOnce(new Error('réseau')).mockResolvedValue({ ok: true });
    const update = vi.spyOn(anonymousApi, 'update').mockRejectedValueOnce(new HttpError(429, null)).mockResolvedValue({ ok: true });
    await sendWaiting();
    patchDraft(id(1), { comment: 'Corrigé' });
    await sendWaiting();
    expect(unsent(mine(1))).toBe(true);
    await sendReview(id(1));
    expect(mine(1).sent).toBe(true);
    expect(new Set(send.mock.calls.map((c) => c[1])).size).toBe(1);
    expect(update.mock.calls.at(-1)?.[2].comment).toBe('Corrigé');
  });

  it('rend au carnet, sans preuve, un avis définitivement refusé ; les autres partent quand même', async () => {
    putDraft(draft(1));
    putDraft(draft(2));
    vi.spyOn(anonymousApi, 'send').mockImplementation((key) => (key === id(1) ? Promise.reject(new HttpError(404, null)) : Promise.resolve({ ok: true })));
    expect([...(await sendWaiting())]).toEqual([id(1)]);
    expect(mine(1).secret).toBeUndefined();
    expect(mine(2).sent).toBe(true);
  });

  it('laisse de côté un souvenir gardé pour soi avant la règle', async () => {
    putDraft(draft(1, { told: undefined }));
    const send = vi.spyOn(anonymousApi, 'send');
    await sendWaiting();
    expect(send).not.toHaveBeenCalled();
  });

  it('n’envoie jamais au carnet un ancien choix de partage resté dans une saisie reprise', () => {
    const fetched = vi.spyOn(globalThis, 'fetch').mockResolvedValue(new Response('{}', { status: 200, headers: { 'Content-Type': 'application/json' } }));
    void notebookData.update('moi', id(1), { ...draft(1), private: false } as never);
    const body = JSON.parse(String(fetched.mock.calls[0]?.[1]?.body)) as Record<string, unknown>;
    expect(body).toMatchObject({ rating: 4, informed: true });
    expect(body).not.toHaveProperty('private');
  });
});
