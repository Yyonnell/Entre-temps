import { describe, expect, it } from 'vitest';
import { extractEventToken, glassLabel } from '../../resources/ts/guest/events';

const token = 'A'.repeat(42) + 'b';

describe('dégustations organisées côté invité (lot 6e-2)', () => {
  it('lit le jeton du fragment « #degustation=… » et refuse un jeton mal formé', () => {
    expect(extractEventToken(`#degustation=${token}`)).toBe(token);
    expect(extractEventToken(`#acces=x&degustation=${token}`)).toBe(token);
    expect(extractEventToken('#degustation=court')).toBeNull();
    expect(extractEventToken(`#carnet=${token}`)).toBeNull();
    expect(extractEventToken('')).toBeNull();
  });

  it('un verre masqué ne montre que son numéro', () => {
    const base = { key: 'k', position: 2, rating: null, comment: null, perceptions: {}, skipped: false, in_notebook: false };
    expect(glassLabel({ ...base, revealed: false, name: 'Ne doit pas paraître' })).toBe('Verre 2');
    expect(glassLabel({ ...base, revealed: true, name: 'Kumo Harmony' })).toBe('Verre 2 · Kumo Harmony');
  });
});
