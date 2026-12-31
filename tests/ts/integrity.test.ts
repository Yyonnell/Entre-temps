import { describe, expect, it } from 'vitest';
import { inspect, sameFrame } from '../../resources/ts/admin/detourage/integrity';

const W = 240;
const H = 400;
type Shape = [x: number, y: number, w: number, h: number][];
/** Bouteilles de synthèse : bouchon, col, corps. */
const TALL: Shape = [[108, 30, 24, 24], [112, 54, 16, 70], [90, 124, 60, 236]];
const WIDE: Shape = [[104, 60, 32, 30], [108, 90, 24, 50], [50, 140, 140, 200]];
const THIN: Shape = [[116, 40, 8, 90], [80, 130, 80, 220]];

/** Photo : bouteille sombre sur fond clair ; masque : la forme donnée, avec ou sans défaut. */
function scene(photo: Shape, mask: Shape = photo, edit?: (alpha: Uint8Array) => void) {
  const rgba = new Uint8ClampedArray(W * H * 4).fill(225);
  const alpha = new Uint8Array(W * H);
  const fill = (s: Shape, put: (i: number) => void) => s.forEach(([x, y, w, h]) => { for (let j = y; j < y + h; j++) for (let i = x; i < x + w; i++) put(j * W + i); });
  fill(photo, (i) => { rgba[i * 4] = 60; rgba[i * 4 + 1] = 35; rgba[i * 4 + 2] = 20; });
  fill(mask, (i) => { alpha[i] = 255; });
  edit?.(alpha);
  return inspect(alpha, rgba, W, H);
}

describe('détourage : bouteille entière ou photo gardée', () => {
  it('accepte une bouteille complète, haute, large ou au col très fin', () => {
    for (const s of [TALL, WIDE, THIN]) expect(scene(s).doubt).toBeNull();
    expect(scene(TALL).box).toEqual({ x: 88, y: 28, w: 64, h: 334 });
  });

  it('refuse un masque amputé, même s’il couvre assez de surface', () => {
    expect(scene(TALL, [[90, 124, 60, 236]]).doubt).toContain('le haut');
    expect(scene(TALL, [[112, 60, 16, 64], [90, 124, 60, 236]]).doubt).toContain('le haut');
    expect(scene(TALL, [[108, 30, 24, 24], [112, 54, 16, 70], [90, 124, 60, 170]]).doubt).toContain('le bas');
  });

  it('refuse un masque hésitant, troué, en morceaux ou vide', () => {
    expect(scene(TALL, TALL, (a) => { for (let i = 0; i < a.length; i++) if (a[i] && i % W < 118) a[i] = 90; }).doubt).toContain('incertains');
    expect(scene(TALL, TALL, (a) => { for (let y = 180; y < 260; y++) for (let x = 100; x < 140; x++) a[y * W + x] = 0; }).doubt).toContain('effacée');
    expect(scene(TALL, [TALL[0], TALL[1], TALL[2], [10, 200, 40, 60]]).doubt).toContain('morceaux');
    expect(scene(TALL, [[0, 0, 4, 4]]).doubt).toContain('trouvée');
  });

  it('un bruit léger ou une ombre douce au pied ne suffisent pas', () => {
    expect(scene(TALL, TALL, (a) => { a[5 * W + 5] = 255; a[390 * W + 200] = 255; }).doubt).toBeNull();
    const rgba = new Uint8ClampedArray(W * H * 4).fill(225);
    const alpha = new Uint8Array(W * H);
    for (const [x, y, w, h] of TALL) for (let j = y; j < y + h; j++) for (let i = x; i < x + w; i++) { alpha[j * W + i] = 255; rgba.fill(40, (j * W + i) * 4, (j * W + i) * 4 + 3); }
    for (let j = 360; j < 385; j++) for (let i = 60; i < 180; i++) rgba.fill(170, (j * W + i) * 4, (j * W + i) * 4 + 3);
    expect(inspect(alpha, rgba, W, H).doubt).toBeNull();
  });

  it('compare l’aperçu et l’enregistrement, tailles différentes comprises', () => {
    const a = { box: { x: 88, y: 28, w: 64, h: 334 }, w: W, h: H };
    expect(sameFrame(a, { box: { x: 176, y: 56, w: 128, h: 668 }, w: W * 2, h: H * 2 })).toBe(true);
    expect(sameFrame(a, { ...a, box: { ...a.box, y: 90, h: 272 } })).toBe(false);
    // Orientation perdue : largeur et hauteur échangées.
    expect(sameFrame(a, { ...a, w: H, h: W })).toBe(false);
  });
});
