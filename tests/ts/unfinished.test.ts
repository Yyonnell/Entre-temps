import { beforeEach, describe, expect, it, vi } from 'vitest';

const KEY = 'carte.evaluations-inachevees';
const fresh = async () => {
  vi.resetModules();
  return (await import('../../resources/ts/guest/unfinished')).unfinished;
};

/** Évaluations inachevées d'un invité (décision 0073). */
describe('unfinished', () => {
  beforeEach(() => window.sessionStorage.clear());

  it('verre d’une participation sans compte : la saisie et sa clé d’envoi survivent à un rechargement de l’onglet', async () => {
    const before = await fresh();
    before.track('verre:appareil:e:1', { rating: 4 }, { rating: null });
    const attempt = before.attempt('verre:appareil:e:1');
    const after = await fresh();
    expect(after.get('verre:appareil:e:1')).toEqual({ rating: 4 });
    expect(after.attempt('verre:appareil:e:1')).toBe(attempt);
    after.follow(true);
    after.forget('verre:appareil:e:1');
    expect(window.sessionStorage.getItem(KEY)).toBeNull();
  });

  it('carnet ouvert, ou statut encore inconnu : rien n’est écrit sur l’appareil', async () => {
    const u = await fresh();
    u.track('fiche:b', { rating: 4 }, { rating: null });
    expect(window.sessionStorage.length).toBe(0);
    u.follow(false);
    expect(window.sessionStorage.getItem(KEY)).not.toBeNull();
    u.follow(true);
    expect(window.sessionStorage.length).toBe(0);
    expect(u.has('fiche:b')).toBe(true);
    u.track('verre:appareil:e:1', { rating: 4 }, { rating: null });
    u.clear();
    expect([u.has('fiche:b'), u.has('verre:appareil:e:1')]).toEqual([false, true]);
    u.forget('verre:appareil:e:1');
    u.track('carnet:t', { comment: 'privé' }, { comment: '' });
    expect(window.sessionStorage.length).toBe(0);
  });

  it('contenu ancien ou abîmé : ignoré', async () => {
    window.sessionStorage.setItem(KEY, JSON.stringify({ at: Date.now() - 13 * 3_600_000, store: [['a', { x: 1 }]], attempts: [] }));
    expect((await fresh()).has('a')).toBe(false);
    window.sessionStorage.setItem(KEY, '{"at":');
    expect((await fresh()).has('a')).toBe(false);
  });
});
