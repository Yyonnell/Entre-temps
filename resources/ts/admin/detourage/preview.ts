/** Masque presque vide ou presque plein : la bouteille n'a pas été trouvée. */
const lost = (seen: number, total: number) => seen / total < 0.02 || seen / total > 0.95;

/**
 * Cadre de la bouteille, du bouchon au pied (même règle que BottlePhoto::silhouette) : un voile presque transparent ou un
 * point isolé ne l'élargit pas. `alpha` : une valeur par pixel.
 */
export function silhouette(alpha: ArrayLike<number>, w: number, h: number): { x: number; y: number; w: number; h: number } {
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

/** Un masque appliqué sans relecture doit au moins montrer une bouteille. */
export async function assertBottle(mask: Blob): Promise<void> {
  const m = await createImageBitmap(mask);
  const c = new OffscreenCanvas(m.width, m.height);
  const ctx = c.getContext('2d', { willReadFrequently: true });
  if (!ctx) throw new Error('Canvas indisponible sur cet appareil.');
  ctx.drawImage(m, 0, 0);
  m.close();
  const px = ctx.getImageData(0, 0, c.width, c.height).data;
  let seen = 0;
  for (let i = 0; i < px.length; i += 4) if (px[i] > 127) seen++;
  if (lost(seen, px.length / 4)) throw new Error('Bouteille non trouvée.');
}

/**
 * Détourage montré avant l'enregistrement (décisions 0078 et 0084) : même modèle local que `computeMask`, appliqué à la photo
 * choisie sur cet appareil et rogné au cadre de la bouteille. Rien n'est envoyé ; à l'enregistrement, le serveur compose le
 * visuel depuis l'original.
 */
export async function previewCutout(photo: Blob, photoUrl: string): Promise<Blob> {
  const image = new Image();
  image.src = photoUrl;
  await image.decode();
  const { computeMask } = await import('./cutout');
  const { mask } = await computeMask(photo, image.naturalWidth, image.naturalHeight);
  const m = await createImageBitmap(mask);
  const c = new OffscreenCanvas(m.width, m.height);
  const ctx = c.getContext('2d', { willReadFrequently: true });
  if (!ctx) throw new Error('Canvas indisponible sur cet appareil.');
  ctx.drawImage(m, 0, 0);
  m.close();
  const alpha = ctx.getImageData(0, 0, c.width, c.height).data;
  ctx.drawImage(image, 0, 0, c.width, c.height);
  const out = ctx.getImageData(0, 0, c.width, c.height);
  let seen = 0;
  const opacity = new Uint8Array(out.data.length / 4);
  for (let i = 0; i < out.data.length; i += 4) {
    out.data[i + 3] = opacity[i / 4] = alpha[i];
    if (alpha[i] > 127) seen++;
  }
  if (lost(seen, opacity.length)) throw new Error('Bouteille non trouvée.');
  const box = silhouette(opacity, c.width, c.height);
  const cropped = new OffscreenCanvas(box.w, box.h);
  cropped.getContext('2d')?.putImageData(out, -box.x, -box.y);
  return cropped.convertToBlob({ type: 'image/png' });
}
