import { describe, expect, it } from 'vitest';
import { perceptionText } from '../../resources/ts/shared/AromaScales';
import { filterTastings, groupByDate, isPending, opinionLabel, todayInZurich, type Tasting } from '../../resources/ts/guest/notebook';

const t = (id: string, name: string, tastedOn: string, rating: number | null = null): Tasting => ({
  id,
  bottle: { id: null, name, state: 'available' },
  tastedOn,
  rating,
  comment: null,
  flavors: [],
  perceptions: {},
});

describe('Mon carnet', () => {
  it('un verre prévu n’est jamais dit dégusté ni à évaluer', () => {
    expect(opinionLabel({ ...t('a', 'Glen', '2026-12-24'), planned: true })).toBe('Prévu · pas encore goûté');
    expect(opinionLabel(t('a', 'Glen', '2026-12-24'))).toBe('À évaluer');
  });

  it('regroupe par date, de la plus récente à la plus ancienne', () => {
    const groups = groupByDate([t('a', 'Glen', '2025-12-20'), t('b', 'Kumo', '2026-12-24'), t('c', 'Rhum', '2025-12-20')]);
    expect(groups.map((g) => g.date)).toEqual(['2026-12-24', '2025-12-20']);
    expect(groups[1].items.map((i) => i.id)).toEqual(['a', 'c']);
  });

  it('recherche sans accents ni casse et filtre les coups de cœur', () => {
    const list = [t('a', 'Glen d’Or', '2025-12-20', 5), t('b', 'Élixir', '2025-12-21', 3), t('c', 'Kumo', '2025-12-22')];
    expect(filterTastings(list, 'elix', false, new Set()).map((x) => x.id)).toEqual(['b']);
    expect(filterTastings(list, '', true, new Set()).map((x) => x.id)).toEqual(['a']);
    expect(filterTastings(list, '', true, new Set(['Kumo'])).map((x) => x.id)).toEqual(['a', 'c']);
  });

  it('distingue « À évaluer », un commentaire seul et une intensité nulle', () => {
    const empty = t('a', 'Glen', '2025-12-20');
    expect(isPending(empty)).toBe(true);
    expect(opinionLabel(empty)).toBe('À évaluer');
    expect(opinionLabel({ ...empty, comment: 'Doux' })).toBe('Dégusté · Sans évaluation');
    expect(isPending({ ...empty, perceptions: { fume: 0 } })).toBe(false);
    const axes = [{ key: 'boise', label: 'Boisé' }, { key: 'fume', label: 'Fumé' }];
    expect(perceptionText({ fume: 0, inconnu: 3 }, axes)).toBe('Fumé absent');
    expect(perceptionText({}, axes)).toBe('');
  });

  it('donne la date du jour à Zurich', () => {
    // 31.12 23h30 UTC = 1er janvier à Zurich.
    expect(todayInZurich(new Date('2026-12-31T23:30:00Z'))).toBe('2027-01-01');
  });
});

describe('Mon carnet : réponses d’identité obsolètes', () => {
  const reply = (body: unknown) => new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } });

  it('ignore une lecture d’identité dépassée par une lecture plus récente ou un changement d’invité', async () => {
    const { notebookApi } = await import('../../resources/ts/guest/notebook');
    const pending: Array<(r: Response) => void> = [];
    const original = globalThis.fetch;
    globalThis.fetch = (() => new Promise<Response>((resolve) => pending.push(resolve))) as typeof fetch;
    try {
      const old = notebookApi.me();
      const fresh = notebookApi.me();
      pending[1](reply({ identified: true, ref: 'b', email: 'b•••@x.ch', devices: [] }));
      pending[0](reply({ identified: true, ref: 'a', email: 'a•••@x.ch', devices: [] }));
      expect(await fresh).toMatchObject({ ref: 'b' });
      expect(await old).toBeNull();

      const during = notebookApi.me();
      const leaving = notebookApi.leave();
      pending[3](reply({ ok: true }));
      pending[2](reply({ identified: true, ref: 'b', email: 'b•••@x.ch', devices: [] }));
      await leaving;
      expect(await during).toBeNull();

      // Une erreur 401 dépassée par une lecture plus récente est ignorée elle aussi.
      const stale = notebookApi.me();
      const latest = notebookApi.me();
      pending[5](reply({ identified: true, ref: 'c', email: 'c•••@x.ch', devices: [] }));
      pending[4](new Response(JSON.stringify({ error: 'guest_identity_required' }), { status: 401, headers: { 'Content-Type': 'application/json' } }));
      expect(await latest).toMatchObject({ ref: 'c' });
      expect(await stale).toBeNull();
    } finally {
      globalThis.fetch = original;
    }
  });
});
