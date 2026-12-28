// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { attachDrafts, draftsAsNotebook, dropDraft, getDrafts, newSecret, parseDrafts, patchDraft, postpone, putDraft, setDraftFavorite, type Draft } from '../../resources/ts/guest/drafts';
import { notebookData } from '../../resources/ts/guest/notebook';

const id = (n: number) => `00000000-0000-4000-8000-${String(n).padStart(12, '0')}`;
const draft = (n: number, extra: Partial<Draft> = {}): Draft => ({ key: id(n), bottle: id(900), name: 'Exemple', tasted_on: '2026-12-24', rating: 4, comment: '', flavors: [], perceptions: {}, ...extra });

afterEach(() => {
  localStorage.clear();
  vi.restoreAllMocks();
});

describe('souvenirs sans compte', () => {
  it('ignore un contenu illisible ou étranger', () => {
    expect(parseDrafts('{')).toEqual({ tastings: [], favorites: [], later: 0 });
    expect(parseDrafts(null).tastings).toEqual([]);
    // Souvenir gardé avant les intensités perçues : lu sans elles.
    expect(parseDrafts(JSON.stringify({ tastings: [{ ...draft(1), perceptions: undefined }] })).tastings).toEqual([draft(1)]);
    expect(parseDrafts(JSON.stringify({ tastings: [draft(1), { key: 'x' }, null, { ...draft(2), rating: 9 }], favorites: [null, { id: id(1), name: 'A' }] }))).toMatchObject({
      tastings: [{ key: id(1) }],
      favorites: [{ id: id(1) }],
    });
  });

  it('garde plusieurs avis, modifie, supprime et reporte la proposition', () => {
    putDraft(draft(1));
    putDraft(draft(2, { rating: 1 }));
    patchDraft(id(1), { sent: true });
    postpone();
    expect(getDrafts()).toMatchObject({ later: 2, tastings: [{ key: id(2) }, { key: id(1), sent: true }] });
    dropDraft(id(1));
    dropDraft(id(2));
    expect(localStorage.length).toBe(0);
  });

  it('signale un navigateur qui refuse de garder', () => {
    vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new Error('quota');
    });
    expect(putDraft(draft(1))).toBe(false);
  });

  it('présente une bouteille sortie de la carte sous son nom gardé', () => {
    expect(draftsAsNotebook({ tastings: [draft(1)], favorites: [], later: 0 }, []).tastings[0]?.bottle).toEqual({ id: null, name: 'Exemple', state: 'removed' });
  });

  it('ne supprime ici qu’après l’accord du serveur, par lots', async () => {
    for (let n = 1; n <= 60; n++) putDraft(draft(n));
    setDraftFavorite(id(900), 'Exemple', true);
    const attach = vi.spyOn(notebookData, 'attach').mockRejectedValueOnce(new Error('réseau')).mockResolvedValue({ ok: true });
    await expect(attachDrafts('moi')).rejects.toThrow();
    expect(getDrafts().tastings).toHaveLength(60);
    expect(await attachDrafts('moi')).toBe(61);
    expect(attach.mock.calls.map((c) => c[1].length)).toEqual([50, 50, 10]);
    expect(attach.mock.calls[0]?.[2]).toEqual([{ id: id(900), name: 'Exemple' }]);
    expect(getDrafts().tastings).toHaveLength(0);
  });

  it('crée un secret au format attendu par le serveur', () => {
    expect(newSecret()).toMatch(/^[A-Za-z0-9_-]{43}$/);
    expect(newSecret()).not.toBe(newSecret());
  });
});
