import { lost, silhouette, type Box } from './silhouette';

export interface Verdict {
  box: Box;
  /** Pourquoi ce détourage ne s'applique pas seul ; null s'il paraît entier. */
  doubt: string | null;
}

/** Le masque voit nettement la bouteille. */
const SOLID = 128;
/** Le masque hésite : verre clair, bouchon fin, reflet. */
const WEAK = 40;

/**
 * Le masque garde-t-il la bouteille entière (décision 0092) ? Contrôles prudents avant tout rognage, sur la photo elle-même :
 * aucun ne reconnaît une bouteille, chacun relève un signe de morceau perdu. Au moindre doute, la photo entière est gardée.
 * `alpha` : une valeur par pixel ; `rgba` : la photo, mêmes dimensions.
 */
export function inspect(alpha: ArrayLike<number>, rgba: ArrayLike<number>, w: number, h: number): Verdict {
  const box = silhouette(alpha, w, h);
  const no = (doubt: string): Verdict => ({ box, doubt });
  let solid = 0;
  let weak = 0;
  const first = new Int32Array(h).fill(-1);
  const last = new Int32Array(h).fill(-1);
  const count = new Uint32Array(h);
  for (let y = 0; y < h; y++)
    for (let x = 0; x < w; x++) {
      const a = alpha[y * w + x];
      if (a >= SOLID) {
        solid++;
        count[y]++;
        if (first[y] < 0) first[y] = x;
        last[y] = x;
      } else if (a >= WEAK) weak++;
    }
  if (lost(solid, w * h)) return no('la bouteille n’a pas été trouvée');
  // Un point isolé n'est pas un bout de bouteille.
  for (let y = 0; y < h; y++) if (count[y] < 3) first[y] = last[y] = -1;
  const top = first.findIndex((x) => x >= 0);
  const bottom = h - 1 - [...first].reverse().findIndex((x) => x >= 0);
  const tall = bottom - top + 1;
  if (weak > solid * 0.45) return no('les contours sont trop incertains (verre clair ou fond proche)');
  if (largest(alpha, w, h) < solid * 0.93) return no('la bouteille est en plusieurs morceaux');
  let inside = 0;
  let empty = 0;
  for (let y = top; y <= bottom; y++) {
    inside += first[y] < 0 ? 0 : last[y] - first[y] + 1;
    if (first[y] < 0) empty++;
  }
  if (empty > tall * 0.01) return no('la bouteille est interrompue');
  if (solid < inside * 0.88) return no('une partie de la bouteille est effacée');

  // Largeur médiane d'une tranche, pour ne pas suivre un pixel isolé.
  const width = (from: number, to: number) => {
    const all = Array.from({ length: Math.max(1, to - from) }, (_, i) => (first[from + i] < 0 ? 0 : last[from + i] - first[from + i] + 1)).sort((a, b) => a - b);
    return all[all.length >> 1];
  };
  const slice = Math.max(2, Math.round(tall * 0.04));
  const widest = Math.max(...Array.from({ length: Math.floor(tall / slice) }, (_, i) => width(top + i * slice, top + (i + 1) * slice)));
  if (width(top + slice, top + 2 * slice) > widest * 0.8) return no('le haut de la bouteille paraît coupé');
  if (goesOn(rgba, w, h, first, last, top, -1, slice)) return no('le haut de la bouteille paraît coupé');
  if (goesOn(rgba, w, h, first, last, bottom, 1, slice)) return no('le bas de la bouteille paraît coupé');
  return { box, doubt: null };
}

/** Plus grand morceau d'un seul tenant, en pixels nets. */
function largest(alpha: ArrayLike<number>, w: number, h: number): number {
  const seen = new Uint8Array(w * h);
  const stack = new Int32Array(w * h);
  let best = 0;
  for (let s = 0; s < w * h; s++) {
    if (seen[s] || alpha[s] < SOLID) continue;
    let size = 0;
    let n = 0;
    stack[n++] = s;
    seen[s] = 1;
    while (n > 0) {
      const p = stack[--n];
      const x = p % w;
      size++;
      for (const q of [x > 0 ? p - 1 : -1, x < w - 1 ? p + 1 : -1, p - w, p + w])
        if (q >= 0 && q < w * h && !seen[q] && alpha[q] >= SOLID) {
          seen[q] = 1;
          stack[n++] = q;
        }
    }
    best = Math.max(best, size);
  }
  return best;
}

/**
 * La photo montre-t-elle encore quelque chose dans le prolongement de la bouteille, au-delà du masque ? À chaque ligne, la bande
 * qui prolonge le bord est comparée au fond, à gauche et à droite : elle doit s'en distinguer nettement des deux côtés, et
 * ressembler à ce que le masque a gardé juste avant. Une ombre au pied, plus large et proche du fond, ne suffit pas.
 */
function goesOn(rgba: ArrayLike<number>, w: number, h: number, first: Int32Array, last: Int32Array, edge: number, step: 1 | -1, slice: number): boolean {
  const inner = edge - step * Math.max(2, slice >> 1);
  if (inner < 0 || inner >= h || first[inner] < 0) return false;
  const [l, r] = [first[inner], last[inner]];
  const span = r - l + 1;
  const [from, to] = [l + Math.round(span * 0.25), r - Math.round(span * 0.25)];
  const away = Math.max(4, Math.round(span * 0.5));
  // Fond pris à distance ; plus près si la bouteille remplit la photo. Sans fond visible, rien à comparer.
  const [left, right] = [Math.max(4, l - away), Math.min(w - 5, r + away)];
  if (left > l - 3 || right < r + 3) return false;
  const mean = (y: number, a: number, b: number) => {
    const sum = [0, 0, 0];
    const [x0, x1] = [Math.max(0, a), Math.min(w - 1, b)];
    for (let x = x0; x <= x1; x++) for (let k = 0; k < 3; k++) sum[k] += rgba[(y * w + x) * 4 + k];
    return sum.map((s) => s / Math.max(1, x1 - x0 + 1));
  };
  const far = (a: number[], b: number[]) => Math.hypot(a[0] - b[0], a[1] - b[1], a[2] - b[2]);
  const kept = mean(inner, from, to);
  const need = Math.max(6, Math.round(slice * 0.75));
  // Les deux premières lignes portent encore le flou du bord.
  const start = edge + step * 3;
  let seen = 0;
  for (let i = 0; i < need; i++) {
    const y = start + step * i;
    if (y < 0 || y >= h) return false;
    const here = mean(y, from, to);
    const sides = [mean(y, left - 4, left), mean(y, right, right + 4)];
    if (sides.every((s) => far(here, s) > 40) && Math.min(...sides.map((s) => far(here, s))) > far(here, kept) * 0.6) seen++;
  }
  return seen >= need * 0.85;
}

/** L'aperçu montré et le masque enregistré cadrent-ils la même bouteille, à 3 % près ? */
export function sameFrame(a: { box: Box; w: number; h: number }, b: { box: Box; w: number; h: number }): boolean {
  const of = (v: typeof a) => [v.box.x / v.w, v.box.y / v.h, (v.box.x + v.box.w) / v.w, (v.box.y + v.box.h) / v.h];
  const [p, q] = [of(a), of(b)];
  return Math.abs(a.w / a.h - b.w / b.h) <= 0.02 * (a.w / a.h) && p.every((v, i) => Math.abs(v - q[i]) <= 0.03);
}
