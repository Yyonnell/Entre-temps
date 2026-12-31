export interface Box {
  x: number;
  y: number;
  w: number;
  h: number;
}

/** Masque presque vide ou presque plein : la bouteille n'a pas été trouvée. */
export const lost = (seen: number, total: number) => seen / total < 0.02 || seen / total > 0.95;

/**
 * Cadre de la bouteille, du bouchon au pied (même règle que BottlePhoto::silhouette) : un voile presque transparent ou un
 * point isolé ne l'élargit pas. `alpha` : une valeur par pixel.
 */
export function silhouette(alpha: ArrayLike<number>, w: number, h: number): Box {
  const rows = new Uint32Array(h);
  const cols = new Uint32Array(w);
  for (let y = 0; y < h; y++)
    for (let x = 0; x < w; x++)
      if (alpha[y * w + x] >= 64) {
        rows[y]++;
        cols[x]++;
      }
  const ends = (counts: Uint32Array) => [counts.findIndex((n) => n >= 3), Array.from(counts, (n) => n >= 3).lastIndexOf(true)];
  const [top, bottom] = ends(rows);
  const [left, right] = ends(cols);
  if (top < 0 || left < 0) return { x: 0, y: 0, w, h };
  const pad = Math.ceil(Math.max(w, h) / 300);
  const x = Math.max(0, left - pad);
  const y = Math.max(0, top - pad);
  return { x, y, w: Math.min(w, right + pad + 1) - x, h: Math.min(h, bottom + pad + 1) - y };
}
